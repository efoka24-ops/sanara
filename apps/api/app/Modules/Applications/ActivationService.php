<?php
declare(strict_types=1);

namespace Sanara\Modules\Applications;

use Sanara\Common\Audit\AuditLogger;
use Sanara\Common\Auth\PasswordHasher;
use Sanara\Common\Clock;
use Sanara\Common\Errors\ApiException;
use Sanara\Common\Persistence\Db;

/** US3 : activation du compte propriétaire par lien à usage unique et durée limitée. */
final class ActivationService
{
    public function __construct(private readonly Db $db, private readonly Clock $clock, private readonly PasswordHasher $hasher, private readonly ?\Sanara\Modules\Notifications\Sms\LocalOtpProvider $otp = null)
    {
    }

    /** Émet un jeton à usage unique ; seul son hachage est stocké. */
    public function issueToken(string $userId, int $hours): string
    {
        $token = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        $this->db->insert('activation_tokens', [
            'id' => \Sanara\Common\Ulid::generate(), 'user_id' => $userId, 'token_hash' => hash('sha256', $token),
            'expires_at' => $this->clock->stamp($this->clock->now()->modify("+$hours hours")), 'created_at' => $this->clock->stamp(),
        ]);
        return $token;
    }

    public function isUsable(string $token): bool
    {
        return $this->find($token) !== null;
    }

    /**
     * T284, A6 : première étape. Le mot de passe est gardé (haché) et un code à 6 chiffres part par SMS
     * (si un numéro est connu) et par e-mail ; le compte n'est actif qu'après ce code.
     *
     * @return array{code_required: bool, phone?: ?string, email?: string}
     */
    public function start(string $token, string $password): array
    {
        if (!$this->hasher->meetsPolicy($password)) {
            throw new ApiException('validation_failed', 422, ['fields' => ['password' => 'policy']]);
        }
        $t = $this->find($token) ?? throw new ApiException('invalid_token', 401);
        if ($this->otp === null) {
            $this->activate($token, $password);
            return ['code_required' => false];
        }
        [$challenge, $user] = $this->sendCode($t);
        $this->db->execute('UPDATE activation_tokens SET pending_hash = ?, otp_id = ? WHERE id = ?', [$this->hasher->hash($password), $challenge, $t['id']]);
        $digits = (string) preg_replace('/\D/', '', (string) ($user['phone'] ?? ''));
        return [
            'code_required' => true,
            'phone' => $digits === '' ? null : "+237\u{a0}••\u{a0}••\u{a0}••\u{a0}" . substr($digits, -2),
            'email' => self::maskEmail((string) $user['email']),
        ];
    }

    /** Nouveau code pour la même activation (le précédent ne vaut plus). */
    public function resend(string $token): void
    {
        $t = $this->find($token) ?? throw new ApiException('invalid_token', 401);
        if ($t['pending_hash'] === null || $this->otp === null) {
            throw new ApiException('conflict', 409);
        }
        $this->db->execute('UPDATE activation_tokens SET otp_id = ? WHERE id = ?', [$this->sendCode($t)[0], $t['id']]);
    }

    /**
     * @param array<string, mixed> $t
     * @return array{0: string, 1: array<string, mixed>}
     */
    private function sendCode(array $t): array
    {
        $user = $this->db->one('SELECT email, phone, locale FROM users WHERE id = ?', [$t['user_id']]) ?? throw new ApiException('invalid_token', 401);
        try {
            $challenge = $this->otp->send($user['phone'] ?? null, (string) $user['email'], (string) ($user['locale'] ?? 'fr'), 'activation');
        } catch (\Sanara\Modules\Notifications\Sms\SmsException $e) {
            throw $e->errorCode === 'TOO_MANY_REQUESTS' || $e->errorCode === 'QUOTA_EXCEEDED'
                ? new ApiException('too_many_requests', 429, ['retryAfter' => $e->retryAfter])
                : new ApiException('sms_unavailable', 503);
        }
        return [$challenge, $user];
    }

    private static function maskEmail(string $email): string
    {
        [$name, $domain] = array_pad(explode('@', $email, 2), 2, '');
        return mb_substr($name, 0, 1) . '•••@' . $domain;
    }

    /** Seconde étape : le code reçu par SMS ou par e-mail active le compte avec le mot de passe choisi. */
    public function confirm(string $token, string $code): void
    {
        $t = $this->find($token) ?? throw new ApiException('invalid_token', 401);
        if ($t['pending_hash'] === null || $t['otp_id'] === null || $this->otp === null) {
            throw new ApiException('conflict', 409);
        }
        if (!$this->otp->check((string) $t['otp_id'], trim($code))) {
            throw new ApiException('invalid_code', 422);
        }
        $this->finish($t, (string) $t['pending_hash']);
    }

    public function activate(string $token, string $password): void
    {
        if (!$this->hasher->meetsPolicy($password)) {
            throw new ApiException('validation_failed', 422, ['fields' => ['password' => 'policy']]);
        }
        $t = $this->find($token) ?? throw new ApiException('invalid_token', 401);
        $this->finish($t, $this->hasher->hash($password));
    }

    /** @param array<string, mixed> $t */
    private function finish(array $t, string $hash): void
    {
        $now = $this->clock->stamp();
        $this->db->transaction(function () use ($t, $hash, $now): void {
            $won = $this->db->execute('UPDATE activation_tokens SET used_at = ? WHERE id = ? AND used_at IS NULL', [$now, $t['id']]);
            if ($won !== 1) {
                throw new ApiException('invalid_token', 401);
            }
            $this->db->execute(
                "UPDATE users SET password_hash = ?, status = 'active', failed_attempts = 0, updated_at = ? WHERE id = ? AND status = 'pending_activation'",
                [$hash, $now, $t['user_id']],
            );
            $u = $this->db->one('SELECT tenant_id FROM users WHERE id = ?', [$t['user_id']]);
            (new AuditLogger($this->db, $this->clock))->record('user.activate', ['user_id' => (string) $t['user_id'], 'tenant_id' => $u['tenant_id'] ?? null, 'entity' => 'user', 'entity_id' => (string) $t['user_id']]);
        });
    }

    /** @return array<string, mixed>|null */
    private function find(string $token): ?array
    {
        return $this->db->one(
            'SELECT * FROM activation_tokens WHERE token_hash = ? AND used_at IS NULL AND expires_at > ?',
            [hash('sha256', $token), $this->clock->stamp()],
        );
    }
}
