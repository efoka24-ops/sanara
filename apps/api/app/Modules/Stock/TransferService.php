<?php
declare(strict_types=1);

namespace Sanara\Modules\Stock;

use Sanara\Common\Audit\AuditLogger;
use Sanara\Common\Clock;
use Sanara\Common\Errors\ApiException;
use Sanara\Common\Persistence\Db;
use Sanara\Common\Tenancy\TenantContext;
use Sanara\Common\Tenancy\TenantDb;
use Sanara\Common\Ulid;

/**
 * US9 (T216 à T218) : transfert d'un lot vers une autre pharmacie de la même chaîne. L'expéditeur sort le lot,
 * qui reste « en transit » ; la pharmacie destinataire accuse réception avec le code et le lot entre dans son stock
 * (produit créé chez elle s'il n'existe pas). Un transfert en transit peut être annulé : le stock revient.
 */
final class TransferService
{
    private readonly AuditLogger $audit;

    public function __construct(
        private readonly Db $db,
        private readonly TenantDb $tdb,
        private readonly TenantContext $ctx,
        private readonly Clock $clock,
        private readonly StockService $stock,
        private readonly \Sanara\Modules\Catalog\CatalogService $catalog,
    ) {
        $this->audit = new AuditLogger($db, $clock);
    }

    /** @return array{id: string, code: string} */
    public function send(string $lotId, int $qty, ?string $note, string $userId): array
    {
        $lot = $this->tdb->select('lots', ['id' => $lotId], null, 1)[0] ?? throw new ApiException('not_found', 404);
        if ($qty <= 0) {
            throw new ApiException('validation_failed', 422, ['fields' => ['qty' => 'invalid']]);
        }
        $product = $this->tdb->select('products', ['id' => $lot['product_id']], null, 1)[0];
        $code = 'TR-' . strtoupper(substr(strtr(base64_encode(random_bytes(6)), '+/=', 'XYZ'), 0, 6));
        $id = Ulid::generate();
        $this->db->transaction(function () use ($id, $code, $lot, $product, $qty, $note, $userId): void {
            $this->stock->adjust((string) $lot['product_id'], (string) $lot['id'], -$qty, "Transfert $code", $userId, 'transfer_out');
            $this->tdb->insert('stock_transfers', [
                'id' => $id, 'code' => $code, 'product_name' => $product['name'], 'product_dci' => $product['dci'], 'product_id' => $product['id'],
                'lot_id' => $lot['id'], 'lot_number' => $lot['lot_number'], 'expiry' => $lot['expiry'], 'unit_cost' => (int) $lot['unit_cost'], 'qty' => $qty,
                'note' => $note !== null ? mb_substr(trim($note), 0, 190) : null, 'status' => 'in_transit', 'sent_by' => $userId, 'sent_at' => $this->clock->stamp(),
                'receiver_tenant_id' => null, 'received_by' => null, 'received_at' => null,
            ]);
        });
        $this->audit->record('transfer.send', ['tenant_id' => $this->ctx->require(), 'user_id' => $userId, 'entity' => 'transfer', 'entity_id' => $id, 'after' => ['qty' => $qty]]);
        return ['id' => $id, 'code' => $code];
    }

    /** Accusé de réception par la pharmacie destinataire (connectée), avec le code reçu. @return array<string, mixed> */
    public function receive(string $code, string $userId): array
    {
        $tid = $this->ctx->require();
        $t = $this->db->one('SELECT * FROM stock_transfers WHERE code = ?', [strtoupper(trim($code))]);
        if ($t === null || $t['status'] !== 'in_transit' || $t['tenant_id'] === $tid) {
            throw new ApiException('transfer_unknown', 404);
        }
        $product = $this->tdb->select('products', ['name' => $t['product_name']], null, 1)[0] ?? null;
        $productId = $product['id'] ?? null;
        if ($productId === null) {
            // Produit absent chez le destinataire : créé avec les données de l'expéditeur, à compléter ensuite.
            $source = $this->db->one('SELECT * FROM products WHERE id = ?', [$t['product_id']]) ?? [];
            $productId = $this->catalog->create([
                'name' => $t['product_name'], 'dci' => $t['product_dci'], 'form' => $source['form'] ?? null, 'strength' => $source['strength'] ?? null,
                'regulatory_status' => $source['regulatory_status'] ?? 'free', 'vat_bp' => (int) ($source['vat_bp'] ?? 0),
                'purchase_price' => (int) $t['unit_cost'], 'sale_price' => (int) ($source['sale_price'] ?? 0), 'min_stock' => 0,
            ], $userId);
        }
        $now = $this->clock->stamp();
        $this->db->transaction(function () use ($t, $productId, $userId, $tid, $now): void {
            $won = $this->db->execute("UPDATE stock_transfers SET status = 'received', receiver_tenant_id = ?, received_by = ?, received_at = ? WHERE id = ? AND status = 'in_transit'", [$tid, $userId, $now, $t['id']]);
            if ($won !== 1) {
                throw new ApiException('conflict', 409);
            }
            $this->stock->receive(['product_id' => $productId, 'lot_number' => $t['lot_number'], 'expiry' => $t['expiry'], 'quantity' => (int) $t['qty'], 'unit_cost' => (int) $t['unit_cost'], 'reason' => 'Transfert reçu ' . $t['code']], $userId);
        });
        $this->audit->record('transfer.receive', ['tenant_id' => $tid, 'user_id' => $userId, 'entity' => 'transfer', 'entity_id' => (string) $t['id']]);
        return ['code' => $t['code'], 'product' => $t['product_name'], 'lot' => $t['lot_number'], 'qty' => (int) $t['qty'], 'product_id' => $productId];
    }

    /** L'expéditeur annule un transfert encore en transit : le stock revient sur le même lot. */
    public function cancel(string $id, string $userId): void
    {
        $t = $this->tdb->select('stock_transfers', ['id' => $id], null, 1)[0] ?? throw new ApiException('not_found', 404);
        $this->db->transaction(function () use ($t, $userId): void {
            if ($this->tdb->update('stock_transfers', ['status' => 'cancelled'], ['id' => $t['id'], 'status' => 'in_transit']) !== 1) {
                throw new ApiException('conflict', 409);
            }
            $this->stock->adjust((string) $t['product_id'], (string) $t['lot_id'], (int) $t['qty'], 'Transfert annulé ' . $t['code'], $userId, 'transfer_back');
        });
        $this->audit->record('transfer.cancel', ['tenant_id' => $this->ctx->require(), 'user_id' => $userId, 'entity' => 'transfer', 'entity_id' => $id]);
    }

    /** @return list<array<string, mixed>> transferts envoyés et reçus par la pharmacie */
    public function list(): array
    {
        $tid = $this->ctx->require();
        $rows = $this->db->all(
            'SELECT t.*, s.name AS sender, r.name AS receiver FROM stock_transfers t JOIN tenants s ON s.id = t.tenant_id LEFT JOIN tenants r ON r.id = t.receiver_tenant_id
             WHERE t.tenant_id = ? OR t.receiver_tenant_id = ? ORDER BY t.sent_at DESC LIMIT 200',
            [$tid, $tid],
        );
        return array_map(static fn (array $t) => [
            'id' => $t['id'], 'code' => $t['code'], 'product' => $t['product_name'], 'lot' => $t['lot_number'], 'qty' => (int) $t['qty'], 'status' => $t['status'],
            'direction' => $t['tenant_id'] === $tid ? 'out' : 'in', 'sender' => $t['sender'], 'receiver' => $t['receiver'], 'note' => $t['note'],
            'sent_at' => $t['sent_at'], 'received_at' => $t['received_at'], 'value' => (int) $t['qty'] * (int) $t['unit_cost'],
        ], $rows);
    }
}
