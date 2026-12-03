<?php
declare(strict_types=1);

namespace Sanara\Modules\Security;

use Sanara\Common\Audit\AuditLogger;
use Sanara\Common\Auth\PasswordHasher;
use Sanara\Common\Clock;
use Sanara\Common\Errors\ApiException;
use Sanara\Common\Mask;
use Sanara\Common\Persistence\Db;
use Sanara\Modules\Notifications\Sms\LocalOtpProvider;
use Sanara\Modules\Notifications\Sms\SmsException;

/** T073 : double vérification par SMS, pour qui n'utilise pas d'application d'authentification. */
final class SmsMfaService
{
    public function __construct(
        private readonly Db $db,
        private readonly Clock $clock,
        private readonly LocalOtpProvider $otp,
        private readonly PasswordHasher $hasher,
    ) {
    }

    /** @return array{challenge: string, phone: ?string} */
    public function begin(string $userId): array
    {
        $u = $this->user($userId);
        if (trim((string) ($u['phone'] ?? '')) === '') {
            throw new ApiException('phone_required', 422);
        }
        try {
            $challenge = $this->otp->send((string) $u['phone'], null, (string) ($u['locale'] ?? 'fr'), 'mfa_sms');
        } catch (SmsException) {
            throw new ApiException('sms_unavailable', 503);
        }
        return ['challenge' => $challenge, 'phone' => Mask::phone((string) $u['phone'])];
    }

    public function confirm(string $userId, string $challenge, string $code): void
    {
        // Le défi doit être récent et non utilisé ; son code prouve que le numéro est bien le sien.
        if (!$this->otp->check($challenge, $code)) {
            throw new ApiException('invalid_code', 422);
        }
        $this->db->execute('UPDATE users SET mfa_sms = 1, updated_at = ? WHERE id = ?', [$this->clock->stamp(), $userId]);
        $this->audit('mfa_sms.enable', $userId);
    }

    public function disable(string $userId, string $password): void
    {
        $u = $this->user($userId);
        if (!$this->hasher->verify($password, (string) $u['password_hash'])) {
            throw new ApiException('validation_failed', 422, ['fields' => ['password' => 'invalid']]);
        }
        $this->db->execute('UPDATE users SET mfa_sms = 0, updated_at = ? WHERE id = ?', [$this->clock->stamp(), $userId]);
        $this->audit('mfa_sms.disable', $userId);
    }

    public function isEnabled(string $userId): bool
    {
        return (int) ($this->user($userId)['mfa_sms'] ?? 0) === 1;
    }

    /** @return array<string, mixed> */
    private function user(string $userId): array
    {
        return $this->db->one('SELECT * FROM users WHERE id = ?', [$userId]) ?? throw new ApiException('not_found', 404);
    }

    private function audit(string $action, string $userId): void
    {
        $t = $this->db->one('SELECT tenant_id FROM users WHERE id = ?', [$userId]);
        (new AuditLogger($this->db, $this->clock))->record($action, ['user_id' => $userId, 'tenant_id' => $t['tenant_id'] ?? null, 'entity' => 'user', 'entity_id' => $userId]);
    }
}
