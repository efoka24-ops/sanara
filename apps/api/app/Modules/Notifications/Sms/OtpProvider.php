<?php
declare(strict_types=1);

namespace Sanara\Modules\Notifications\Sms;

/**
 * Code de vérification envoyé par SMS (constitution VIII : fournisseur remplaçable). Le code n'est jamais
 * manipulé par l'application quand le fournisseur sait le générer et le vérifier lui-même.
 */
interface OtpProvider
{
    /** Envoie un code au numéro ; rend l'identifiant de la vérification. */
    public function start(string $phone, string $purpose): string;

    /** Le code saisi est-il le bon ? (un code ne sert qu'une fois) */
    public function check(string $challengeId, string $code): bool;
}
