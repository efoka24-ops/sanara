<?php
declare(strict_types=1);

namespace Sanara\Modules\Security;

use Sanara\Common\Clock;
use Sanara\Common\Errors\ApiException;
use Sanara\Common\Persistence\Db;
use Sanara\Common\Ulid;

/** T284 : appareils de confiance d'un utilisateur (90 jours), sur lesquels le code d'un nouvel appareil n'est plus demandé. */
final class DeviceTrustService
{
    private const DAYS = 90;

    public function __construct(private readonly Db $db, private readonly Clock $clock)
    {
    }

    public function issue(string $userId, string $label): string
    {
        $token = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        $label = mb_substr(trim($label), 0, 60);
        $this->db->insert('trusted_devices', [
            'id' => Ulid::generate(), 'user_id' => $userId, 'token_hash' => hash('sha256', $token), 'label' => $label !== '' ? $label : 'Appareil',
            'created_at' => $this->clock->stamp(), 'expires_at' => $this->clock->stamp($this->clock->now()->modify('+' . self::DAYS . ' days')),
        ]);
        return $token;
    }

    public function isTrusted(string $userId, ?string $token): bool
    {
        if ($token === null || $token === '') {
            return false;
        }
        $now = $this->clock->stamp();
        return $this->db->execute(
            'UPDATE trusted_devices SET last_used_at = ? WHERE token_hash = ? AND user_id = ? AND revoked_at IS NULL AND expires_at > ?',
            [$now, hash('sha256', $token), $userId, $now],
        ) === 1;
    }

    /** @return list<array<string, mixed>> */
    public function list(string $userId): array
    {
        return $this->db->all('SELECT id, label, created_at, last_used_at, expires_at FROM trusted_devices WHERE user_id = ? AND revoked_at IS NULL AND expires_at > ? ORDER BY created_at', [$userId, $this->clock->stamp()]);
    }

    public function revoke(string $userId, string $id): void
    {
        if ($this->db->execute('UPDATE trusted_devices SET revoked_at = ? WHERE id = ? AND user_id = ? AND revoked_at IS NULL', [$this->clock->stamp(), $id, $userId]) !== 1) {
            throw new ApiException('not_found', 404);
        }
    }

    /** Un changement de mot de passe ou « déconnecter partout » retire aussi la confiance. */
    public function revokeAll(string $userId): void
    {
        $this->db->execute('UPDATE trusted_devices SET revoked_at = ? WHERE user_id = ? AND revoked_at IS NULL', [$this->clock->stamp(), $userId]);
    }
}
