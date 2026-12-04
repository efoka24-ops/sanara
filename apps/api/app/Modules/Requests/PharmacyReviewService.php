<?php
declare(strict_types=1);

namespace Sanara\Modules\Requests;

use Sanara\Common\Audit\AuditLogger;
use Sanara\Common\Clock;
use Sanara\Common\Errors\ApiException;
use Sanara\Common\Persistence\Db;
use Sanara\Common\Ulid;

/**
 * US33 (T256, T259) : avis des patients sur une pharmacie, déposés depuis le suivi d'une commande retirée,
 * modérés par le super admin avant publication sur la fiche publique.
 */
final class PharmacyReviewService
{
    public function __construct(private readonly Db $db, private readonly Clock $clock)
    {
    }

    /** Un seul avis par commande retirée, avec le lien de suivi (le code est la preuve). */
    public function submit(string $code, int $rating, ?string $comment): void
    {
        $r = preg_match('/^[0-9A-F]{40}$/i', $code) === 1 ? $this->db->one('SELECT id, tenant_id, first_name, status FROM patient_requests WHERE code = ?', [strtoupper($code)]) : null;
        if ($r === null) {
            throw new ApiException('not_found', 404);
        }
        if ($r['status'] !== 'picked_up') {
            throw new ApiException('conflict', 409);
        }
        if ($rating < 1 || $rating > 5) {
            throw new ApiException('validation_failed', 422, ['fields' => ['rating' => 'range']]);
        }
        if ($this->db->one('SELECT id FROM pharmacy_reviews WHERE request_id = ?', [$r['id']]) !== null) {
            throw new ApiException('conflict', 409);
        }
        $text = $comment !== null ? trim(strip_tags($comment)) : '';
        $this->db->insert('pharmacy_reviews', [
            'id' => Ulid::generate(), 'tenant_id' => $r['tenant_id'], 'request_id' => $r['id'], 'first_name' => $r['first_name'], 'rating' => $rating,
            'comment' => $text !== '' ? mb_substr($text, 0, 500) : null, 'status' => 'pending', 'moderated_by' => null, 'moderated_at' => null, 'created_at' => $this->clock->stamp(),
        ]);
    }

    /** @return list<array<string, mixed>> file de modération (super admin) */
    public function queue(?string $status): array
    {
        $sql = 'SELECT v.id, v.rating, v.comment, v.first_name, v.status, v.created_at, t.name AS pharmacy FROM pharmacy_reviews v JOIN tenants t ON t.id = v.tenant_id';
        $rows = $status !== null && $status !== ''
            ? $this->db->all("$sql WHERE v.status = ? ORDER BY v.created_at DESC LIMIT 200", [$status])
            : $this->db->all("$sql ORDER BY v.created_at DESC LIMIT 200");
        return array_map(static fn (array $r) => ['rating' => (int) $r['rating']] + $r, $rows);
    }

    public function moderate(string $id, string $decision, string $adminId): void
    {
        if (!in_array($decision, ['approved', 'rejected'], true)) {
            throw new ApiException('validation_failed', 422, ['fields' => ['decision' => 'invalid']]);
        }
        if ($this->db->execute("UPDATE pharmacy_reviews SET status = ?, moderated_by = ?, moderated_at = ? WHERE id = ? AND status = 'pending'", [$decision, $adminId, $this->clock->stamp(), $id]) !== 1) {
            throw new ApiException('conflict', 409);
        }
        (new AuditLogger($this->db, $this->clock))->record('review.' . $decision, ['user_id' => $adminId, 'entity' => 'review', 'entity_id' => $id]);
    }

    /**
     * Avis publiés d'une pharmacie : note moyenne (sur 10, pour éviter les décimales), nombre et derniers commentaires.
     *
     * @return array{average: ?float, count: int, latest: list<array{first_name: string, rating: int, comment: string, created_at: string}>}
     */
    public function published(string $tenantId): array
    {
        $agg = $this->db->one("SELECT COUNT(*) AS n, AVG(rating) AS a FROM pharmacy_reviews WHERE tenant_id = ? AND status = 'approved'", [$tenantId]);
        $latest = $this->db->all(
            "SELECT first_name, rating, comment, created_at FROM pharmacy_reviews WHERE tenant_id = ? AND status = 'approved' AND comment IS NOT NULL ORDER BY created_at DESC LIMIT 3",
            [$tenantId],
        );
        $n = (int) ($agg['n'] ?? 0);
        return [
            'average' => $n > 0 ? round((float) $agg['a'], 1) : null, 'count' => $n,
            'latest' => array_map(static fn (array $r) => ['first_name' => (string) $r['first_name'], 'rating' => (int) $r['rating'], 'comment' => (string) $r['comment'], 'created_at' => substr((string) $r['created_at'], 0, 10)], $latest),
        ];
    }
}
