<?php
declare(strict_types=1);

namespace Sanara\Modules\Tenants;

use Sanara\Common\Audit\AuditLogger;
use Sanara\Common\Clock;
use Sanara\Common\Persistence\Db;
use Sanara\Common\Storage\EncryptedStorage;
use Sanara\Common\Tenancy\TenantContext;
use Sanara\Common\Ulid;

/**
 * US35 (T264, T266) : export complet des données de la pharmacie, journal des consentements et
 * politique de conservation des documents patients.
 */
final class DataService
{
    /** Tables exportées, avec leurs colonnes : jamais de hachage de mot de passe, de PIN ni de secret. */
    private const EXPORT = [
        'produits' => ['products', 'id, name, dci, form, strength, pack, lab, regulatory_status, vat_bp, purchase_price, sale_price, average_cost, min_stock, active, created_at'],
        'lots' => ['lots', 'id, product_id, lot_number, expiry, unit_cost, status, received_at'],
        'mouvements_stock' => ['stock_movements', 'id, product_id, lot_id, qty, kind, ref_type, ref_id, reason, user_id, created_at'],
        'ventes' => ['sales', 'id, number, station, cashier_id, status, gross_total, discount_total, total, vat_total, customer_name, prescription_ref, prescriber, patient_name, created_at'],
        'lignes_ventes' => ['sale_lines', 'id, sale_id, product_id, name, regulatory_status, qty, unit_price, discount_bp, vat_bp, line_total, vat_amount'],
        'paiements' => ['payments', 'id, sale_id, session_id, method, amount, tendered, reference, created_at'],
        'caisses' => ['cash_sessions', 'id, station, opened_by, opened_at, opening_float, status, closed_by, closed_at, expected_cash, counted_cash, gap, gap_reason, z_number'],
        'clients' => ['customers', '*'],
        'comptes_clients' => ['customer_entries', '*'],
        'fournisseurs' => ['suppliers', '*'],
        'commandes' => ['purchase_orders', '*'],
        'receptions' => ['purchase_receipts', '*'],
        'factures_fournisseurs' => ['supplier_invoices', '*'],
        'retours_fournisseurs' => ['supplier_returns', '*'],
        'depenses' => ['expenses', '*'],
        'patients' => ['patients', 'id, first_name, last_name, birth_date, sex, phone, allergies, history, chronic, consent, anonymized_at, created_at'],
        'ordonnances' => ['prescriptions', 'id, patient_id, number, prescriber, prescriber_number, issued_on, renewals, status, created_at'],
        'registre_stupefiants' => ['controlled_register', '*'],
        'consentements' => ['consent_log', '*'],
    ];

    public function __construct(
        private readonly Db $db,
        private readonly TenantContext $ctx,
        private readonly Clock $clock,
        private readonly EncryptedStorage $storage,
    ) {
    }

    /** T264 : archive ZIP (un CSV par table, séparateur point-virgule), créée dans un fichier temporaire. */
    public function exportArchive(string $userId): string
    {
        $tid = $this->ctx->require();
        $path = tempnam(sys_get_temp_dir(), 'sanara-export-');
        $zip = new \ZipArchive();
        $zip->open($path, \ZipArchive::OVERWRITE);
        $readme = "Export Sanara du " . substr($this->clock->stamp(), 0, 10) . "\nUn fichier CSV par table, séparateur point-virgule, encodage UTF-8.\nMontants en FCFA, dates en temps universel (UTC).\n";
        $zip->addFromString('LISEZ-MOI.txt', $readme);
        foreach (self::EXPORT as $file => [$table, $cols]) {
            $rows = $this->db->all("SELECT $cols FROM $table WHERE tenant_id = ?", [$tid]);
            $out = fopen('php://temp', 'w+');
            if ($rows !== []) {
                fputcsv($out, array_values(array_diff(array_keys($rows[0]), ['tenant_id'])), ';', '"', '');
                foreach ($rows as $r) {
                    unset($r['tenant_id']);
                    fputcsv($out, array_map(static fn ($v) => $v === null ? '' : (string) $v, array_values($r)), ';', '"', '');
                }
            }
            rewind($out);
            $zip->addFromString("$file.csv", "\u{FEFF}" . stream_get_contents($out));
        }
        $zip->close();
        (new AuditLogger($this->db, $this->clock))->record('data.export', ['tenant_id' => $tid, 'user_id' => $userId, 'entity' => 'tenant', 'entity_id' => $tid]);
        return $path;
    }

    /** T266 : un consentement donné ou retiré, noté avec la date et l'auteur. */
    public function logConsent(string $subjectType, string $subjectId, string $purpose, bool $granted, ?string $actorId): void
    {
        $this->db->insert('consent_log', [
            'id' => Ulid::generate(), 'tenant_id' => $this->ctx->require(), 'subject_type' => $subjectType, 'subject_id' => $subjectId,
            'purpose' => $purpose, 'granted' => $granted ? 1 : 0, 'actor_id' => $actorId, 'created_at' => $this->clock->stamp(),
        ]);
    }

    /**
     * Journal des consentements : dossiers patients et relances clients (journal), demandes du site public
     * (consentement donné par le patient à l'envoi, conservé sur la demande).
     *
     * @return list<array<string, mixed>>
     */
    public function consents(): array
    {
        $tid = $this->ctx->require();
        // Libellés composés en PHP : « || » concatène sous SQLite mais veut dire « ou » sous MySQL.
        $logged = array_map(static fn (array $r): array => [
            'created_at' => $r['created_at'], 'subject_type' => $r['subject_type'], 'purpose' => $r['purpose'], 'granted' => $r['granted'],
            'subject' => $r['first_name'] !== null ? trim($r['first_name'] . ' ' . $r['last_name']) : (string) ($r['customer'] ?? ''),
        ], $this->db->all(
            "SELECT c.created_at, c.subject_type, c.purpose, c.granted, p.first_name, p.last_name, cu.name AS customer
             FROM consent_log c LEFT JOIN patients p ON c.subject_type = 'patient' AND p.id = c.subject_id
             LEFT JOIN customers cu ON c.subject_type = 'customer' AND cu.id = c.subject_id
             WHERE c.tenant_id = ? ORDER BY c.created_at DESC LIMIT 500",
            [$tid],
        ));
        $requests = array_map(static fn (array $r): array => [
            'created_at' => $r['consent_at'], 'subject_type' => 'patient_request', 'purpose' => 'prescription_transmission', 'granted' => 1,
            'subject' => $r['first_name'] . ' · ' . $r['number'],
        ], $this->db->all('SELECT consent_at, first_name, number FROM patient_requests WHERE tenant_id = ? ORDER BY consent_at DESC LIMIT 500', [$tid]));
        $all = array_map(static fn (array $r) => ['granted' => (int) $r['granted'] === 1] + $r, [...$logged, ...$requests]);
        usort($all, static fn ($a, $b) => strcmp((string) $b['created_at'], (string) $a['created_at']));
        return array_slice($all, 0, 500);
    }

    /**
     * Politique de conservation : les photos d'ordonnance des demandes terminées (retirées, annulées, expirées)
     * sont effacées après le délai du pays (90 jours par défaut). La demande et son historique restent.
     */
    public function purgeRequestDocuments(): int
    {
        $tid = $this->ctx->require();
        $cfg = $this->db->one("SELECT cc.config_value FROM tenants t JOIN country_configs cc ON cc.country_code = t.country_code WHERE t.id = ? AND cc.config_key = 'request_docs_days'", [$tid]);
        $days = $cfg !== null ? (int) json_decode((string) $cfg['config_value'], true) : 90;
        $limit = $this->clock->stamp($this->clock->now()->modify("-$days days"));
        $docs = $this->db->all(
            "SELECT d.id, d.storage_id FROM request_documents d JOIN patient_requests r ON r.id = d.request_id
             WHERE d.tenant_id = ? AND d.purged_at IS NULL AND r.status IN ('picked_up', 'cancelled', 'expired') AND r.updated_at < ?",
            [$tid, $limit],
        );
        foreach ($docs as $d) {
            @unlink($this->storage->pathFor((string) $d['storage_id']));
            $this->db->execute('UPDATE request_documents SET purged_at = ? WHERE id = ?', [$this->clock->stamp(), $d['id']]);
        }
        return count($docs);
    }
}
