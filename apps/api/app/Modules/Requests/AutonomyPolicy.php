<?php
declare(strict_types=1);

namespace Sanara\Modules\Requests;

use Sanara\Modules\Catalog\ProductPolicy;

/**
 * US25 (T207) : la même règle que decideAutonomy() du paquet assistant, appliquée par le serveur, qui
 * ne se fie jamais à la décision d'un poste. N1 et N2 : jamais de devis seul. N3 : seulement si chaque
 * ligne est retrouvée, lue avec assez de confiance, disponible et non réglementée.
 */
final class AutonomyPolicy
{
    /**
     * @param list<array{confidence: int, regulatory: ?string, available: bool, family?: ?string}> $lines
     * @param list<string> $anomalies
     * @param ?list<string> $allowedFamilies T306 : familles autorisées au niveau 3. Null = toutes.
     * @return array{mode: string, reason?: string}
     */
    public static function decide(int $level, int $minConfidence, array $lines, array $anomalies = [], ?array $allowedFamilies = null): array
    {
        $human = static fn (string $reason): array => ['mode' => 'human', 'reason' => $reason];
        if ($level < 3) {
            return $human('level');
        }
        if ($lines === []) {
            return $human('empty');
        }
        if ($anomalies !== []) {
            return $human('anomaly');
        }
        foreach ($lines as $l) {
            if ($l['regulatory'] === null) {
                return $human('unmatched');
            }
        }
        foreach ($lines as $l) {
            if (!ProductPolicy::autoQuoteAllowed((string) $l['regulatory'])) {
                return $human('regulated');
            }
        }
        if ($allowedFamilies !== null) {
            foreach ($lines as $l) {
                $family = $l['family'] ?? null;
                if ($family === null || !in_array($family, $allowedFamilies, true)) {
                    return $human('family');
                }
            }
        }
        foreach ($lines as $l) {
            if ($l['confidence'] < $minConfidence) {
                return $human('low_confidence');
            }
        }
        foreach ($lines as $l) {
            if (!$l['available']) {
                return $human('unavailable');
            }
        }
        return ['mode' => 'auto'];
    }

    public static function suggestDowngrade(int $level, int $alertBelow, int $lines, ?float $acceptedRate, int $minLines = 20): bool
    {
        return $level > 1 && $acceptedRate !== null && $lines >= $minLines && $acceptedRate < $alertBelow;
    }
}
