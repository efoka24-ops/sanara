<?php
declare(strict_types=1);

namespace Sanara\Modules\Notifications\Sms;

use Sanara\Common\Clock;
use Sanara\Common\Persistence\Db;
use Sanara\Common\Ulid;

/**
 * Sans service de SMS configuré (développement, tests) : le code est envoyé par le fournisseur SMS
 * courant (journal en développement) ; seul son hachage est gardé. En tests, le code est toujours
 * 000000 pour que les scénarios puissent le saisir.
 */
final class LocalOtpProvider implements OtpProvider
{
    private const MINUTES = 5;
    private const ATTEMPTS = 5;

    public function __construct(private readonly Db $db, private readonly Clock $clock, private readonly SmsProvider $sms, private readonly bool $testing)
    {
    }

    public function start(string $phone, string $purpose): string
    {
        $code = $this->testing ? '000000' : sprintf('%06d', random_int(0, 999999));
        $id = Ulid::generate();
        $this->db->insert('otp_challenges', [
            'id' => $id, 'code_hash' => hash('sha256', $id . $code), 'attempts' => 0,
            'expires_at' => $this->clock->stamp($this->clock->now()->modify('+' . self::MINUTES . ' minutes')), 'created_at' => $this->clock->stamp(),
        ]);
        $this->sms->send($phone, "$code est votre code Sanara. Valide 5 min. Ne le partagez avec personne.");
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
