<?php
declare(strict_types=1);

namespace Sanara\Modules\Applications;

use Sanara\Common\Persistence\Db;

/**
 * T155, T156 : jours fériés fixes du pays (date fixe, jour/mois), utilisés par `OpeningStatus` pour
 * fermer la pharmacie ces jours-là même pendant ses horaires habituels. Les fêtes mobiles (religieuses)
 * ne sont pas calculées ici : à ajouter manuellement par le super admin le moment venu.
 */
final class HolidayCalendar
{
    /** @return list<array{month: int, day: int, name?: string}> */
    public static function forCountry(Db $db, string $countryCode): array
    {
        $row = $db->one('SELECT config_value FROM country_configs WHERE country_code = ? AND config_key = ?', [$countryCode, 'public_holidays']);
        $list = $row === null ? [] : json_decode((string) $row['config_value'], true);
        return is_array($list) ? $list : [];
    }
}
