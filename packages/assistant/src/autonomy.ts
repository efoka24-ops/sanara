/**
 * US25 (T206, T207) : quand l'assistant peut-il envoyer un devis seul ?
 *
 * N1 : tout est validé par un pharmacien. N2 : seules les réponses simples (disponibilité, horaires,
 * statut) partent sans validation, jamais un devis. N3 : un devis part seul si chaque ligne est lue
 * avec une confiance suffisante, retrouvée au catalogue, disponible, et si aucun produit n'est
 * réglementé (listes I et II, stupéfiants). Le serveur refait le même contrôle : ce module sert à
 * l'écran et aux tests, il ne remplace pas la vérification côté serveur.
 */

export type AutonomyLevel = 1 | 2 | 3;

export interface AutonomyRules {
  /** Confiance minimale de lecture (0 à 100) pour chaque ligne. */
  minConfidence: number;
  /** Part des devis automatiques renvoyée en contrôle a posteriori, en pour cent. */
  samplingPercent: number;
  /** Sous ce taux de lectures acceptées sans correction, l'écran propose de redescendre d'un niveau. */
  alertBelow: number;
  /** T306 : familles de produits autorisées au niveau 3. `null` = toutes les familles. */
  allowedFamilies: string[] | null;
}

export const DEFAULT_RULES: AutonomyRules = {
  minConfidence: 90,
  samplingPercent: 10,
  alertBelow: 85,
  allowedFamilies: null,
};

/** Statuts réglementaires des produits, du plus libre au plus contrôlé. */
export type RegulatoryStatus = 'free' | 'prescription_only' | 'list_i' | 'list_ii' | 'narcotic';

/** Une ligne lue puis rapprochée du catalogue. */
export interface Candidate {
  confidence: number;
  /** Statut du produit retenu, ou null si aucun produit du catalogue ne correspond. */
  regulatory: RegulatoryStatus | null;
  available: boolean;
  /** T306 : identifiant de la famille du produit retenu, ou null si aucune famille (ou aucun produit). */
  family?: string | null;
}

export type HumanReason =
  | 'level'
  | 'empty'
  | 'anomaly'
  | 'unmatched'
  | 'regulated'
  | 'family'
  | 'low_confidence'
  | 'unavailable';

export type Decision = { mode: 'auto' } | { mode: 'human'; reason: HumanReason };

/** Produits qu'un devis automatique peut contenir. Tout le reste passe par un pharmacien. */
export function autoQuoteAllowed(status: RegulatoryStatus): boolean {
  return status === 'free' || status === 'prescription_only';
}

/**
 * Décision pour une demande. L'ordre des contrôles fixe la raison affichée au pharmacien : un produit
 * réglementé l'emporte sur une confiance faible, pour qu'il sache pourquoi la demande lui revient.
 */
export function decideAutonomy(
  level: AutonomyLevel,
  rules: AutonomyRules,
  lines: Candidate[],
  anomalies: readonly string[] = [],
): Decision {
  if (level < 3) return { mode: 'human', reason: 'level' };
  if (lines.length === 0) return { mode: 'human', reason: 'empty' };
  if (anomalies.length > 0) return { mode: 'human', reason: 'anomaly' };
  if (lines.some((l) => l.regulatory === null)) return { mode: 'human', reason: 'unmatched' };
  if (lines.some((l) => !autoQuoteAllowed(l.regulatory!)))
    return { mode: 'human', reason: 'regulated' };
  if (
    rules.allowedFamilies !== null &&
    lines.some((l) => l.family == null || !rules.allowedFamilies!.includes(l.family))
  )
    return { mode: 'human', reason: 'family' };
  if (lines.some((l) => l.confidence < rules.minConfidence))
    return { mode: 'human', reason: 'low_confidence' };
  if (lines.some((l) => !l.available)) return { mode: 'human', reason: 'unavailable' };
  return { mode: 'auto' };
}

/** Faut-il proposer de redescendre d'un niveau ? Seulement avec assez de lectures pour juger. */
export function suggestDowngrade(
  level: AutonomyLevel,
  rules: AutonomyRules,
  stats: { lines: number; acceptedRate: number | null },
  minLines = 20,
): boolean {
  return (
    level > 1 &&
    stats.acceptedRate !== null &&
    stats.lines >= minLines &&
    stats.acceptedRate < rules.alertBelow
  );
}
