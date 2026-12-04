<?php
declare(strict_types=1);

namespace Sanara\Modules\Notifications\Sms;

use Sanara\Common\Clock;
use Sanara\Common\Jobs\JobQueue;
use Sanara\Common\Persistence\Db;
use Sanara\Common\Ulid;

/**
 * Codes de vérification générés par Sanara : seul leur hachage est gardé. Le même code part par SMS
 * (service configuré, ou journal en développement) et par e-mail. En tests, le code est toujours 000000
 * pour que les scénarios puissent le saisir.
 */
final class LocalOtpProvider implements OtpProvider
{
    private const MINUTES = 15;
    private const ATTEMPTS = 5;

    public function __construct(
        private readonly Db $db,
        private readonly Clock $clock,
        private readonly SmsProvider $sms,
        private readonly bool $testing,
        private readonly ?JobQueue $jobs = null,
        private readonly ?SmsTemplates $texts = null,
    ) {
    }

    public function start(string $phone, string $purpose): string
    {
        return $this->send($phone, null, 'fr', $purpose);
    }

    /**
     * Envoie le même code par SMS (si un numéro est connu) et par e-mail (si une adresse est connue).
     * L'échec du SMS n'empêche pas l'e-mail : la personne garde un moyen de s'activer.
     */
    public function send(?string $phone, ?string $email, string $locale, string $purpose): string
    {
        $code = $this->testing ? '000000' : sprintf('%06d', random_int(0, 999999));
        $id = Ulid::generate();
        $this->db->insert('otp_challenges', [
            'id' => $id, 'code_hash' => hash('sha256', $id . $code), 'attempts' => 0,
            'expires_at' => $this->clock->stamp($this->clock->now()->modify('+' . self::MINUTES . ' minutes')), 'created_at' => $this->clock->stamp(),
        ]);
        $smsError = null;
        if ($phone !== null && trim($phone) !== '') {
            try {
                // Sans accents : un SMS tient en 160 caractères.
                $this->sms->send($phone, $this->texts?->render('sms_code', ['code' => $code], $locale) ?? "$code est votre code Sanara. Valide 15 min. Ne le partagez avec personne.");
            } catch (SmsException $e) {
                $smsError = $e;
            }
        }
        if ($email !== null && $email !== '' && $this->jobs !== null) {
            $this->jobs->push('mail', ['template' => 'verification_code', 'to' => $email, 'locale' => $locale, 'vars' => ['code' => $code, 'duree' => self::MINUTES . ' minutes']]);
        } elseif ($smsError !== null) {
            throw $smsError;
        }
        return $id;
    }

    public function check(string $challengeId, string $code): bool
    {
        $c = $this->db->one('SELECT * FROM otp_challenges WHERE id = ?', [$challengeId]);
        if ($c === null || $c['used_at'] !== null || $c['expires_at'] <= $this->clock->stamp() || (int) $c['attempts'] >= self::ATTEMPTS) {
            return false;
        }
        if (!hash_equals((string) $c['code_hash'], hash('sha256', $challengeId . trim($code)))) {
            $this->db->execute('UPDATE otp_challenges SET attempts = attempts + 1 WHERE id = ?', [$challengeId]);
            return false;
        }
        return $this->db->execute('UPDATE otp_challenges SET used_at = ? WHERE id = ? AND used_at IS NULL', [$this->clock->stamp(), $challengeId]) === 1;
    }
}
