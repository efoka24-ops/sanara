<?php
declare(strict_types=1);

namespace Sanara\Modules\Reports;

use DateTimeImmutable;
use DateTimeZone;
use Sanara\Common\Clock;
use Sanara\Common\Errors\ApiException;
use Sanara\Common\Jobs\JobQueue;
use Sanara\Common\Persistence\Db;
use Sanara\Common\Tenancy\TenantContext;
use Sanara\Modules\Stock\StockService;

/**
 * US30 (T240 à T245, maquette C5) : rapports de ventes par période, vendeur, famille ou produit, marge au coût
 * des lots sortis, rotation, produits dormants, valorisation du stock, prévision simple et rapport hebdomadaire.
 */
final class ReportService
{
    public const GROUPS = ['day', 'seller', 'family', 'product'];
    public const DORMANT_DAYS = 90;

    /** @var array<string, array<string, int>> ventes de l'an dernier, par pharmacie, le temps d'une requête */
    private array $lastYear = [];

    public function __construct(
        private readonly Db $db,
        private readonly TenantContext $ctx,
        private readonly Clock $clock,
        private readonly StockService $stock,
        private readonly JobQueue $jobs,
        private readonly ?\Sanara\Modules\Notifications\NotificationService $notifications = null,
    ) {
    }

    /**
     * Ventes de la période (dates locales incluses). Un caissier ne voit que ses propres ventes ($onlyCashier).
     *
     * @return array{rows: list<array<string, mixed>>, totals: array<string, int>, from: string, to: string, group: string}
     */
    public function sales(string $from, string $to, string $group, ?string $onlyCashier = null): array
    {
        if (!in_array($group, self::GROUPS, true)) {
            throw new ApiException('validation_failed', 422, ['fields' => ['group' => 'invalid']]);
        }
        [$start, $end] = $this->range($from, $to);
        $tid = $this->ctx->require();
        $params = [$tid, $start, $end];
        $who = '';
        if ($onlyCashier !== null) {
            $who = ' AND s.cashier_id = ?';
            $params[] = $onlyCashier;
        }
        $lines = $this->db->all(
            "SELECT s.id AS sale_id, s.created_at, s.cashier_id, l.product_id, l.name, l.qty, l.line_total, l.vat_amount,
                    COALESCE(u.display_name, SUBSTR(u.email, 1, INSTR(u.email, '@') - 1)) AS seller, f.name AS family
             FROM sale_lines l JOIN sales s ON s.id = l.sale_id
             LEFT JOIN users u ON u.id = s.cashier_id
             LEFT JOIN products p ON p.id = l.product_id
             LEFT JOIN product_families f ON f.id = p.family_id
             WHERE s.tenant_id = ? AND s.status <> 'cancelled' AND s.created_at >= ? AND s.created_at < ?$who",
            $params,
        );
        $costs = $this->costs(array_values(array_unique(array_column($lines, 'sale_id'))));
        $zone = $this->zone();
        $rows = [];
        $tickets = [];
        foreach ($lines as $l) {
            $key = match ($group) {
                'day' => (new DateTimeImmutable((string) $l['created_at'], new DateTimeZone('UTC')))->setTimezone($zone)->format('Y-m-d'),
                'seller' => (string) $l['cashier_id'],
                'family' => (string) ($l['family'] ?? ''),
                'product' => (string) $l['product_id'],
            };
            $label = match ($group) {
                'day' => $key,
                'seller' => (string) ($l['seller'] ?? ''),
                'family' => $key !== '' ? $key : 'Sans famille',
                'product' => (string) $l['name'],
            };
            $rows[$key] ??= ['key' => $key, 'label' => $label, 'tickets' => 0, 'qty' => 0, 'revenue' => 0, 'revenue_ht' => 0, 'cost' => 0];
            $tickets[$key][(string) $l['sale_id']] = true;
            $rows[$key]['qty'] += (int) $l['qty'];
            $rows[$key]['revenue'] += (int) $l['line_total'];
            $rows[$key]['revenue_ht'] += (int) $l['line_total'] - (int) $l['vat_amount'];
            $rows[$key]['cost'] += $costs[(string) $l['sale_id']][(string) $l['product_id']] ?? 0;
        }
        $totals = ['tickets' => 0, 'qty' => 0, 'revenue' => 0, 'revenue_ht' => 0, 'cost' => 0, 'margin' => 0];
        $allTickets = [];
        foreach ($rows as $k => &$r) {
            $r['tickets'] = count($tickets[$k]);
            $r['margin'] = $r['revenue_ht'] - $r['cost'];
            $r['margin_bp'] = $r['revenue_ht'] > 0 ? intdiv($r['margin'] * 10000, $r['revenue_ht']) : 0;
            foreach (['qty', 'revenue', 'revenue_ht', 'cost', 'margin'] as $f) {
                $totals[$f] += $r[$f];
            }
            $allTickets += $tickets[$k];
        }
        unset($r);
        $totals['tickets'] = count($allTickets);
        $out = array_values($rows);
        usort($out, static fn ($a, $b) => $group === 'day' ? strcmp($a['key'], $b['key']) : $b['revenue'] <=> $a['revenue']);
        return ['rows' => $out, 'totals' => $totals, 'from' => $from, 'to' => $to, 'group' => $group];
    }

    /**
     * Rotation et produits dormants : couverture du stock en jours au rythme des 30 derniers jours,
     * et produits en stock sans vente depuis 90 jours (valeur immobilisée).
     *
     * @return array{rotation: list<array<string, mixed>>, dormant: list<array<string, mixed>>, value: int, dormant_value: int}
     */
    public function stock(): array
    {
        $tid = $this->ctx->require();
        $sold30 = $this->soldBetween($this->clock->stamp($this->clock->now()->modify('-30 days')), $this->clock->stamp($this->clock->now()->modify('+1 second')));
        $last = array_column($this->db->all(
            "SELECT l.product_id, MAX(s.created_at) AS at FROM sale_lines l JOIN sales s ON s.id = l.sale_id WHERE s.tenant_id = ? AND s.status <> 'cancelled' GROUP BY l.product_id",
            [$tid],
        ), 'at', 'product_id');
        $limit = $this->clock->stamp($this->clock->now()->modify('-' . self::DORMANT_DAYS . ' days'));
        $rotation = [];
        $dormant = [];
        $value = 0;
        $dormantValue = 0;
        foreach ($this->stock->overview() as $p) {
            $id = (string) $p['product_id'];
            $stock = (int) $p['available'];
            $sold = (int) ($sold30[$id] ?? 0);
            $value += (int) $p['value'];
            $rotation[] = [
                'product_id' => $id, 'name' => $p['name'], 'stock' => $stock, 'sold_30d' => $sold, 'value' => (int) $p['value'],
                'cover_days' => $sold > 0 ? intdiv($stock * 30, $sold) : null,
                // Prévision simple : un mois de ventes au rythme récent, ou la même période l'an dernier si plus forte.
                'forecast_30d' => max($sold, (int) ($this->lastYear()[$id] ?? 0)),
            ];
            $lastSale = $last[$id] ?? null;
            if ($stock > 0 && ($lastSale === null || $lastSale < $limit)) {
                $dormant[] = ['product_id' => $id, 'name' => $p['name'], 'stock' => $stock, 'value' => (int) $p['value'], 'last_sale' => $lastSale];
                $dormantValue += (int) $p['value'];
            }
        }
        usort($rotation, static fn ($a, $b) => $b['sold_30d'] <=> $a['sold_30d'] ?: strcmp((string) $a['name'], (string) $b['name']));
        usort($dormant, static fn ($a, $b) => $b['value'] <=> $a['value']);
        return ['rotation' => $rotation, 'dormant' => $dormant, 'value' => $value, 'dormant_value' => $dormantValue];
    }

    /** Export CSV (Excel) d'un rapport de ventes. */
    public function salesCsv(array $report): string
    {
        $out = fopen('php://temp', 'w+');
        fputcsv($out, ['groupe', 'tickets', 'quantite', 'ca_ttc', 'ca_ht', 'cout', 'marge', 'taux_marge'], ';', '"', '');
        foreach ($report['rows'] as $r) {
            fputcsv($out, [$r['label'], $r['tickets'], $r['qty'], $r['revenue'], $r['revenue_ht'], $r['cost'], $r['margin'], number_format($r['margin_bp'] / 100, 1, ',', '')], ';', '"', '');
        }
        $t = $report['totals'];
        fputcsv($out, ['TOTAL', $t['tickets'], $t['qty'], $t['revenue'], $t['revenue_ht'], $t['cost'], $t['margin'], ''], ';', '"', '');
        rewind($out);
        return "\u{FEFF}" . stream_get_contents($out);
    }

    /** Version imprimable (PDF par l'impression du navigateur) d'un rapport de ventes. */
    public function salesHtml(array $report, string $pharmacy): string
    {
        $e = static fn (mixed $v) => htmlspecialchars((string) $v, ENT_QUOTES);
        $m = static fn (int $v) => number_format($v, 0, ',', "\u{202F}");
        $title = ['day' => 'par jour', 'seller' => 'par vendeur', 'family' => 'par famille', 'product' => 'par produit'][$report['group']];
        $rows = '';
        foreach ($report['rows'] as $r) {
            $rows .= '<tr><td>' . $e($r['label']) . '</td><td class="n">' . $r['tickets'] . '</td><td class="n">' . $r['qty'] . '</td><td class="n">' . $m($r['revenue']) . '</td><td class="n">' . $m($r['margin']) . '</td><td class="n">' . number_format($r['margin_bp'] / 100, 1, ',', '') . ' %</td></tr>';
        }
        $t = $report['totals'];
        return '<!doctype html><html lang="fr"><head><meta charset="utf-8"><title>Rapport des ventes</title><style>'
            . 'body{font:13px system-ui,sans-serif;margin:24px;color:#14201a}h1{font-size:20px;margin:0 0 4px}table{width:100%;border-collapse:collapse;margin-top:16px}'
            . 'th,td{padding:6px 8px;border-bottom:1px solid #dfe7e2;text-align:left}.n{text-align:right}tfoot td{font-weight:700}p{color:#5b6b63;margin:0}</style></head><body>'
            . '<h1>Ventes ' . $e($title) . '</h1><p>' . $e($pharmacy) . ' · du ' . $e($report['from']) . ' au ' . $e($report['to']) . '</p>'
            . '<table><thead><tr><th></th><th class="n">Tickets</th><th class="n">Qté</th><th class="n">CA TTC (FCFA)</th><th class="n">Marge (FCFA)</th><th class="n">Taux</th></tr></thead><tbody>' . $rows . '</tbody>'
            . '<tfoot><tr><td>Total</td><td class="n">' . $t['tickets'] . '</td><td class="n">' . $t['qty'] . '</td><td class="n">' . $m($t['revenue']) . '</td><td class="n">' . $m($t['margin']) . '</td><td></td></tr></tfoot></table>'
            . '<p style="margin-top:12px">Marge = chiffre d’affaires hors taxes − coût d’achat des lots sortis.</p></body></html>';
    }

    /**
     * T244 : rapport de la semaine écoulée envoyé au titulaire le lundi, une seule fois par semaine.
     */
    public function sendWeekly(): int
    {
        $tid = $this->ctx->require();
        $today = $this->clock->now()->setTimezone($this->zone());
        if ((int) $today->format('N') !== 1) {
            return 0;
        }
        $week = $today->format('o-\WW');
        $sent = $this->db->one("SELECT setting_value FROM tenant_settings WHERE tenant_id = ? AND setting_key = 'weekly_report_sent'", [$tid]);
        if ($sent !== null && json_decode((string) $sent['setting_value'], true) === $week) {
            return 0;
        }
        $from = $today->modify('-7 days')->format('Y-m-d');
        $to = $today->modify('-1 day')->format('Y-m-d');
        $r = $this->sales($from, $to, 'day');
        $stock = $this->stock();
        $out = count(array_filter($this->stock->overview(), static fn ($p) => $p['state'] === 'out'));
        $money = static fn (int $v) => number_format($v, 0, ',', "\u{202F}") . ' FCFA';
        $n = 0;
        $this->notifications?->notify($tid, 'weekly_report', "Votre semaine du $from au $to", 'Chiffre d’affaires : ' . $money($r['totals']['revenue']), '/app/rapports');
        foreach ($this->db->all("SELECT id, email, locale FROM users WHERE tenant_id = ? AND role_code = 'owner' AND status = 'active'", [$tid]) as $u) {
            if ($this->notifications !== null && !$this->notifications->wants((string) $u['id'], 'weekly_report', 'email')) {
                continue;
            }
            $this->jobs->push('mail', ['template' => 'weekly_report', 'to' => $u['email'], 'locale' => $u['locale'] ?: 'fr', 'vars' => [
                'du' => $from, 'au' => $to, 'ca' => $money($r['totals']['revenue']), 'tickets' => (string) $r['totals']['tickets'],
                'marge' => $money($r['totals']['margin']), 'ruptures' => (string) $out, 'dormants' => $money($stock['dormant_value']),
            ]]);
            $n++;
        }
        $json = json_encode($week);
        if ($sent === null) {
            $this->db->insert('tenant_settings', ['id' => \Sanara\Common\Ulid::generate(), 'tenant_id' => $tid, 'setting_key' => 'weekly_report_sent', 'setting_value' => $json, 'updated_at' => $this->clock->stamp()]);
        } else {
            $this->db->execute("UPDATE tenant_settings SET setting_value = ?, updated_at = ? WHERE tenant_id = ? AND setting_key = 'weekly_report_sent'", [$json, $this->clock->stamp(), $tid]);
        }
        return $n;
    }

    /**
     * Coût d'achat des produits sortis par vente, au coût du lot (ou au coût moyen, à défaut de lot).
     *
     * @param list<string> $saleIds
     * @return array<string, array<string, int>>
     */
    private function costs(array $saleIds): array
    {
        $out = [];
        foreach (array_chunk($saleIds, 300) as $chunk) {
            $in = implode(',', array_fill(0, count($chunk), '?'));
            $rows = $this->db->all(
                "SELECT m.ref_id, m.product_id, SUM(-m.qty * COALESCE(l.unit_cost, p.average_cost, p.purchase_price, 0)) AS cost
                 FROM stock_movements m LEFT JOIN lots l ON l.id = m.lot_id JOIN products p ON p.id = m.product_id
                 WHERE m.tenant_id = ? AND m.kind = 'sale' AND m.ref_id IN ($in) GROUP BY m.ref_id, m.product_id",
                [$this->ctx->require(), ...$chunk],
            );
            foreach ($rows as $r) {
                $out[(string) $r['ref_id']][(string) $r['product_id']] = (int) $r['cost'];
            }
        }
        return $out;
    }

    /** @return array<string, int> */
    private function soldBetween(string $from, string $to): array
    {
        return array_map('intval', array_column($this->db->all(
            "SELECT l.product_id, SUM(l.qty) AS qty FROM sale_lines l JOIN sales s ON s.id = l.sale_id
             WHERE s.tenant_id = ? AND s.status <> 'cancelled' AND s.created_at >= ? AND s.created_at < ? GROUP BY l.product_id",
            [$this->ctx->require(), $from, $to],
        ), 'qty', 'product_id'));
    }

    /** @return array<string, int> ventes des 30 jours qui suivent la même date l'an dernier */
    private function lastYear(): array
    {
        $key = $this->ctx->require();
        return $this->lastYear[$key] ??= $this->soldBetween($this->clock->stamp($this->clock->now()->modify('-365 days')), $this->clock->stamp($this->clock->now()->modify('-335 days')));
    }

    /** @return array{0: string, 1: string} bornes UTC d'une période en dates locales incluses */
    private function range(string $from, string $to): array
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

    private function zone(): DateTimeZone
    {
        $c = $this->db->one('SELECT c.timezone FROM tenants t JOIN countries c ON c.code = t.country_code WHERE t.id = ?', [$this->ctx->require()]);
        return new DateTimeZone((string) ($c['timezone'] ?? 'Africa/Douala'));
    }
}
