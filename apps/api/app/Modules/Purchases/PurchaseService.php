<?php
declare(strict_types=1);

namespace Sanara\Modules\Purchases;

use Sanara\Common\Audit\AuditLogger;
use Sanara\Common\Clock;
use Sanara\Common\Errors\ApiException;
use Sanara\Common\Jobs\JobQueue;
use Sanara\Common\Persistence\Db;
use Sanara\Common\Tenancy\TenantContext;
use Sanara\Common\Tenancy\TenantDb;
use Sanara\Common\Ulid;
use Sanara\Modules\Stock\StockService;

/**
 * US15, US16 (maquette H9) : fournisseurs, bons de commande, réceptions avec lot et péremption,
 * prix moyen pondéré, factures et dettes, suggestions de commande et retours fournisseurs.
 */
final class PurchaseService
{
    /** Péremption courte à la réception : moins de 6 mois (US15, scénario 4). */
    public const SHORT_EXPIRY_MONTHS = 6;
    /** Rappel des échéances fournisseurs : 3 jours avant. */
    public const DUE_REMINDER_DAYS = 3;

    private readonly AuditLogger $audit;

    public function __construct(
        private readonly Db $db,
        private readonly TenantDb $tdb,
        private readonly TenantContext $ctx,
        private readonly Clock $clock,
        private readonly StockService $stock,
        private readonly JobQueue $jobs,
        private readonly ?\Sanara\Modules\Notifications\NotificationService $notifications = null,
    ) {
        $this->audit = new AuditLogger($db, $clock);
    }

    // ---------- Fournisseurs ----------

    /** @return list<array<string, mixed>> */
    public function suppliers(): array
    {
        return array_map($this->castSupplier(...), $this->tdb->select('suppliers', [], 'name'));
    }

    /** @param array<string, mixed> $in */
    public function saveSupplier(?string $id, array $in, string $userId): string
    {
        $name = trim((string) ($in['name'] ?? ''));
        $days = $in['payment_days'] ?? 30;
        $email = trim((string) ($in['email'] ?? ''));
        $errors = [];
        if ($name === '' || mb_strlen($name) > 160) {
            $errors['name'] = 'required';
        }
        if (!is_int($days) || $days < 0 || $days > 180) {
            $errors['payment_days'] = 'range';
        }
        if ($email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            $errors['email'] = 'email';
        }
        if ($errors !== []) {
            throw new ApiException('validation_failed', 422, ['fields' => $errors]);
        }
        $row = [
            'name' => $name, 'phone' => trim((string) ($in['phone'] ?? '')) ?: null, 'email' => $email ?: null,
            'address' => mb_substr(trim((string) ($in['address'] ?? '')), 0, 255) ?: null, 'payment_days' => $days,
            'active' => ($in['active'] ?? true) ? 1 : 0, 'updated_at' => $this->clock->stamp(),
        ];
        if ($id === null) {
            $id = Ulid::generate();
            $this->tdb->insert('suppliers', ['id' => $id, 'created_at' => $this->clock->stamp()] + $row);
        } elseif ($this->tdb->update('suppliers', $row, ['id' => $id]) !== 1) {
            throw new ApiException('not_found', 404);
        }
        $this->audit->record('supplier.save', ['tenant_id' => $this->ctx->require(), 'user_id' => $userId, 'entity' => 'supplier', 'entity_id' => $id]);
        return $id;
    }

    /** Fournisseur habituel d'un produit, utilisé pour regrouper les suggestions. */
    public function setDefaultSupplier(string $productId, ?string $supplierId): void
    {
        if ($supplierId !== null) {
            $this->supplier($supplierId);
        }
        if ($this->tdb->update('products', ['default_supplier_id' => $supplierId], ['id' => $productId]) !== 1) {
            throw new ApiException('not_found', 404);
        }
    }

    // ---------- Bons de commande ----------

    /**
     * @param list<array{product_id?: string, qty?: int, unit_cost?: int}> $lines
     */
    public function createOrder(string $supplierId, array $lines, ?string $note, string $userId): string
    {
        $this->supplier($supplierId);
        $clean = $this->orderLines($lines);
        $id = Ulid::generate();
        $now = $this->clock->stamp();
        $this->db->transaction(function () use ($id, $supplierId, $clean, $note, $userId, $now): void {
            $this->tdb->insert('purchase_orders', [
                'id' => $id, 'number' => $this->nextNumber('purchase_orders', 'BC'), 'supplier_id' => $supplierId, 'status' => 'draft',
                'note' => $note !== null ? mb_substr(trim($note), 0, 255) : null, 'created_by' => $userId, 'created_at' => $now, 'updated_at' => $now,
            ]);
            foreach ($clean as $l) {
                $this->tdb->insert('purchase_order_lines', ['id' => Ulid::generate(), 'order_id' => $id, 'product_id' => $l['product_id'], 'qty_ordered' => $l['qty'], 'qty_received' => 0, 'unit_cost' => $l['unit_cost']]);
            }
        });
        $this->audit->record('purchase_order.create', ['tenant_id' => $this->ctx->require(), 'user_id' => $userId, 'entity' => 'purchase_order', 'entity_id' => $id]);
        return $id;
    }

    /** Brouillon envoyé au fournisseur : il ne se modifie plus, il attend la livraison. */
    public function sendOrder(string $orderId, string $userId): void
    {
        $now = $this->clock->stamp();
        if ($this->tdb->update('purchase_orders', ['status' => 'sent', 'sent_at' => $now, 'updated_at' => $now], ['id' => $orderId, 'status' => 'draft']) !== 1) {
            throw new ApiException('conflict', 409);
        }
        $this->audit->record('purchase_order.send', ['tenant_id' => $this->ctx->require(), 'user_id' => $userId, 'entity' => 'purchase_order', 'entity_id' => $orderId]);
    }

    public function cancelOrder(string $orderId, string $userId): void
    {
        $o = $this->order($orderId);
        if (!in_array($o['status'], ['draft', 'sent'], true)) {
            throw new ApiException('conflict', 409);
        }
        $this->tdb->update('purchase_orders', ['status' => 'cancelled', 'updated_at' => $this->clock->stamp()], ['id' => $orderId]);
        $this->audit->record('purchase_order.cancel', ['tenant_id' => $this->ctx->require(), 'user_id' => $userId, 'entity' => 'purchase_order', 'entity_id' => $orderId]);
    }

    /** @return list<array<string, mixed>> */
    public function orders(?string $status = null): array
    {
        $tid = $this->ctx->require();
        $rows = $this->db->all(
            'SELECT o.id, o.number, o.status, o.created_at, o.sent_at, o.supplier_id, s.name AS supplier,
                    COALESCE(SUM(l.qty_ordered * l.unit_cost), 0) AS total, COALESCE(SUM(l.qty_ordered), 0) AS ordered, COALESCE(SUM(l.qty_received), 0) AS received
             FROM purchase_orders o JOIN suppliers s ON s.id = o.supplier_id
             LEFT JOIN purchase_order_lines l ON l.order_id = o.id
             WHERE o.tenant_id = ?' . ($status !== null ? ' AND o.status = ?' : '') . '
             GROUP BY o.id, o.number, o.status, o.created_at, o.sent_at, o.supplier_id, s.name
             ORDER BY o.created_at DESC',
            $status !== null ? [$tid, $status] : [$tid],
        );
        return array_map(static fn (array $r) => ['total' => (int) $r['total'], 'ordered' => (int) $r['ordered'], 'received' => (int) $r['received']] + $r, $rows);
    }

    /** @return array<string, mixed> */
    public function order(string $orderId): array
    {
        $o = $this->tdb->select('purchase_orders', ['id' => $orderId], null, 1)[0] ?? throw new ApiException('not_found', 404);
        $o['supplier'] = $this->supplier((string) $o['supplier_id'])['name'];
        $o['lines'] = array_map(static fn (array $l) => [
            'id' => $l['id'], 'product_id' => $l['product_id'], 'name' => $l['name'], 'qty_ordered' => (int) $l['qty_ordered'],
            'qty_received' => (int) $l['qty_received'], 'remaining' => max(0, (int) $l['qty_ordered'] - (int) $l['qty_received']), 'unit_cost' => (int) $l['unit_cost'],
        ], $this->db->all('SELECT l.*, p.name FROM purchase_order_lines l JOIN products p ON p.id = l.product_id WHERE l.order_id = ? AND l.tenant_id = ? ORDER BY p.name', [$orderId, $this->ctx->require()]));
        return $o;
    }

    // ---------- Réceptions ----------

    /**
     * Réception d'une livraison, ligne par ligne, lot et péremption obligatoires. Rattachée à un bon de commande,
     * elle en décompte les quantités : le reliquat reste ouvert (statut « partial »). Chaque ligne entre en stock,
     * met à jour le prix d'achat et le prix moyen pondéré du produit.
     *
     * @param array<string, mixed> $in order_id?, supplier_id?, delivery_note?, lines[{order_line_id?, product_id?, lot_number, expiry, qty, unit_cost?}]
     * @return array{id: string, number: string, total: int, short_dated: list<array{product: string, lot: string, expiry: string}>}
     */
    public function receive(array $in, string $userId): array
    {
        $orderId = isset($in['order_id']) && $in['order_id'] !== '' ? (string) $in['order_id'] : null;
        $order = $orderId !== null ? $this->order($orderId) : null;
        if ($order !== null && !in_array($order['status'], ['sent', 'partial'], true)) {
            throw new ApiException('conflict', 409, ['order' => $order['status']]);
        }
        $supplierId = $order !== null ? (string) $order['supplier_id'] : (string) ($in['supplier_id'] ?? '');
        $this->supplier($supplierId);
        $orderLines = $order !== null ? array_column($order['lines'], null, 'id') : [];

        $lines = [];
        $errors = [];
        foreach ((array) ($in['lines'] ?? []) as $i => $l) {
            $lineId = isset($l['order_line_id']) ? (string) $l['order_line_id'] : null;
            $ol = $lineId !== null ? ($orderLines[$lineId] ?? null) : null;
            if ($lineId !== null && $ol === null) {
                $errors["lines.$i.order_line_id"] = 'invalid';
                continue;
            }
            $productId = $ol['product_id'] ?? (string) ($l['product_id'] ?? '');
            $qty = $l['qty'] ?? null;
            $lot = trim((string) ($l['lot_number'] ?? ''));
            $expiry = trim((string) ($l['expiry'] ?? ''));
            $cost = $l['unit_cost'] ?? ($ol['unit_cost'] ?? null);
            if (!is_int($qty) || $qty <= 0) {
                $errors["lines.$i.qty"] = 'invalid';
            }
            if ($lot === '') {
                $errors["lines.$i.lot_number"] = 'required';
            }
            if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $expiry)) {
                $errors["lines.$i.expiry"] = 'required';
            }
            if (!is_int($cost) || $cost < 0) {
                $errors["lines.$i.unit_cost"] = 'invalid';
            }
            if ($ol !== null && is_int($qty) && $qty > $ol['remaining']) {
                $errors["lines.$i.qty"] = 'more_than_ordered';
            }
            $lines[] = ['order_line_id' => $lineId, 'product_id' => $productId, 'qty' => $qty, 'lot' => $lot, 'expiry' => $expiry, 'cost' => $cost];
        }
        if ($lines === []) {
            $errors['lines'] = 'required';
        }
        if ($errors !== []) {
            throw new ApiException('validation_failed', 422, ['fields' => $errors]);
        }

        $id = Ulid::generate();
        $number = $this->nextNumber('purchase_receipts', 'BR');
        $now = $this->clock->stamp();
        $limit = $this->clock->now()->modify('+' . self::SHORT_EXPIRY_MONTHS . ' months')->format('Y-m-d');
        $short = [];
        $total = 0;
        $note = trim((string) ($in['delivery_note'] ?? '')) ?: null;
        $this->db->transaction(function () use ($id, $number, $now, $limit, $lines, $order, $orderId, $supplierId, $note, $userId, &$short, &$total): void {
            foreach ($lines as $l) {
                $product = $this->tdb->select('products', ['id' => $l['product_id']], null, 1)[0] ?? throw new ApiException('not_found', 404, ['product_id' => $l['product_id']]);
                $before = (int) $this->stock->onHand($l['product_id'])['on_hand'];
                $this->stock->receive(['product_id' => $l['product_id'], 'lot_number' => $l['lot'], 'expiry' => $l['expiry'], 'quantity' => $l['qty'], 'unit_cost' => $l['cost'], 'reason' => $note ?? $number], $userId);
                // Prix moyen pondéré : stock déjà présent à son coût moyen, plus la quantité reçue à son coût.
                $previous = (int) ($product['average_cost'] ?? $product['purchase_price'] ?? 0);
                $held = max(0, $before);
                $average = intdiv($held * $previous + $l['qty'] * $l['cost'] + intdiv($held + $l['qty'], 2), $held + $l['qty']);
                $this->tdb->update('products', ['purchase_price' => $l['cost'], 'average_cost' => $average, 'updated_at' => $now], ['id' => $l['product_id']]);
                $isShort = $l['expiry'] < $limit;
                if ($isShort) {
                    $short[] = ['product' => (string) $product['name'], 'lot' => $l['lot'], 'expiry' => $l['expiry']];
                }
                $this->tdb->insert('purchase_receipt_lines', [
                    'id' => Ulid::generate(), 'receipt_id' => $id, 'order_line_id' => $l['order_line_id'], 'product_id' => $l['product_id'],
                    'lot_number' => $l['lot'], 'expiry' => $l['expiry'], 'qty' => $l['qty'], 'unit_cost' => $l['cost'], 'short_dated' => $isShort ? 1 : 0,
                ]);
                if ($l['order_line_id'] !== null) {
                    $this->db->execute('UPDATE purchase_order_lines SET qty_received = qty_received + ? WHERE id = ? AND tenant_id = ?', [$l['qty'], $l['order_line_id'], $this->ctx->require()]);
                }
                $total += $l['qty'] * $l['cost'];
            }
            $this->tdb->insert('purchase_receipts', ['id' => $id, 'number' => $number, 'order_id' => $orderId, 'supplier_id' => $supplierId, 'delivery_note' => $note, 'total' => $total, 'received_by' => $userId, 'created_at' => $now]);
            if ($order !== null) {
                $left = (int) ($this->db->one('SELECT COALESCE(SUM(qty_ordered - qty_received), 0) AS n FROM purchase_order_lines WHERE order_id = ? AND tenant_id = ?', [$orderId, $this->ctx->require()])['n'] ?? 0);
                $this->tdb->update('purchase_orders', ['status' => $left > 0 ? 'partial' : 'received', 'updated_at' => $now], ['id' => $orderId]);
            }
        });
        $this->audit->record('purchase.receive', ['tenant_id' => $this->ctx->require(), 'user_id' => $userId, 'entity' => 'purchase_receipt', 'entity_id' => $id, 'after' => ['total' => $total]]);
        return ['id' => $id, 'number' => $number, 'total' => $total, 'short_dated' => $short];
    }

    /** @return list<array<string, mixed>> */
    public function receipts(): array
    {
        return array_map(
            static fn (array $r) => ['total' => (int) $r['total']] + $r,
            $this->db->all(
                'SELECT r.id, r.number, r.created_at, r.delivery_note, r.total, r.order_id, s.name AS supplier, i.number AS invoice, i.gap
                 FROM purchase_receipts r JOIN suppliers s ON s.id = r.supplier_id
                 LEFT JOIN supplier_invoices i ON i.receipt_id = r.id
                 WHERE r.tenant_id = ? ORDER BY r.created_at DESC LIMIT 200',
                [$this->ctx->require()],
            ),
        );
    }

    // ---------- Factures et dettes ----------

    /**
     * Facture fournisseur rapprochée d'une réception : l'écart avec le total reçu est signalé (US15, scénario 3).
     * L'échéance vient de la facture, ou du délai de paiement du fournisseur.
     *
     * @param array<string, mixed> $in receipt_id, number, invoice_date, due_date?, total
     * @return array{id: string, gap: int, due_date: string}
     */
    public function recordInvoice(array $in, string $userId): array
    {
        $receipt = $this->tdb->select('purchase_receipts', ['id' => (string) ($in['receipt_id'] ?? '')], null, 1)[0] ?? throw new ApiException('not_found', 404);
        if ($this->tdb->select('supplier_invoices', ['receipt_id' => $receipt['id']], null, 1) !== []) {
            throw new ApiException('conflict', 409);
        }
        $number = trim((string) ($in['number'] ?? ''));
        $date = (string) ($in['invoice_date'] ?? '');
        $total = $in['total'] ?? null;
        $errors = [];
        if ($number === '') {
            $errors['number'] = 'required';
        }
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
            $errors['invoice_date'] = 'required';
        }
        if (!is_int($total) || $total < 0) {
            $errors['total'] = 'invalid';
        }
        $due = (string) ($in['due_date'] ?? '');
        if ($due !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $due)) {
            $errors['due_date'] = 'invalid';
        }
        if ($errors !== []) {
            throw new ApiException('validation_failed', 422, ['fields' => $errors]);
        }
        if ($due === '') {
            $days = (int) $this->supplier((string) $receipt['supplier_id'])['payment_days'];
            $due = (new \DateTimeImmutable($date))->modify("+$days days")->format('Y-m-d');
        }
        $id = Ulid::generate();
        $gap = $total - (int) $receipt['total'];
        $this->tdb->insert('supplier_invoices', [
            'id' => $id, 'supplier_id' => $receipt['supplier_id'], 'receipt_id' => $receipt['id'], 'number' => mb_substr($number, 0, 60),
            'invoice_date' => $date, 'due_date' => $due, 'total' => $total, 'gap' => $gap, 'created_at' => $this->clock->stamp(),
        ]);
        $this->audit->record('supplier_invoice.record', ['tenant_id' => $this->ctx->require(), 'user_id' => $userId, 'entity' => 'supplier_invoice', 'entity_id' => $id, 'after' => ['gap' => $gap]]);
        return ['id' => $id, 'gap' => $gap, 'due_date' => $due];
    }

    public function payInvoice(string $id, string $reference, string $userId): void
    {
        if ($this->tdb->update('supplier_invoices', ['paid_at' => $this->clock->stamp(), 'payment_ref' => mb_substr(trim($reference), 0, 80) ?: null], ['id' => $id, 'paid_at' => null]) !== 1) {
            throw new ApiException('conflict', 409);
        }
        $this->audit->record('supplier_invoice.pay', ['tenant_id' => $this->ctx->require(), 'user_id' => $userId, 'entity' => 'supplier_invoice', 'entity_id' => $id]);
    }

    /**
     * Échéancier des dettes : factures non payées, de la plus urgente à la plus lointaine, avec les jours restants.
     *
     * @return array{items: list<array<string, mixed>>, total: int, overdue: int, due_soon: int}
     */
    public function debts(): array
    {
        $today = $this->today();
        $rows = $this->db->all(
            'SELECT i.id, i.number, i.invoice_date, i.due_date, i.total, i.gap, s.name AS supplier
             FROM supplier_invoices i JOIN suppliers s ON s.id = i.supplier_id
             WHERE i.tenant_id = ? AND i.paid_at IS NULL ORDER BY i.due_date, i.number',
            [$this->ctx->require()],
        );
        $items = [];
        $out = ['total' => 0, 'overdue' => 0, 'due_soon' => 0];
        foreach ($rows as $r) {
            $days = (int) round((strtotime((string) $r['due_date'] . ' UTC') - strtotime($today . ' UTC')) / 86400);
            $items[] = ['total' => (int) $r['total'], 'gap' => (int) $r['gap'], 'days_left' => $days] + $r;
            $out['total'] += (int) $r['total'];
            if ($days < 0) {
                $out['overdue']++;
            } elseif ($days <= self::DUE_REMINDER_DAYS) {
                $out['due_soon']++;
            }
        }
        return ['items' => $items] + $out;
    }

    /** Job quotidien : un e-mail au titulaire pour chaque échéance des 3 prochains jours, une seule fois. */
    public function remindDebts(): int
    {
        $tid = $this->ctx->require();
        $limit = $this->clock->now()->modify('+' . self::DUE_REMINDER_DAYS . ' days')->format('Y-m-d');
        $due = $this->db->all(
            'SELECT i.id, i.number, i.due_date, i.total, s.name AS supplier FROM supplier_invoices i JOIN suppliers s ON s.id = i.supplier_id
             WHERE i.tenant_id = ? AND i.paid_at IS NULL AND i.reminded_at IS NULL AND i.due_date <= ?',
            [$tid, $limit],
        );
        $owners = [];
        foreach ($this->db->all("SELECT id, email, locale FROM users WHERE tenant_id = ? AND role_code = 'owner' AND status = 'active'", [$tid]) as $o) {
            // US35 : l'e-mail part seulement si le titulaire ne l'a pas désactivé.
            if ($this->notifications === null || $this->notifications->wants((string) $o['id'], 'supplier_due', 'email')) {
                $owners[(string) $o['email']] = (string) $o['locale'];
            }
        }
        foreach ($due as $d) {
            $this->notifications?->notify($tid, 'supplier_due', "Échéance fournisseur : {$d['number']} le {$d['due_date']}", "{$d['supplier']} · " . number_format((int) $d['total'], 0, ',', " ") . ' FCFA', '/app/achats');
            foreach ($owners as $email => $locale) {
                $this->jobs->push('mail', ['template' => 'supplier_due', 'to' => $email, 'locale' => $locale ?: 'fr', 'vars' => [
                    'fournisseur' => $d['supplier'], 'facture' => $d['number'], 'echeance' => $d['due_date'], 'montant' => number_format((int) $d['total'], 0, ',', "\u{202F}") . ' FCFA',
                ]]);
            }
            $this->tdb->update('supplier_invoices', ['reminded_at' => $this->clock->stamp()], ['id' => $d['id']]);
        }
        return count($due);
    }

    // ---------- Suggestions de commande ----------

    /**
     * Produits au niveau de leur seuil ou en dessous. Besoin = un mois de ventes (ou, si plus fort, les ventes de la même
     * période l'an dernier : saisonnalité simple) plus le stock minimum, moins le stock présent, arrondi à la dizaine.
     *
     * @return list<array{product_id: string, name: string, stock: int, min: int, sold_30d: int, last_year: int, suggested: int, unit_cost: int, supplier_id: ?string, supplier: ?string}>
     */
    public function suggestions(): array
    {
        $tid = $this->ctx->require();
        $now = $this->clock->now();
        $stamp = fn (string $mod) => $this->clock->stamp($now->modify($mod));
        $sold = fn (string $from, string $to) => array_column($this->db->all(
            "SELECT l.product_id, SUM(l.qty) AS qty FROM sale_lines l JOIN sales s ON s.id = l.sale_id
             WHERE s.tenant_id = ? AND s.status <> 'cancelled' AND s.created_at >= ? AND s.created_at < ? GROUP BY l.product_id",
            [$tid, $from, $to],
        ), 'qty', 'product_id');
        // Borne haute juste après maintenant : la vente de l'instant compte.
        $recent = $sold($stamp('-30 days'), $stamp('+1 second'));
        $lastYear = $sold($stamp('-365 days'), $stamp('-335 days'));
        $suppliers = array_column($this->tdb->select('suppliers'), 'name', 'id');
        $products = array_column($this->tdb->select('products', ['active' => 1]), null, 'id');
        $out = [];
        foreach ($this->stock->overview() as $row) {
            $id = (string) $row['product_id'];
            $min = (int) $row['min_stock'];
            $stock = (int) $row['available'];
            if ($min <= 0 || $stock > $min) {
                continue;
            }
            $month = (int) ($recent[$id] ?? 0);
            $season = (int) ($lastYear[$id] ?? 0);
            $need = max($month, $season) + $min - $stock;
            $qty = (int) (ceil(max(0, $need) / 10) * 10);
            if ($qty <= 0) {
                continue;
            }
            $p = $products[$id] ?? [];
            $sid = $p['default_supplier_id'] ?? null;
            $out[] = [
                'product_id' => $id, 'name' => (string) $row['name'], 'stock' => $stock, 'min' => $min, 'sold_30d' => $month, 'last_year' => $season,
                'suggested' => $qty, 'unit_cost' => (int) ($p['purchase_price'] ?? 0), 'supplier_id' => $sid, 'supplier' => $sid !== null ? ($suppliers[$sid] ?? null) : null,
            ];
        }
        usort($out, static fn ($a, $b) => [$a['supplier'] ?? "\u{FFFF}", $a['name']] <=> [$b['supplier'] ?? "\u{FFFF}", $b['name']]);
        return $out;
    }

    /**
     * Un brouillon de commande par fournisseur habituel (US16, scénario 1). Les produits sans fournisseur
     * habituel restent dans la liste pour être rattachés à la main.
     *
     * @return array{orders: list<string>, without_supplier: list<string>}
     */
    public function draftsFromSuggestions(string $userId): array
    {
        $by = [];
        $without = [];
        foreach ($this->suggestions() as $s) {
            if ($s['supplier_id'] === null) {
                $without[] = $s['name'];
                continue;
            }
            $by[$s['supplier_id']][] = ['product_id' => $s['product_id'], 'qty' => $s['suggested'], 'unit_cost' => $s['unit_cost']];
        }
        $orders = [];
        foreach ($by as $supplier => $lines) {
            $orders[] = $this->createOrder((string) $supplier, $lines, 'Suggestion de commande', $userId);
        }
        return ['orders' => $orders, 'without_supplier' => $without];
    }

    // ---------- Retours fournisseurs ----------

    /**
     * Retour d'un lot au fournisseur : le stock baisse et un avoir attendu est créé (US16, scénario 2).
     *
     * @param array<string, mixed> $in supplier_id, lot_id, qty, reason
     * @return array{id: string, number: string, credit_amount: int}
     */
    public function returnToSupplier(array $in, string $userId): array
    {
        $supplierId = (string) ($in['supplier_id'] ?? '');
        $this->supplier($supplierId);
        $lot = $this->tdb->select('lots', ['id' => (string) ($in['lot_id'] ?? '')], null, 1)[0] ?? throw new ApiException('not_found', 404);
        $qty = $in['qty'] ?? null;
        $reason = trim((string) ($in['reason'] ?? ''));
        if (!is_int($qty) || $qty <= 0 || $reason === '') {
            throw new ApiException('validation_failed', 422, ['fields' => [!is_int($qty) || $qty <= 0 ? 'qty' : 'reason' => 'invalid']]);
        }
        $id = Ulid::generate();
        $number = $this->nextNumber('supplier_returns', 'RF');
        $credit = $qty * (int) $lot['unit_cost'];
        $this->db->transaction(function () use ($id, $number, $supplierId, $lot, $qty, $reason, $credit, $userId): void {
            $this->stock->adjust((string) $lot['product_id'], (string) $lot['id'], -$qty, "Retour fournisseur $number : $reason", $userId, 'supplier_return');
            $this->tdb->insert('supplier_returns', [
                'id' => $id, 'number' => $number, 'supplier_id' => $supplierId, 'product_id' => $lot['product_id'], 'lot_id' => $lot['id'], 'qty' => $qty,
                'unit_cost' => (int) $lot['unit_cost'], 'reason' => mb_substr($reason, 0, 190), 'credit_amount' => $credit, 'created_by' => $userId, 'created_at' => $this->clock->stamp(),
            ]);
        });
        $this->audit->record('supplier_return.create', ['tenant_id' => $this->ctx->require(), 'user_id' => $userId, 'entity' => 'supplier_return', 'entity_id' => $id, 'after' => ['credit' => $credit]]);
        return ['id' => $id, 'number' => $number, 'credit_amount' => $credit];
    }

    public function creditReceived(string $returnId, string $userId): void
    {
        if ($this->tdb->update('supplier_returns', ['credit_received_at' => $this->clock->stamp()], ['id' => $returnId, 'credit_received_at' => null]) !== 1) {
            throw new ApiException('conflict', 409);
        }
        $this->audit->record('supplier_return.credit', ['tenant_id' => $this->ctx->require(), 'user_id' => $userId, 'entity' => 'supplier_return', 'entity_id' => $returnId]);
    }

    /** @return list<array<string, mixed>> */
    public function returns(): array
    {
        return array_map(static fn (array $r) => ['qty' => (int) $r['qty'], 'credit_amount' => (int) $r['credit_amount']] + $r, $this->db->all(
            'SELECT r.id, r.number, r.created_at, r.qty, r.reason, r.credit_amount, r.credit_received_at, p.name AS product, l.lot_number, s.name AS supplier
             FROM supplier_returns r JOIN products p ON p.id = r.product_id JOIN lots l ON l.id = r.lot_id JOIN suppliers s ON s.id = r.supplier_id
             WHERE r.tenant_id = ? ORDER BY r.created_at DESC',
            [$this->ctx->require()],
        ));
    }

    // ---------- Outils ----------

    /** @return array<string, mixed> */
    private function supplier(string $id): array
    {
        return $this->tdb->select('suppliers', ['id' => $id], null, 1)[0] ?? throw new ApiException('validation_failed', 422, ['fields' => ['supplier_id' => 'invalid']]);
    }

    /** @param array<string, mixed> $s @return array<string, mixed> */
    private function castSupplier(array $s): array
    {
        return ['payment_days' => (int) $s['payment_days'], 'active' => (int) $s['active'] === 1] + $s;
    }

    /**
     * @param list<array<string, mixed>> $lines
     * @return list<array{product_id: string, qty: int, unit_cost: int}>
     */
    private function orderLines(array $lines): array
    {
        $out = [];
        $errors = [];
        foreach ($lines as $i => $l) {
            $pid = (string) ($l['product_id'] ?? '');
            $qty = $l['qty'] ?? null;
            $cost = $l['unit_cost'] ?? 0;
            if ($this->tdb->select('products', ['id' => $pid], null, 1) === []) {
                $errors["lines.$i.product_id"] = 'invalid';
            }
            if (!is_int($qty) || $qty <= 0) {
                $errors["lines.$i.qty"] = 'invalid';
            }
            if (!is_int($cost) || $cost < 0) {
                $errors["lines.$i.unit_cost"] = 'invalid';
            }
            $out[] = ['product_id' => $pid, 'qty' => (int) $qty, 'unit_cost' => (int) $cost];
        }
        if ($out === []) {
            $errors['lines'] = 'required';
        }
        if ($errors !== []) {
            throw new ApiException('validation_failed', 422, ['fields' => $errors]);
        }
        return $out;
    }

    /** Numéro lisible par année : BC-2026-0001 (commande), BR (réception), RF (retour fournisseur). */
    private function nextNumber(string $table, string $prefix): string
    {
        $year = substr($this->clock->stamp(), 0, 4);
        $n = (int) ($this->db->one("SELECT COUNT(*) AS n FROM $table WHERE tenant_id = ? AND number LIKE ?", [$this->ctx->require(), "$prefix-$year-%"])['n'] ?? 0);
        return sprintf('%s-%s-%04d', $prefix, $year, $n + 1);
    }

    private function today(): string
    {
        $tz = $this->db->one('SELECT c.timezone FROM tenants t JOIN countries c ON c.code = t.country_code WHERE t.id = ?', [$this->ctx->require()]);
        return $this->clock->now()->setTimezone(new \DateTimeZone((string) ($tz['timezone'] ?? 'Africa/Douala')))->format('Y-m-d');
    }
}
