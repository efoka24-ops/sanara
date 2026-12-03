<?php
declare(strict_types=1);

namespace Sanara\Modules\Finance;

use DateTimeImmutable;
use DateTimeZone;
use Sanara\Common\Audit\AuditLogger;
use Sanara\Common\Clock;
use Sanara\Common\Errors\ApiException;
use Sanara\Common\Persistence\Db;
use Sanara\Common\Tenancy\TenantContext;
use Sanara\Common\Tenancy\TenantDb;
use Sanara\Common\Ulid;

/**
 * US31 (T246 à T250) : dépenses, journaux de caisse et de banque, TVA collectée et déductible, clôtures mensuelles
 * et annuelles verrouillées, export des écritures au plan comptable OHADA (SYSCOHADA) paramétrable.
 * Les écritures sont calculées à partir des pièces (ventes, dépenses, factures fournisseurs) : elles ne divergent jamais.
 */
final class FinanceService
{
    public const CATEGORIES = ['rent', 'utilities', 'salaries', 'transport', 'maintenance', 'supplies', 'bank', 'taxes', 'marketing', 'other'];
    public const METHODS = ['cash', 'bank', 'momo'];
    /** Plan comptable SYSCOHADA par défaut ; chaque compte se remplace dans les paramètres de l'officine. */
    public const DEFAULT_PLAN = [
        'cash' => '571', 'bank' => '521', 'momo' => '5211', 'customers' => '411', 'insurers' => '4111', 'suppliers' => '401',
        'sales' => '7011', 'purchases' => '6011', 'vat_collected' => '4431', 'vat_deductible' => '4452',
        'rent' => '622', 'utilities' => '605', 'salaries' => '661', 'transport' => '618', 'maintenance' => '624', 'supplies' => '604',
        'bank_fees' => '631', 'taxes' => '641', 'marketing' => '627', 'other' => '658',
    ];
    private const PAYMENT_ACCOUNT = ['cash' => 'cash', 'card' => 'bank', 'momo_mtn' => 'momo', 'momo_orange' => 'momo', 'credit' => 'customers', 'insurer' => 'insurers'];

    private readonly AuditLogger $audit;

    public function __construct(
        private readonly Db $db,
        private readonly TenantDb $tdb,
        private readonly TenantContext $ctx,
        private readonly Clock $clock,
    ) {
        $this->audit = new AuditLogger($db, $clock);
    }

    // ---------- Dépenses ----------

    /** @param array<string, mixed> $in spent_on, category, label, amount, vat_amount?, method, reference? */
    public function addExpense(array $in, string $userId): string
    {
        $date = (string) ($in['spent_on'] ?? '');
        $amount = $in['amount'] ?? null;
        $vat = $in['vat_amount'] ?? 0;
        $errors = [];
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
            $errors['spent_on'] = 'date';
        }
        if (!in_array($in['category'] ?? '', self::CATEGORIES, true)) {
            $errors['category'] = 'invalid';
        }
        if (trim((string) ($in['label'] ?? '')) === '') {
            $errors['label'] = 'required';
        }
        if (!is_int($amount) || $amount <= 0) {
            $errors['amount'] = 'invalid';
        }
        if (!is_int($vat) || $vat < 0 || (is_int($amount) && $vat >= $amount)) {
            $errors['vat_amount'] = 'invalid';
        }
        if (!in_array($in['method'] ?? '', self::METHODS, true)) {
            $errors['method'] = 'invalid';
        }
        if ($errors !== []) {
            throw new ApiException('validation_failed', 422, ['fields' => $errors]);
        }
        $this->assertOpen($date);
        $id = Ulid::generate();
        $this->tdb->insert('expenses', [
            'id' => $id, 'spent_on' => $date, 'category' => $in['category'], 'label' => mb_substr(trim((string) $in['label']), 0, 190),
            'amount' => $amount, 'vat_amount' => $vat, 'method' => $in['method'], 'reference' => mb_substr(trim((string) ($in['reference'] ?? '')), 0, 80) ?: null,
            'created_by' => $userId, 'created_at' => $this->clock->stamp(), 'cancelled_at' => null,
        ]);
        $this->audit->record('expense.create', ['tenant_id' => $this->ctx->require(), 'user_id' => $userId, 'entity' => 'expense', 'entity_id' => $id, 'after' => ['amount' => $amount]]);
        return $id;
    }

    /** Une dépense ne s'efface pas : elle s'annule, et seulement si sa période n'est pas clôturée. */
    public function cancelExpense(string $id, string $userId): void
    {
        $e = $this->tdb->select('expenses', ['id' => $id], null, 1)[0] ?? throw new ApiException('not_found', 404);
        $this->assertOpen((string) $e['spent_on']);
        if ($this->tdb->update('expenses', ['cancelled_at' => $this->clock->stamp()], ['id' => $id, 'cancelled_at' => null]) !== 1) {
            throw new ApiException('conflict', 409);
        }
        $this->audit->record('expense.cancel', ['tenant_id' => $this->ctx->require(), 'user_id' => $userId, 'entity' => 'expense', 'entity_id' => $id]);
    }

    /** @return list<array<string, mixed>> */
    public function expenses(string $from, string $to): array
    {
        $this->dates($from, $to);
        return array_map(static fn (array $e) => ['amount' => (int) $e['amount'], 'vat_amount' => (int) $e['vat_amount']] + $e, $this->db->all(
            'SELECT * FROM expenses WHERE tenant_id = ? AND spent_on >= ? AND spent_on <= ? ORDER BY spent_on DESC, created_at DESC',
            [$this->ctx->require(), $from, $to],
        ));
    }

    // ---------- Clôtures ----------

    /** Clôture d'un mois (AAAA-MM) ou d'une année (AAAA) : plus aucune écriture n'y entre ni n'en sort. */
    public function lock(string $period, string $userId): void
    {
        if (!preg_match('/^\d{4}(-\d{2})?$/', $period)) {
            throw new ApiException('validation_failed', 422, ['fields' => ['period' => 'invalid']]);
        }
        $end = strlen($period) === 4 ? "$period-12-31" : (new DateTimeImmutable("$period-01"))->modify('last day of this month')->format('Y-m-d');
        if ($end >= $this->today()) {
            throw new ApiException('period_not_over', 422);
        }
        if ($this->tdb->select('period_locks', ['period' => $period], null, 1) !== []) {
            throw new ApiException('conflict', 409);
        }
        $this->tdb->insert('period_locks', ['id' => Ulid::generate(), 'period' => $period, 'locked_by' => $userId, 'locked_at' => $this->clock->stamp()]);
        $this->audit->record('period.lock', ['tenant_id' => $this->ctx->require(), 'user_id' => $userId, 'entity' => 'period', 'entity_id' => $period]);
    }

    /** @return list<array<string, mixed>> */
    public function locks(): array
    {
        return $this->tdb->select('period_locks', [], 'period');
    }

    public function isLocked(string $date): bool
    {
        $month = substr($date, 0, 7);
        $year = substr($date, 0, 4);
        return $this->db->one('SELECT id FROM period_locks WHERE tenant_id = ? AND period IN (?, ?)', [$this->ctx->require(), $month, $year]) !== null;
    }

    private function assertOpen(string $date): void
    {
        if ($this->isLocked($date)) {
            throw new ApiException('period_locked', 409, ['date' => $date]);
        }
    }

    // ---------- TVA ----------

    /** @return array{collected: int, deductible: int, due: int} */
    public function vat(string $from, string $to): array
    {
        [$start, $end] = $this->dates($from, $to);
        $tid = $this->ctx->require();
        $collected = (int) ($this->db->one("SELECT COALESCE(SUM(vat_total), 0) AS v FROM sales WHERE tenant_id = ? AND status <> 'cancelled' AND created_at >= ? AND created_at < ?", [$tid, $start, $end])['v'] ?? 0);
        $deductible = (int) ($this->db->one('SELECT COALESCE(SUM(vat_amount), 0) AS v FROM expenses WHERE tenant_id = ? AND cancelled_at IS NULL AND spent_on >= ? AND spent_on <= ?', [$tid, $from, $to])['v'] ?? 0);
        return ['collected' => $collected, 'deductible' => $deductible, 'due' => $collected - $deductible];
    }

    // ---------- Écritures ----------

    /**
     * Écritures de la période au plan comptable de l'officine. Journaux : VE (ventes, par jour et mode de règlement),
     * AC (factures fournisseurs), BQ (règlements fournisseurs), CA ou BQ (dépenses selon le mode de paiement).
     *
     * @return list<array{journal: string, date: string, account: string, label: string, debit: int, credit: int, piece: string}>
     */
    public function entries(string $from, string $to): array
    {
        [$start, $end] = $this->dates($from, $to);
        $tid = $this->ctx->require();
        $plan = $this->plan();
        $zone = $this->zone();
        $out = [];
        $add = static function (string $journal, string $date, string $account, string $label, int $debit, int $credit, string $piece) use (&$out): void {
            if ($debit !== 0 || $credit !== 0) {
                $out[] = compact('journal', 'date', 'account', 'label', 'debit', 'credit', 'piece');
            }
        };

        // Ventes : une écriture par jour, encaissements par mode, chiffre d'affaires hors taxes et TVA collectée.
        $days = [];
        foreach ($this->db->all(
            "SELECT s.id, s.created_at, s.total, s.vat_total FROM sales s WHERE s.tenant_id = ? AND s.status <> 'cancelled' AND s.created_at >= ? AND s.created_at < ?",
            [$tid, $start, $end],
        ) as $s) {
            $day = (new DateTimeImmutable((string) $s['created_at'], new DateTimeZone('UTC')))->setTimezone($zone)->format('Y-m-d');
            $days[$day] ??= ['ht' => 0, 'vat' => 0, 'pay' => []];
            $days[$day]['ht'] += (int) $s['total'] - (int) $s['vat_total'];
            $days[$day]['vat'] += (int) $s['vat_total'];
            foreach ($this->db->all('SELECT method, amount FROM payments WHERE sale_id = ? AND tenant_id = ?', [$s['id'], $tid]) as $p) {
                $k = self::PAYMENT_ACCOUNT[$p['method']] ?? 'cash';
                $days[$day]['pay'][$k] = ($days[$day]['pay'][$k] ?? 0) + (int) $p['amount'];
            }
        }
        ksort($days);
        foreach ($days as $day => $d) {
            $piece = 'VE-' . str_replace('-', '', $day);
            foreach ($d['pay'] as $k => $amount) {
                $add('VE', $day, $plan[$k], 'Ventes du ' . $day, $amount, 0, $piece);
            }
            $add('VE', $day, $plan['sales'], 'Ventes du ' . $day, 0, $d['ht'], $piece);
            $add('VE', $day, $plan['vat_collected'], 'TVA collectée ' . $day, 0, $d['vat'], $piece);
        }

        // Achats : factures fournisseurs, puis leur règlement.
        foreach ($this->db->all(
            'SELECT i.number, i.invoice_date, i.total, i.paid_at, s.name FROM supplier_invoices i JOIN suppliers s ON s.id = i.supplier_id
             WHERE i.tenant_id = ? AND i.invoice_date >= ? AND i.invoice_date <= ? ORDER BY i.invoice_date',
            [$tid, $from, $to],
        ) as $i) {
            $add('AC', (string) $i['invoice_date'], $plan['purchases'], 'Facture ' . $i['number'] . ' ' . $i['name'], (int) $i['total'], 0, (string) $i['number']);
            $add('AC', (string) $i['invoice_date'], $plan['suppliers'], 'Facture ' . $i['number'] . ' ' . $i['name'], 0, (int) $i['total'], (string) $i['number']);
        }
        foreach ($this->db->all(
            'SELECT i.number, i.paid_at, i.total, s.name FROM supplier_invoices i JOIN suppliers s ON s.id = i.supplier_id
             WHERE i.tenant_id = ? AND i.paid_at >= ? AND i.paid_at < ? ORDER BY i.paid_at',
            [$tid, $start, $end],
        ) as $i) {
            $day = substr((string) $i['paid_at'], 0, 10);
            $add('BQ', $day, $plan['suppliers'], 'Règlement ' . $i['number'] . ' ' . $i['name'], (int) $i['total'], 0, (string) $i['number']);
            $add('BQ', $day, $plan['bank'], 'Règlement ' . $i['number'] . ' ' . $i['name'], 0, (int) $i['total'], (string) $i['number']);
        }

        // Dépenses : charge hors taxes, TVA déductible, sortie de caisse ou de banque.
        foreach ($this->db->all('SELECT * FROM expenses WHERE tenant_id = ? AND cancelled_at IS NULL AND spent_on >= ? AND spent_on <= ? ORDER BY spent_on', [$tid, $from, $to]) as $e) {
            $journal = $e['method'] === 'cash' ? 'CA' : 'BQ';
            $piece = 'DEP-' . substr((string) $e['id'], -8);
            $charge = $plan[$e['category'] === 'bank' ? 'bank_fees' : (string) $e['category']] ?? $plan['other'];
            $add($journal, (string) $e['spent_on'], $charge, (string) $e['label'], (int) $e['amount'] - (int) $e['vat_amount'], 0, $piece);
            $add($journal, (string) $e['spent_on'], $plan['vat_deductible'], 'TVA ' . $e['label'], (int) $e['vat_amount'], 0, $piece);
            $add($journal, (string) $e['spent_on'], $plan[(string) $e['method']], (string) $e['label'], 0, (int) $e['amount'], $piece);
        }
        usort($out, static fn ($a, $b) => [$a['date'], $a['journal'], $a['piece']] <=> [$b['date'], $b['journal'], $b['piece']]);
        return $out;
    }

    /** Export des écritures (CSV point-virgule, montants entiers en FCFA) au format d'import des logiciels OHADA. */
    public function entriesCsv(string $from, string $to): string
    {
        $out = fopen('php://temp', 'w+');
        fputcsv($out, ['journal', 'date', 'compte', 'libelle', 'debit', 'credit', 'piece'], ';', '"', '');
        foreach ($this->entries($from, $to) as $e) {
            fputcsv($out, [$e['journal'], $e['date'], $e['account'], $e['label'], $e['debit'], $e['credit'], $e['piece']], ';', '"', '');
        }
        rewind($out);
        return "\u{FEFF}" . stream_get_contents($out);
    }

    /**
     * Journaux de caisse et de banque : soldes des mouvements de la période par compte de trésorerie.
     *
     * @return array<string, array{debit: int, credit: int, balance: int}>
     */
    public function journals(string $from, string $to): array
    {
        $plan = $this->plan();
        $out = [];
        foreach (['cash', 'bank', 'momo'] as $k) {
            $out[$k] = ['account' => $plan[$k], 'debit' => 0, 'credit' => 0, 'balance' => 0];
        }
        foreach ($this->entries($from, $to) as $e) {
            foreach (['cash', 'bank', 'momo'] as $k) {
                if ($e['account'] === $plan[$k]) {
                    $out[$k]['debit'] += $e['debit'];
                    $out[$k]['credit'] += $e['credit'];
                }
            }
        }
        foreach ($out as &$j) {
            $j['balance'] = $j['debit'] - $j['credit'];
        }
        return $out;
    }

    // ---------- Plan comptable ----------

    /** @return array<string, string> plan de l'officine : défauts SYSCOHADA remplacés compte par compte */
    public function plan(): array
    {
        $r = $this->db->one("SELECT setting_value FROM tenant_settings WHERE tenant_id = ? AND setting_key = 'accounting_plan'", [$this->ctx->require()]);
        $custom = $r === null ? [] : (array) json_decode((string) $r['setting_value'], true);
        return array_merge(self::DEFAULT_PLAN, array_intersect_key(array_map('strval', $custom), self::DEFAULT_PLAN));
    }

    /** @param array<string, mixed> $accounts */
    public function setPlan(array $accounts, string $userId): void
    {
        $clean = [];
        foreach ($accounts as $k => $v) {
            if (!array_key_exists($k, self::DEFAULT_PLAN) || !preg_match('/^\d{2,10}$/', (string) $v)) {
                throw new ApiException('validation_failed', 422, ['fields' => [$k => 'invalid']]);
            }
            $clean[$k] = (string) $v;
        }
        $json = json_encode($clean);
        $tid = $this->ctx->require();
        if ($this->db->one("SELECT id FROM tenant_settings WHERE tenant_id = ? AND setting_key = 'accounting_plan'", [$tid]) === null) {
            $this->db->insert('tenant_settings', ['id' => Ulid::generate(), 'tenant_id' => $tid, 'setting_key' => 'accounting_plan', 'setting_value' => $json, 'updated_at' => $this->clock->stamp()]);
        } else {
            $this->db->execute("UPDATE tenant_settings SET setting_value = ?, updated_at = ? WHERE tenant_id = ? AND setting_key = 'accounting_plan'", [$json, $this->clock->stamp(), $tid]);
        }
        $this->audit->record('finance.plan', ['tenant_id' => $tid, 'user_id' => $userId, 'entity' => 'settings', 'entity_id' => 'accounting_plan']);
    }

    // ---------- Outils ----------

    /** @return array{0: string, 1: string} bornes UTC de dates locales incluses */
    private function dates(string $from, string $to): array
    {
        $day = '/^\d{4}-\d{2}-\d{2}$/';
        if (!preg_match($day, $from) || !preg_match($day, $to) || $to < $from) {
            throw new ApiException('validation_failed', 422, ['fields' => ['from' => 'date']]);
        }
        $zone = $this->zone();
        $utc = new DateTimeZone('UTC');
        return [
            $this->clock->stamp((new DateTimeImmutable("$from 00:00:00", $zone))->setTimezone($utc)),
            $this->clock->stamp((new DateTimeImmutable("$to 00:00:00", $zone))->modify('+1 day')->setTimezone($utc)),
        ];
    }

    private function today(): string
    {
        return $this->clock->now()->setTimezone($this->zone())->format('Y-m-d');
    }

    private function zone(): DateTimeZone
    {
        $c = $this->db->one('SELECT c.timezone FROM tenants t JOIN countries c ON c.code = t.country_code WHERE t.id = ?', [$this->ctx->require()]);
        return new DateTimeZone((string) ($c['timezone'] ?? 'Africa/Douala'));
    }
}
