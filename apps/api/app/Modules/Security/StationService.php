<?php
declare(strict_types=1);

namespace Sanara\Modules\Security;

use Sanara\Common\Audit\AuditLogger;
use Sanara\Common\Auth\AuthException;
use Sanara\Common\Auth\AuthService;
use Sanara\Common\Clock;
use Sanara\Common\Errors\ApiException;
use Sanara\Common\Persistence\Db;
use Sanara\Common\Ulid;

/**
 * T285, maquette A7 : postes reconnus d'une pharmacie (« Se souvenir de ce poste »).
 * Sur un tel poste, un membre de l'équipe choisit son nom et saisit son PIN de caisse au lieu de son mot de passe.
 * Les comptes protégés par la double vérification restent en connexion par e-mail.
 */
final class StationService
{
    public function __construct(
        private readonly Db $db,
        private readonly Clock $clock,
        private readonly PinService $pin,
        private readonly AuthService $auth,
    ) {
    }

    /** Reconnaît le poste de l'utilisateur connecté ; seul le hachage du jeton est conservé. */
    public function remember(string $tenantId, string $userId, string $label): string
    {
        $label = mb_substr(trim($label), 0, 60);
        $token = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        $id = Ulid::generate();
        $this->db->insert('login_stations', [
            'id' => $id, 'tenant_id' => $tenantId, 'token_hash' => hash('sha256', $token), 'label' => $label !== '' ? $label : 'Poste',
            'created_by' => $userId, 'created_at' => $this->clock->stamp(),
        ]);
        (new AuditLogger($this->db, $this->clock))->record('station.remember', ['tenant_id' => $tenantId, 'user_id' => $userId, 'entity' => 'login_station', 'entity_id' => $id]);
        return $token;
    }

    /** @return array{pharmacy: string, staff: list<array{id: string, name: string, role: string}>} */
    public function staff(string $token): array
    {
        $station = $this->station($token);
        $rows = $this->db->all(
            "SELECT id, email, display_name, role_code FROM users WHERE tenant_id = ? AND status = 'active' AND deleted_at IS NULL AND pin_hash IS NOT NULL AND totp_enabled = 0",
            [$station['tenant_id']],
        );
        $staff = array_map(static fn (array $u): array => [
            'id' => (string) $u['id'],
            'name' => trim((string) ($u['display_name'] ?? '')) !== '' ? (string) $u['display_name'] : strstr((string) $u['email'], '@', true),
            'role' => (string) $u['role_code'],
        ], $rows);
        usort($staff, static fn (array $a, array $b): int => strcasecmp($a['name'], $b['name']));
        $t = $this->db->one('SELECT name FROM tenants WHERE id = ?', [$station['tenant_id']]);
        return ['pharmacy' => (string) ($t['name'] ?? ''), 'staff' => $staff];
    }

    /** @return array{access: string, refresh: string, user: array<string, mixed>} */
    public function login(string $token, string $userId, string $pin): array
    {
        $station = $this->station($token);
        $user = $this->db->one('SELECT * FROM users WHERE id = ? AND tenant_id = ? AND deleted_at IS NULL', [$userId, $station['tenant_id']]);
        if ($user === null || $user['status'] !== 'active' || $user['pin_hash'] === null || (int) ($user['totp_enabled'] ?? 0) === 1) {
            throw new AuthException('invalid_credentials');
        }
        if ($user['locked_until'] !== null && $user['locked_until'] > $this->clock->stamp()) {
            throw new AuthException('account_locked', 423);
        }
        if (!$this->pin->verify($userId, $pin)) {
            throw new AuthException('invalid_credentials');
        }
        $this->db->execute('UPDATE login_stations SET last_used_at = ? WHERE id = ?', [$this->clock->stamp(), $station['id']]);
        (new AuditLogger($this->db, $this->clock))->record('auth.pin_login', ['tenant_id' => (string) $station['tenant_id'], 'user_id' => $userId, 'entity' => 'login_station', 'entity_id' => (string) $station['id']]);
        return $this->auth->sessionFor($user, (string) $station['label']);
    }

    /** @return list<array<string, mixed>> */
    public function list(string $tenantId): array
    {
        return $this->db->all('SELECT id, label, created_at, last_used_at FROM login_stations WHERE tenant_id = ? AND revoked_at IS NULL ORDER BY created_at', [$tenantId]);
    }

    public function revoke(string $tenantId, string $actorId, string $id): void
    {
        if ($this->db->execute('UPDATE login_stations SET revoked_at = ? WHERE id = ? AND tenant_id = ? AND revoked_at IS NULL', [$this->clock->stamp(), $id, $tenantId]) !== 1) {
            throw new ApiException('not_found', 404);
        }
        (new AuditLogger($this->db, $this->clock))->record('station.revoke', ['tenant_id' => $tenantId, 'user_id' => $actorId, 'entity' => 'login_station', 'entity_id' => $id]);
    }

    /** @return array<string, mixed> */
    private function station(string $token): array
    {
        return $this->db->one('SELECT * FROM login_stations WHERE token_hash = ? AND revoked_at IS NULL', [hash('sha256', $token)])
            ?? throw new AuthException('invalid_station');
    }
}
