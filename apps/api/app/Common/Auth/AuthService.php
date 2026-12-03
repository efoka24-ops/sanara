<?php
declare(strict_types=1);

namespace Sanara\Common\Auth;

use Sanara\Common\Clock;
use Sanara\Common\Persistence\UserRepository;
use Sanara\Modules\Security\MfaService;

final class AuthService
{
    private const MAX_FAILURES = 5;
    private const LOCK_MINUTES = 15;

    /**
     * @param (callable(array<string, mixed>): void)|null $onLocked appelé quand un compte vient d'être verrouillé
     */
    public function __construct(
        private readonly UserRepository $users,
        private readonly PasswordHasher $hasher,
        private readonly JwtService $jwt,
        private readonly RefreshTokenService $refresh,
        private readonly Clock $clock,
        private readonly ?MfaService $mfa = null,
        /** @var bool|\Closure(): bool */
        private readonly bool|\Closure $enforceAdminMfa = false,
        private $onLocked = null,
        private readonly ?\Sanara\Modules\Security\DeviceTrustService $devices = null,
        private readonly ?\Sanara\Modules\Notifications\Sms\LocalOtpProvider $otp = null,
        /** @var \Closure(): bool|null contrôle des nouveaux appareils (réglage de la plateforme) */
        private readonly ?\Closure $deviceCheck = null,
    ) {
    }

    /**
     * T284, T073 : code à 6 chiffres après le mot de passe, sur un nouvel appareil (si le réglage est actif)
     * ou à chaque connexion pour la double vérification par SMS. Null si aucun code n'est demandé.
     *
     * @param array<string, mixed> $user
     * @return array<string, mixed>|null
     */
    private function codeStep(array $user, ?string $deviceId, ?string $label, ?string $deviceToken): ?array
    {
        if ($this->otp === null) {
            return null;
        }
        $sms = (int) ($user['mfa_sms'] ?? 0) === 1 && trim((string) ($user['phone'] ?? '')) !== '';
        $newDevice = !$sms && $this->deviceCheck !== null && ($this->deviceCheck)() && $user['tenant_id'] !== null
            && ($this->devices === null || !$this->devices->isTrusted((string) $user['id'], $deviceToken));
        if (!$sms && !$newDevice) {
            return null;
        }
        return $this->sendCode($user, $sms ? 'sms_2fa' : 'new_device', $deviceId, $label);
    }

    /** @param array<string, mixed> $user @return array<string, mixed> */
    private function sendCode(array $user, string $reason, ?string $deviceId, ?string $label): array
    {
        $phone = ($user['phone'] ?? null) ?: null;
        // Double vérification : le code va au téléphone seulement ; nouvel appareil : SMS et e-mail.
        $email = $reason === 'sms_2fa' ? null : (string) $user['email'];
        try {
            $challenge = $this->otp->send($phone, $email, (string) ($user['locale'] ?? 'fr'), $reason);
        } catch (\Sanara\Modules\Notifications\Sms\SmsException $e) {
            throw new AuthException($e->errorCode === 'TOO_MANY_REQUESTS' || $e->errorCode === 'QUOTA_EXCEEDED' ? 'too_many_requests' : 'sms_unavailable', $e->errorCode === 'TOO_MANY_REQUESTS' || $e->errorCode === 'QUOTA_EXCEEDED' ? 429 : 503);
        }
        return [
            'code_required' => true, 'reason' => $reason,
            'code_token' => $this->jwt->issueCode((string) $user['id'], $challenge, $reason, $deviceId, $label),
            'phone' => \Sanara\Common\Mask::phone($phone), 'email' => $email === null ? null : \Sanara\Common\Mask::email($email),
        ];
    }

    /** @return array<string, mixed> claims du jeton de code, utilisateur */
    private function codeClaims(string $token): array
    {
        $claims = $this->jwt->verify($token);
        if (($claims['pur'] ?? '') !== 'code') {
            throw new AuthException('invalid_token');
        }
        $user = $this->users->findById((string) $claims['sub']) ?? throw new AuthException('invalid_token');
        return [$claims, $user];
    }

    /** Seconde étape : le code reçu ; « faire confiance » rend un jeton d'appareil (sauf double vérification). */
    public function completeCode(string $token, string $code, bool $trust): array
    {
        [$claims, $user] = $this->codeClaims($token);
        $this->assertNotLocked($user);
        if ($this->otp === null || $user['status'] !== 'active' || !$this->otp->check((string) $claims['chl'], $code)) {
            $this->fail($user);
            throw new AuthException('invalid_credentials');
        }
        $this->users->resetFailures((string) $user['id']);
        $out = $this->tokens($user, $claims['dev'] ?? null, $claims['lbl'] ?? null, false);
        if ($trust && $this->devices !== null) {
            $out['device_token'] = $this->devices->issue((string) $user['id'], (string) ($claims['lbl'] ?? 'Appareil'));
        }
        return $out;
    }

    /** Nouveau code pour la même connexion ; l'ancien jeton reste valable mais son code est remplacé. */
    public function resendCode(string $token): array
    {
        [$claims, $user] = $this->codeClaims($token);
        $this->assertNotLocked($user);
        return $this->sendCode($user, (string) $claims['why'], $claims['dev'] ?? null, $claims['lbl'] ?? null);
    }

    /**
     * @return array{access?: string, refresh?: string, user?: array<string, mixed>, mfa_required?: bool, mfa_token?: string}
     */
    public function login(string $email, string $password, ?string $deviceId = null, ?string $label = null, ?string $deviceToken = null): array
    {
        $user = $this->users->findByEmail($email);
        if ($user === null) {
            $this->hasher->verify($password, '$argon2id$v=19$m=65536,t=4,p=1$ZHVtbXlzYWx0ZHVtbXk$0000000000000000000000000000000000000000000'); // lisse le temps de réponse
            throw new AuthException('invalid_credentials');
        }
        $this->assertNotLocked($user);
        if ($user['status'] !== 'active' || !$this->hasher->verify($password, (string) $user['password_hash'])) {
            $this->fail($user);
            throw new AuthException('invalid_credentials');
        }
        if ($this->users->tenantSuspended($user['tenant_id'] ?? null)) {
            throw new AuthException('tenant_suspended', 403);
        }
        if ($this->mfa !== null && (int) ($user['totp_enabled'] ?? 0) === 1) {
            return ['mfa_required' => true, 'mfa_token' => $this->jwt->issueMfa((string) $user['id'], $deviceId, $label)];
        }
        $step = $this->codeStep($user, $deviceId, $label, $deviceToken);
        if ($step !== null) {
            return $step;
        }
        $this->users->resetFailures((string) $user['id']);
        $setupOnly = $this->adminMfa() && $user['role_code'] === 'super_admin';
        return $this->tokens($user, $deviceId, $label, $setupOnly);
    }

    /** Seconde étape : code TOTP ou code de secours. Les échecs comptent pour le verrouillage. */
    public function completeMfa(string $mfaToken, string $code): array
    {
        $claims = $this->jwt->verify($mfaToken);
        if (($claims['pur'] ?? '') !== 'mfa') {
            throw new AuthException('invalid_token');
        }
        $user = $this->users->findById((string) $claims['sub']) ?? throw new AuthException('invalid_token');
        $this->assertNotLocked($user);
        if ($this->mfa === null || $user['status'] !== 'active' || !$this->mfa->verifyCode((string) $user['id'], $code)) {
            $this->fail($user);
            throw new AuthException('invalid_credentials');
        }
        $this->users->resetFailures((string) $user['id']);
        return $this->tokens($user, $claims['dev'] ?? null, $claims['lbl'] ?? null, false);
    }

    /**
     * Session ouverte par un autre moyen déjà vérifié (PIN sur un poste reconnu, T285).
     *
     * @param array<string, mixed> $user
     * @return array{access: string, refresh: string, user: array<string, mixed>}
     */
    public function sessionFor(array $user, ?string $label): array
    {
        if ($this->users->tenantSuspended($user['tenant_id'] ?? null)) {
            throw new AuthException('tenant_suspended', 403);
        }
        $this->users->resetFailures((string) $user['id']);
        return $this->tokens($user, null, $label, false);
    }

    /** @return array{access: string, refresh: string} */
    public function refresh(string $token): array
    {
        $new = $this->refresh->rotate($token);
        $user = $this->users->findById($new['user_id']);
        if ($user === null || $user['status'] !== 'active' || $this->users->tenantSuspended($user['tenant_id'] ?? null)) {
            $this->refresh->revokeToken($new['token']);
            throw new AuthException('invalid_refresh_token');
        }
        $setupOnly = $this->adminMfa() && $user['role_code'] === 'super_admin' && (int) ($user['totp_enabled'] ?? 0) !== 1;
        return ['access' => $this->jwt->issue($user, $setupOnly ? ['scope' => 'setup'] : []), 'refresh' => $new['token']];
    }

    public function logout(string $refreshToken): void
    {
        $this->refresh->revokeToken($refreshToken);
    }

    /** @param array<string, mixed> $user */
    private function assertNotLocked(array $user): void
    {
        if ($user['locked_until'] !== null && $user['locked_until'] > $this->clock->stamp()) {
            throw new AuthException('account_locked', 423);
        }
    }

    /** @param array<string, mixed> $user */
    private function fail(array $user): void
    {
        if ($this->users->recordFailure((string) $user['id'], self::MAX_FAILURES, self::LOCK_MINUTES) && $this->onLocked !== null) {
            ($this->onLocked)($user);
        }
    }

    /** @param array<string, mixed> $user @return array{access: string, refresh: string, user: array<string, mixed>} */
    private function tokens(array $user, ?string $deviceId, ?string $label, bool $setupOnly): array
    {
        $mfaOn = (int) ($user['totp_enabled'] ?? 0) === 1;
        return [
            'access' => $this->jwt->issue($user, $setupOnly && !$mfaOn ? ['scope' => 'setup'] : []),
            'refresh' => $this->refresh->issue((string) $user['id'], $deviceId, null, $label)['token'],
            'user' => ['id' => $user['id'], 'tenant_id' => $user['tenant_id'], 'role' => $user['role_code'], 'email' => $user['email'], 'mfa_setup_required' => $setupOnly && !$mfaOn],
        ];
    }

    private function adminMfa(): bool
    {
        return $this->enforceAdminMfa instanceof \Closure ? ($this->enforceAdminMfa)() : $this->enforceAdminMfa;
    }
}
