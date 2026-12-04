<?php
declare(strict_types=1);

namespace Sanara\Modules\Notifications\Sms;

use Sanara\Common\Persistence\Db;

/**
 * US33 (T260) : textes des SMS, modifiables par le super admin (table message_templates, codes « sms_… »).
 * Sans accents par défaut : un SMS tient alors en 160 caractères.
 */
final class SmsTemplates
{
    public const DEFAULTS = [
        'sms_code' => [
            'fr' => '{{code}} est votre code Sanara. Valide 15 min. Ne le partagez avec personne.',
            'en' => '{{code}} is your Sanara code. Valid 15 min. Never share it.',
        ],
        'sms_urgent' => [
            'fr' => 'Sanara : demande urgente {{numero}} pour {{pharmacie}}. Ouvrez Sanara pour la prendre en charge.',
            'en' => 'Sanara: urgent request {{numero}} for {{pharmacie}}. Open Sanara to handle it.',
        ],
        'sms_debt' => [
            'fr' => '{{pharmacie}} : votre solde est de {{montant}}. Merci de passer le regler. Repondez STOP pour ne plus etre relance.',
            'en' => '{{pharmacie}}: your balance is {{montant}}. Please come and settle it. Reply STOP to stop reminders.',
        ],
        'sms_pickup_code' => [
            'fr' => 'Sanara : votre code de retrait est {{code}}. A presenter au comptoir, valable {{heures}} h.',
            'en' => 'Sanara: your pickup code is {{code}}. Show it at the counter, valid for {{heures}} h.',
        ],
        'sms_ready' => [
            'fr' => 'Sanara : votre commande est prete. Code de retrait {{code}}.',
            'en' => 'Sanara: your order is ready. Pickup code {{code}}.',
        ],
    ];
    public const MAX = 300;

    public function __construct(private readonly Db $db)
    {
    }

    /** @param array<string, string> $vars */
    public function render(string $code, array $vars, string $locale = 'fr'): string
    {
        $loc = $locale === 'en' ? 'en' : 'fr';
        $row = $this->db->one('SELECT body FROM message_templates WHERE code = ? AND locale = ?', [$code, $loc]);
        $text = (string) ($row['body'] ?? self::DEFAULTS[$code][$loc] ?? '');
        foreach ($vars as $k => $v) {
            $text = str_replace('{{' . $k . '}}', $v, $text);
        }
        return $text;
    }

    /** @return list<string> */
    public static function codes(): array
    {
        return array_keys(self::DEFAULTS);
    }
}
