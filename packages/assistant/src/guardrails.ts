import type { Match } from './matching';

/**
 * T165 : garde-fous déterministes avant/après le modèle, propres aux produits réglementés. Les signes
 * graves et l'interdiction de conseil médical sont déjà traités côté API (`Modules/Requests/Guardrails.php`).
 * Ce module porte la même règle que `Sanara\Modules\Catalog\ProductPolicy::autoQuoteAllowed` (PHP) pour
 * qu'elle soit appliquée aussi dans le moteur de lecture, avant même que le pharmacien compose le devis.
 *
 * Règle (constitution I, non négociable) : un produit réglementé lu sur une ordonnance ne doit jamais
 * pouvoir entrer dans un devis sans un geste explicite du pharmacien, à aucun niveau d'autonomie. On
 * utilise une liste BLANCHE (et non une liste noire) pour qu'un statut encore inconnu reste bloqué par
 * prudence plutôt que d'être autorisé par erreur.
 */
export const AUTO_QUOTABLE_STATUSES = ['free', 'prescription_only'] as const;

/** Vrai seulement pour les statuts qui peuvent entrer dans un devis sans validation pharmacien explicite. */
export function canAutoQuote(regulatoryStatus: string): boolean {
  return (AUTO_QUOTABLE_STATUSES as readonly string[]).includes(regulatoryStatus);
}

export interface GuardedMatch extends Match {
  /** Vrai si ce produit ne peut rejoindre le devis qu'après un geste explicite du pharmacien. */
  requiresPharmacistValidation: boolean;
}

/**
 * Annote chaque correspondance proposée par le rapprochement catalogue (T164) sans jamais en retirer :
 * le pharmacien doit toujours voir toutes les propositions et choisir lui-même. C'est à l'écran de
 * composition du devis (console pharmacien) d'exiger un geste supplémentaire quand ce drapeau est vrai.
 */
export function guardMatches(matches: Match[]): GuardedMatch[] {
  return matches.map((m) => ({
    ...m,
    requiresPharmacistValidation: !canAutoQuote(m.product.regulatory_status),
  }));
}
