<?php
declare(strict_types=1);

namespace Sanara\Common;

/** Coordonnées masquées affichées quand un code vient d'être envoyé (« +237 •• •• •• 07 », « o•••@t1.cm »). */
final class Mask
{
    public static function phone(?string $phone): ?string
    {
        $digits = (string) preg_replace('/\D/', '', (string) $phone);
        return $digits === '' ? null : "+237\u{a0}••\u{a0}••\u{a0}••\u{a0}" . substr($digits, -2);
    }

    public static function email(string $email): string
    {
        [$name, $domain] = array_pad(explode('@', $email, 2), 2, '');
        return mb_substr($name, 0, 1) . '•••@' . $domain;
    }
}
