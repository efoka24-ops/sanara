<?php
declare(strict_types=1);

namespace Sanara\Modules\Patients;

use Sanara\Common\Audit\AuditLogger;
use Sanara\Common\Clock;
use Sanara\Common\Errors\ApiException;
use Sanara\Common\Persistence\Db;
use Sanara\Common\Storage\EncryptedStorage;
use Sanara\Common\Tenancy\TenantContext;
use Sanara\Common\Tenancy\TenantDb;
use Sanara\Common\Ulid;

/**
 * US17 (T234 à T239) : dossier patient, ordonnances avec délivrance partielle et scan joint, contrôle des
 * allergies à la délivrance, registre des stupéfiants, historique et anonymisation dans le respect de la
 * conservation légale du registre.
 */
final class PatientService
{
    /** Conservation du registre des stupéfiants (années) : pas d'anonymisation avant. */
    public const REGISTER_RETENTION_YEARS = 10;
    /** Statuts inscrits au registre à la délivrance. */
    public const REGISTERED = ['narcotic'];
    /** Classes d'allergie courantes : un mot de la fiche couvre les molécules de la classe. */
    private const CLASSES = [
        'penicilline' => ['amoxicilline', 'ampicilline', 'penicilline', 'oxacilline', 'cloxacilline'],
        'sulfamide' => ['sulfamethoxazole', 'cotrimoxazole', 'sulfadoxine', 'sulfadiazine'],
        'ains' => ['ibuprofene', 'diclofenac', 'ketoprofene', 'naproxene', 'aspirine', 'acide acetylsalicylique', 'piroxicam'],
        'anti-inflammatoire' => ['ibuprofene', 'diclofenac', 'ketoprofene', 'naproxene', 'aspirine', 'piroxicam'],
        'aspirine' => ['aspirine', 'acide acetylsalicylique'],
        'quinine' => ['quinine'],
        'iode' => ['povidone iodee', 'betadine', 'iode'],
    ];

    private readonly AuditLogger $audit;

    public function __construct(
        private readonly Db $db,
        private readonly TenantDb $tdb,
        private readonly TenantContext $ctx,
        private readonly Clock $clock,
        private readonly EncryptedStorage $storage,
    ) {
        $this->audit = new AuditLogger($db, $clock);
    }

    // ---------- Patients ----------

    /** @return list<array<string, mixed>> */
    public function search(string $q): array
    {
        $tid = $this->ctx->require();
        $like = '%' . mb_strtolower(trim($q)) . '%';
        $rows = $this->db->all(
            "SELECT * FROM patients WHERE tenant_id = ? AND anonymized_at IS NULL
             AND (LOWER(last_name) LIKE ? OR LOWER(first_name) LIKE ? OR phone LIKE ?) ORDER BY last_name, first_name LIMIT 50",
            [$tid, $like, $like, '%' . trim($q) . '%'],
        );
        return array_map($this->cast(...), $rows);
    }

    /** @return array<string, mixed> */
    public function get(string $id): array
    {
        $p = $this->cast($this->patient($id));
        $p['prescriptions'] = array_map(fn (array $r) => $this->prescription((string) $r['id']), $this->tdb->select('prescriptions', ['patient_id' => $id], 'issued_on'));
        $p['prescriptions'] = array_reverse($p['prescriptions']);
        return $p;
    }

    /** @param array<string, mixed> $in */
    public function save(?string $id, array $in, string $userId): string
    {
        $first = trim((string) ($in['first_name'] ?? ''));
        $last = trim((string) ($in['last_name'] ?? ''));
        $birth = trim((string) ($in['birth_date'] ?? ''));
        $errors = [];
        if ($first === '' || mb_strlen($first) > 80) {
            $errors['first_name'] = 'required';
        }
        if ($last === '' || mb_strlen($last) > 80) {
            $errors['last_name'] = 'required';
        }
        if ($birth !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $birth)) {
            $errors['birth_date'] = 'date';
        }
        if (empty($in['consent'])) {
            $errors['consent'] = 'required';
        }
        if ($errors !== []) {
            throw new ApiException('validation_failed', 422, ['fields' => $errors]);
        }
        $list = static fn (mixed $v): string => json_encode(array_values(array_filter(array_map(static fn ($x) => mb_substr(trim((string) $x), 0, 80), (array) $v), static fn ($x) => $x !== '')), JSON_UNESCAPED_UNICODE);
        $row = [
            'first_name' => $first, 'last_name' => $last, 'birth_date' => $birth ?: null,
            'sex' => in_array($in['sex'] ?? '', ['F', 'M'], true) ? $in['sex'] : null,
            'phone' => mb_substr(trim((string) ($in['phone'] ?? '')), 0, 32) ?: null,
            'allergies' => $list($in['allergies'] ?? []), 'history' => mb_substr(trim((string) ($in['history'] ?? '')), 0, 2000) ?: null,
            'chronic' => $list($in['chronic'] ?? []), 'consent' => 1, 'updated_at' => $this->clock->stamp(),
        ];
        if ($id === null) {
            $id = Ulid::generate();
            $this->tdb->insert('patients', ['id' => $id, 'created_at' => $this->clock->stamp(), 'anonymized_at' => null] + $row);
            // US35 (T266) : journal des consentements.
            $this->tdb->insert('consent_log', ['id' => Ulid::generate(), 'subject_type' => 'patient', 'subject_id' => $id, 'purpose' => 'data_storage', 'granted' => 1, 'actor_id' => $userId, 'created_at' => $this->clock->stamp()]);
        } else {
            $this->patient($id);
            $this->tdb->update('patients', $row, ['id' => $id]);
        }
        $this->audit->record('patient.save', ['tenant_id' => $this->ctx->require(), 'user_id' => $userId, 'entity' => 'patient', 'entity_id' => $id]);
        return $id;
    }

    /**
     * T239 : effacement à la demande. Les données d'identité et de santé sont effacées ; les ventes gardent leurs
     * montants (comptabilité intacte) mais perdent le nom. Refusé tant que le registre des stupéfiants doit être conservé.
     */
    public function anonymize(string $id, string $userId): void
    {
        $p = $this->patient($id);
        // Durée de conservation du pays (console super admin), 10 ans à défaut.
        $cfg = $this->db->one("SELECT cc.config_value FROM tenants t JOIN country_configs cc ON cc.country_code = t.country_code WHERE t.id = ? AND cc.config_key = 'retention_years'", [$this->ctx->require()]);
        $years = $cfg !== null ? max(1, (int) json_decode((string) $cfg['config_value'], true)) : self::REGISTER_RETENTION_YEARS;
        $limit = $this->clock->stamp($this->clock->now()->modify("-$years years"));
        if ($this->db->one('SELECT id FROM controlled_register WHERE tenant_id = ? AND patient_id = ? AND created_at > ?', [$this->ctx->require(), $id, $limit]) !== null) {
            throw new ApiException('retention_required', 409, ['years' => $years]);
        }
        $alias = 'Patient anonymisé ' . substr($id, -6);
        $now = $this->clock->stamp();
        $this->db->transaction(function () use ($id, $alias, $now, $p): void {
            $this->tdb->update('patients', [
                'first_name' => '—', 'last_name' => $alias, 'birth_date' => null, 'sex' => null, 'phone' => null, 'allergies' => '[]',
                'history' => null, 'chronic' => '[]', 'anonymized_at' => $now, 'updated_at' => $now,
            ], ['id' => $id]);
            $this->db->execute('UPDATE sales SET patient_name = ? WHERE tenant_id = ? AND patient_id = ?', [$alias, $this->ctx->require(), $id]);
            foreach ($this->tdb->select('prescriptions', ['patient_id' => $id]) as $pr) {
                if ($pr['scan_storage_id'] !== null) {
                    @unlink($this->storage->pathFor((string) $pr['scan_storage_id']));
                }
            }
            $this->db->execute('UPDATE prescriptions SET scan_storage_id = NULL, scan_mime = NULL WHERE tenant_id = ? AND patient_id = ?', [$this->ctx->require(), $id]);
            unset($p);
        });
        $this->audit->record('patient.anonymize', ['tenant_id' => $this->ctx->require(), 'user_id' => $userId, 'entity' => 'patient', 'entity_id' => $id]);
    }

    /** @return list<array<string, mixed>> T238 : historique de délivrance du patient. */
    public function history(string $id): array
    {
        $this->patient($id);
        return array_map(static fn (array $r) => ['qty' => (int) $r['qty'], 'line_total' => (int) $r['line_total']] + $r, $this->db->all(
            'SELECT s.number, s.created_at, l.name, l.qty, l.line_total, l.regulatory_status, pr.number AS prescription
             FROM sale_lines l JOIN sales s ON s.id = l.sale_id LEFT JOIN prescriptions pr ON pr.id = s.prescription_id
             WHERE s.tenant_id = ? AND s.patient_id = ? AND s.status <> \'cancelled\' ORDER BY s.created_at DESC LIMIT 300',
            [$this->ctx->require(), $id],
        ));
    }

    // ---------- Ordonnances ----------

    /** @param array<string, mixed> $in prescriber, prescriber_number?, issued_on, renewals?, lines[{product_id?, label?, qty, posology?}], scan?{name, base64} */
    public function addPrescription(string $patientId, array $in, string $userId): string
    {
        $this->patient($patientId);
        $prescriber = trim((string) ($in['prescriber'] ?? ''));
        $issued = (string) ($in['issued_on'] ?? '');
        $renewals = $in['renewals'] ?? 0;
        $errors = [];
        if ($prescriber === '') {
            $errors['prescriber'] = 'required';
        }
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $issued)) {
            $errors['issued_on'] = 'required';
        }
        if (!is_int($renewals) || $renewals < 0 || $renewals > 12) {
            $errors['renewals'] = 'range';
        }
        $lines = [];
        foreach ((array) ($in['lines'] ?? []) as $i => $l) {
            $pid = isset($l['product_id']) && $l['product_id'] !== '' ? (string) $l['product_id'] : null;
            $product = $pid !== null ? ($this->tdb->select('products', ['id' => $pid], null, 1)[0] ?? null) : null;
            $label = trim((string) ($l['label'] ?? ($product['name'] ?? '')));
            $qty = $l['qty'] ?? null;
            if (($pid !== null && $product === null) || $label === '') {
                $errors["lines.$i.product_id"] = 'invalid';
            }
            if (!is_int($qty) || $qty <= 0) {
                $errors["lines.$i.qty"] = 'invalid';
            }
            $lines[] = ['product_id' => $pid, 'label' => mb_substr($label, 0, 190), 'posology' => mb_substr(trim((string) ($l['posology'] ?? '')), 0, 190) ?: null, 'qty' => (int) $qty];
        }
        if ($lines === []) {
            $errors['lines'] = 'required';
        }
        $scan = null;
        if (!empty($in['scan']['base64'])) {
            $bytes = base64_decode((string) $in['scan']['base64'], true);
            if ($bytes === false || strlen($bytes) > 8 * 1024 * 1024) {
                $errors['scan'] = 'invalid';
            } else {
                $scan = $this->storage->put($bytes, (string) ($in['scan']['name'] ?? 'ordonnance'));
                if (!in_array($scan['mime'], ['image/jpeg', 'image/png', 'application/pdf'], true)) {
                    @unlink($this->storage->pathFor($scan['id']));
                    $errors['scan'] = 'type';
                    $scan = null;
                }
            }
        }
        if ($errors !== []) {
            throw new ApiException('validation_failed', 422, ['fields' => $errors]);
        }
        $id = Ulid::generate();
        $year = substr($this->clock->stamp(), 0, 4);
        $n = (int) ($this->db->one('SELECT COUNT(*) AS n FROM prescriptions WHERE tenant_id = ? AND number LIKE ?', [$this->ctx->require(), "ORD-$year-%"])['n'] ?? 0);
        $this->db->transaction(function () use ($id, $patientId, $prescriber, $in, $issued, $renewals, $scan, $userId, $lines, $year, $n): void {
            $this->tdb->insert('prescriptions', [
                'id' => $id, 'patient_id' => $patientId, 'number' => sprintf('ORD-%s-%05d', $year, $n + 1), 'prescriber' => mb_substr($prescriber, 0, 120),
                'prescriber_number' => mb_substr(trim((string) ($in['prescriber_number'] ?? '')), 0, 40) ?: null, 'issued_on' => $issued, 'renewals' => $renewals,
                'scan_storage_id' => $scan['id'] ?? null, 'scan_mime' => $scan['mime'] ?? null, 'status' => 'open', 'created_by' => $userId, 'created_at' => $this->clock->stamp(),
            ]);
            foreach ($lines as $l) {
                $this->tdb->insert('prescription_lines', ['id' => Ulid::generate(), 'prescription_id' => $id, 'product_id' => $l['product_id'], 'label' => $l['label'], 'posology' => $l['posology'], 'qty_prescribed' => $l['qty'], 'qty_dispensed' => 0]);
            }
        });
        $this->audit->record('prescription.create', ['tenant_id' => $this->ctx->require(), 'user_id' => $userId, 'entity' => 'prescription', 'entity_id' => $id]);
        return $id;
    }

    /** @return array<string, mixed> ordonnance avec le reste à délivrer de chaque ligne */
    public function prescription(string $id): array
    {
        $p = $this->tdb->select('prescriptions', ['id' => $id], null, 1)[0] ?? throw new ApiException('not_found', 404);
        $patient = $this->tdb->select('patients', ['id' => $p['patient_id']], null, 1)[0] ?? [];
        $p['patient_name'] = trim(($patient['first_name'] ?? '') . ' ' . ($patient['last_name'] ?? ''));
        $p['has_scan'] = $p['scan_storage_id'] !== null;
        unset($p['scan_storage_id']);
        $p['renewals'] = (int) $p['renewals'];
        $p['lines'] = array_map(static fn (array $l) => [
            'id' => $l['id'], 'product_id' => $l['product_id'], 'label' => $l['label'], 'posology' => $l['posology'],
            'qty_prescribed' => (int) $l['qty_prescribed'], 'qty_dispensed' => (int) $l['qty_dispensed'],
            'remaining' => max(0, (int) $l['qty_prescribed'] - (int) $l['qty_dispensed']),
            'sale_price' => $l['sale_price'] === null ? null : (int) $l['sale_price'], 'regulatory_status' => $l['regulatory_status'], 'vat_bp' => (int) ($l['vat_bp'] ?? 0), 'product_name' => $l['product_name'],
        ], $this->db->all(
            'SELECT l.*, pr.sale_price, pr.regulatory_status, pr.vat_bp, pr.name AS product_name FROM prescription_lines l LEFT JOIN products pr ON pr.id = l.product_id WHERE l.prescription_id = ? AND l.tenant_id = ? ORDER BY l.label',
            [$id, $this->ctx->require()],
        ));
        return $p;
    }

    /** @return array{bytes: string, mime: string} */
    public function scan(string $prescriptionId): array
    {
        $p = $this->tdb->select('prescriptions', ['id' => $prescriptionId], null, 1)[0] ?? throw new ApiException('not_found', 404);
        if ($p['scan_storage_id'] === null) {
            throw new ApiException('not_found', 404);
        }
        return ['bytes' => $this->storage->get((string) $p['scan_storage_id']), 'mime' => (string) $p['scan_mime']];
    }

    // ---------- Allergies ----------

    /**
     * T238 : produits qui correspondent à une allergie du patient (nom, DCI ou classe).
     *
     * @param list<string> $productIds
     * @return list<array{product_id: string, product: string, allergy: string}>
     */
    public function allergyMatches(string $patientId, array $productIds): array
    {
        $allergies = json_decode((string) ($this->patient($patientId)['allergies'] ?? '[]'), true) ?: [];
        if ($allergies === [] || $productIds === []) {
            return [];
        }
        $out = [];
        foreach (array_unique($productIds) as $pid) {
            $p = $this->tdb->select('products', ['id' => $pid], null, 1)[0] ?? null;
            if ($p === null) {
                continue;
            }
            $text = self::plain((string) $p['name'] . ' ' . (string) ($p['dci'] ?? ''));
            foreach ($allergies as $a) {
                $word = self::plain((string) $a);
                $molecules = [$word];
                foreach (self::CLASSES as $class => $list) {
                    if (str_contains($word, $class) || str_contains($class, $word)) {
                        $molecules = array_merge($molecules, $list);
                    }
                }
                foreach ($molecules as $m) {
                    if ($m !== '' && mb_strlen($m) >= 4 && str_contains($text, $m)) {
                        $out[] = ['product_id' => (string) $pid, 'product' => (string) $p['name'], 'allergy' => (string) $a];
                        continue 3;
                    }
                }
            }
        }
        return $out;
    }

    private static function plain(string $s): string
    {
        $s = mb_strtolower($s);
        return strtr($s, ['é' => 'e', 'è' => 'e', 'ê' => 'e', 'ë' => 'e', 'à' => 'a', 'â' => 'a', 'î' => 'i', 'ï' => 'i', 'ô' => 'o', 'ö' => 'o', 'ù' => 'u', 'û' => 'u', 'ü' => 'u', 'ç' => 'c']);
    }

    // ---------- Accroches de la vente ----------

    /**
     * Avant la vente : patient connu, allergies acquittées, lignes d'ordonnance valides (pas plus que le reste).
     *
     * @param array<string, mixed> $in patient_id?, prescription_id?, allergy_ack?, lines[{product_id, qty, prescription_line_id?}]
     * @return array{patient: ?array<string, mixed>, prescription: ?array<string, mixed>, lines: array<int, string>}
     */
    public function beforeSale(array $in): array
    {
        $patientId = trim((string) ($in['patient_id'] ?? ''));
        $prescriptionId = trim((string) ($in['prescription_id'] ?? ''));
        $patient = null;
        $prescription = null;
        $map = [];
        if ($prescriptionId !== '') {
            $prescription = $this->prescription($prescriptionId);
            $patientId = (string) $prescription['patient_id'];
            $remaining = array_column($prescription['lines'], 'remaining', 'id');
            foreach ((array) ($in['lines'] ?? []) as $i => $l) {
                $lineId = (string) ($l['prescription_line_id'] ?? '');
                if ($lineId === '') {
                    continue;
                }
                if (!isset($remaining[$lineId]) || (int) ($l['qty'] ?? 0) > $remaining[$lineId]) {
                    throw new ApiException('validation_failed', 422, ['fields' => ["lines.$i.qty" => 'more_than_prescribed']]);
                }
                $map[$i] = $lineId;
            }
        }
        if ($patientId !== '') {
            $patient = $this->patient($patientId);
            $matches = $this->allergyMatches($patientId, array_map(static fn ($l) => (string) ($l['product_id'] ?? ''), (array) ($in['lines'] ?? [])));
            if ($matches !== [] && empty($in['allergy_ack'])) {
                throw new ApiException('allergy_alert', 409, ['matches' => $matches]);
            }
        }
        return ['patient' => $patient, 'prescription' => $prescription, 'lines' => $map];
    }

    /**
     * Après la vente (dans la transaction) : reste à délivrer mis à jour, et une ligne au registre par lot de
     * stupéfiant sorti, avec le pharmacien, le patient, le prescripteur et l'ordonnance.
     *
     * @param array{patient: ?array<string, mixed>, prescription: ?array<string, mixed>, lines: array<int, string>} $ctx
     * @param list<array{status: string, product_id: string, name: string, qty: int, allocations: list<array{lot_id: ?string, qty: int}>}> $lines
     * @param array{ref: ?string, prescriber: ?string, patient_name: ?string} $presc
     */
    public function afterSale(array $ctx, string $saleId, array $lines, array $presc, ?string $pharmacistId): void
    {
        $tid = $this->ctx->require();
        foreach ($ctx['lines'] as $i => $lineId) {
            $this->db->execute('UPDATE prescription_lines SET qty_dispensed = qty_dispensed + ? WHERE id = ? AND tenant_id = ?', [$lines[$i]['qty'], $lineId, $tid]);
        }
        if ($ctx['prescription'] !== null) {
            $left = (int) ($this->db->one('SELECT COALESCE(SUM(qty_prescribed - qty_dispensed), 0) AS n FROM prescription_lines WHERE prescription_id = ? AND tenant_id = ?', [$ctx['prescription']['id'], $tid])['n'] ?? 0);
            $this->tdb->update('prescriptions', ['status' => $left > 0 ? 'partial' : 'complete'], ['id' => $ctx['prescription']['id']]);
        }
        $patientName = $ctx['patient'] !== null ? trim($ctx['patient']['first_name'] . ' ' . $ctx['patient']['last_name']) : (string) ($presc['patient_name'] ?? '');
        $year = substr($this->clock->stamp(), 0, 4);
        foreach ($lines as $l) {
            if (!in_array($l['status'], self::REGISTERED, true)) {
                continue;
            }
            foreach ($l['allocations'] as $a) {
                $n = (int) ($this->db->one('SELECT COUNT(*) AS n FROM controlled_register WHERE tenant_id = ? AND number LIKE ?', [$tid, "REG-$year-%"])['n'] ?? 0);
                $lot = $a['lot_id'] !== null ? ($this->tdb->select('lots', ['id' => $a['lot_id']], null, 1)[0]['lot_number'] ?? null) : null;
                $this->tdb->insert('controlled_register', [
                    'id' => Ulid::generate(), 'number' => sprintf('REG-%s-%05d', $year, $n + 1), 'product_id' => $l['product_id'], 'product_name' => $l['name'],
                    'lot_number' => $lot, 'qty' => $a['qty'], 'patient_id' => $ctx['patient']['id'] ?? null, 'patient_name' => mb_substr($patientName, 0, 160),
                    'prescriber' => mb_substr((string) ($presc['prescriber'] ?? ''), 0, 120), 'prescription_ref' => mb_substr((string) ($presc['ref'] ?? ''), 0, 60),
                    'pharmacist_id' => (string) $pharmacistId, 'sale_id' => $saleId, 'created_at' => $this->clock->stamp(),
                ]);
            }
        }
    }

    // ---------- Registre ----------

    /** @return list<array<string, mixed>> T237 : registre des stupéfiants sur une période (dates incluses). */
    public function register(string $from, string $to): array
    {
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $from) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $to)) {
            throw new ApiException('validation_failed', 422, ['fields' => ['from' => 'date']]);
        }
        return array_map(static fn (array $r) => ['qty' => (int) $r['qty']] + $r, $this->db->all(
            "SELECT r.number, r.created_at, r.product_name, r.lot_number, r.qty, r.patient_name, r.prescriber, r.prescription_ref,
                    COALESCE(u.display_name, u.email) AS pharmacist, s.number AS sale
             FROM controlled_register r LEFT JOIN users u ON u.id = r.pharmacist_id LEFT JOIN sales s ON s.id = r.sale_id
             WHERE r.tenant_id = ? AND r.created_at >= ? AND r.created_at < ? ORDER BY r.created_at, r.number",
            [$this->ctx->require(), "$from 00:00:00.000", (new \DateTimeImmutable($to))->modify('+1 day')->format('Y-m-d') . ' 00:00:00.000'],
        ));
    }

    public function registerCsv(string $from, string $to): string
    {
        $out = fopen('php://temp', 'w+');
        fputcsv($out, ['numero', 'date', 'produit', 'lot', 'quantite', 'patient', 'prescripteur', 'ordonnance', 'pharmacien', 'vente'], ';', '"', '');
        foreach ($this->register($from, $to) as $r) {
            fputcsv($out, [$r['number'], $r['created_at'], $r['product_name'], $r['lot_number'] ?? '', $r['qty'], $r['patient_name'], $r['prescriber'], $r['prescription_ref'], $r['pharmacist'], $r['sale']], ';', '"', '');
        }
        rewind($out);
        return "\u{FEFF}" . stream_get_contents($out);
    }

    // ---------- Outils ----------

    /** @return array<string, mixed> */
    private function patient(string $id): array
    {
        return $this->tdb->select('patients', ['id' => $id], null, 1)[0] ?? throw new ApiException('not_found', 404);
    }

    /** @param array<string, mixed> $p @return array<string, mixed> */
    private function cast(array $p): array
    {
        foreach (['allergies', 'chronic'] as $k) {
            $p[$k] = json_decode((string) ($p[$k] ?? '[]'), true) ?: [];
        }
        $p['consent'] = (int) $p['consent'] === 1;
        return $p;
    }
}
