import { describe, expect, it } from 'vitest';
import { AUTO_QUOTABLE_STATUSES, canAutoQuote, guardMatches } from './guardrails';
import type { Match } from './matching';

// T165 : le contrôle des produits réglementés doit se brancher sur le moteur de lecture. La règle
// (constitution I, apps/api/app/Modules/Catalog/ProductPolicy.php) est : seuls les produits libres ou
// sur simple ordonnance peuvent entrer dans un devis sans geste explicite du pharmacien ; stupéfiants et
// produits de liste I/II restent bloqués, à aucun niveau d'autonomie.
describe('garde-fous produits réglementés (T165)', () => {
  it('autorise seulement "free" et "prescription_only" dans un devis sans validation explicite', () => {
    expect(canAutoQuote('free')).toBe(true);
    expect(canAutoQuote('prescription_only')).toBe(true);
  });

  it('bloque stupéfiants et produits de liste, à aucun niveau d’autonomie', () => {
    for (const status of ['narcotic', 'list_i', 'list_ii']) {
      expect(canAutoQuote(status)).toBe(false);
    }
  });

  it('bloque par prudence tout statut inconnu (liste blanche, jamais liste noire)', () => {
    expect(canAutoQuote('')).toBe(false);
    expect(canAutoQuote('inconnu')).toBe(false);
  });

  it('expose la même liste blanche que ProductPolicy::autoQuoteAllowed (PHP)', () => {
    expect(AUTO_QUOTABLE_STATUSES).toEqual(['free', 'prescription_only']);
  });

  const item = (id: string, regulatory_status: string) => ({
    id,
    name: 'Produit ' + id,
    dci: null,
    strength: null,
    form: null,
    regulatory_status,
  });

  it('marque chaque correspondance réglementée comme exigeant une validation explicite du pharmacien', () => {
    const matches: Match[] = [
      { product: item('a', 'free'), score: 90 },
      { product: item('b', 'prescription_only'), score: 85 },
      { product: item('c', 'narcotic'), score: 80 },
      { product: item('d', 'list_i'), score: 70 },
      { product: item('e', 'list_ii'), score: 60 },
    ];
    const guarded = guardMatches(matches);
    // Aucune correspondance n'est retirée : le pharmacien doit toujours voir et choisir lui-même.
    expect(guarded).toHaveLength(5);
    expect(guarded.map((m) => m.requiresPharmacistValidation)).toEqual([
      false,
      false,
      true,
      true,
      true,
    ]);
    // Le score et le produit d'origine restent intacts.
    expect(guarded[2]).toMatchObject({ product: item('c', 'narcotic'), score: 80 });
  });
});
