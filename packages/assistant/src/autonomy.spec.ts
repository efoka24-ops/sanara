import { describe, expect, it } from 'vitest';
import { DEFAULT_RULES, decideAutonomy, suggestDowngrade, type Candidate } from './autonomy';

const ok: Candidate = { confidence: 95, regulatory: 'free', available: true };

describe('decideAutonomy (US25)', () => {
  it('N1 et N2 : aucun devis ne part sans pharmacien', () => {
    expect(decideAutonomy(1, DEFAULT_RULES, [ok])).toEqual({ mode: 'human', reason: 'level' });
    expect(decideAutonomy(2, DEFAULT_RULES, [ok])).toEqual({ mode: 'human', reason: 'level' });
  });

  it('N3 : produits libres lus avec assez de confiance, le devis part seul', () => {
    expect(
      decideAutonomy(3, DEFAULT_RULES, [ok, { ...ok, regulatory: 'prescription_only' }]),
    ).toEqual({ mode: 'auto' });
  });

  it.each(['list_i', 'list_ii', 'narcotic'] as const)(
    'N3 : un produit %s renvoie toujours au pharmacien, même lu à 100 %%',
    (status) => {
      expect(
        decideAutonomy(3, DEFAULT_RULES, [
          ok,
          { confidence: 100, regulatory: status, available: true },
        ]),
      ).toEqual({ mode: 'human', reason: 'regulated' });
    },
  );

  it('N3 : confiance sous le seuil, ligne introuvable, rupture ou lecture douteuse', () => {
    expect(decideAutonomy(3, DEFAULT_RULES, [{ ...ok, confidence: 89 }])).toEqual({
      mode: 'human',
      reason: 'low_confidence',
    });
    expect(
      decideAutonomy(3, { ...DEFAULT_RULES, minConfidence: 80 }, [{ ...ok, confidence: 89 }]),
    ).toEqual({ mode: 'auto' });
    expect(decideAutonomy(3, DEFAULT_RULES, [{ ...ok, regulatory: null }])).toEqual({
      mode: 'human',
      reason: 'unmatched',
    });
    expect(decideAutonomy(3, DEFAULT_RULES, [{ ...ok, available: false }])).toEqual({
      mode: 'human',
      reason: 'unavailable',
    });
    expect(decideAutonomy(3, DEFAULT_RULES, [ok], ['low_confidence'])).toEqual({
      mode: 'human',
      reason: 'anomaly',
    });
    expect(decideAutonomy(3, DEFAULT_RULES, [])).toEqual({ mode: 'human', reason: 'empty' });
  });

  it('un produit réglementé l’emporte sur une confiance faible dans la raison donnée', () => {
    expect(
      decideAutonomy(3, DEFAULT_RULES, [
        { ...ok, confidence: 10 },
        { ...ok, regulatory: 'narcotic' },
      ]),
    ).toEqual({ mode: 'human', reason: 'regulated' });
  });

  it('T306 : sans restriction de famille (null), tout statut libre peut partir seul', () => {
    expect(
      decideAutonomy(3, { ...DEFAULT_RULES, allowedFamilies: null }, [
        { ...ok, family: 'fam-antalgiques' },
      ]),
    ).toEqual({ mode: 'auto' });
  });

  it('T306 : une famille hors de la liste autorisée renvoie au pharmacien avec la raison « family »', () => {
    const rules = { ...DEFAULT_RULES, allowedFamilies: ['fam-antalgiques'] };
    expect(decideAutonomy(3, rules, [{ ...ok, family: 'fam-antalgiques' }])).toEqual({
      mode: 'auto',
    });
    expect(decideAutonomy(3, rules, [{ ...ok, family: 'fam-antibiotiques' }])).toEqual({
      mode: 'human',
      reason: 'family',
    });
    expect(decideAutonomy(3, rules, [{ ...ok, family: null }])).toEqual({
      mode: 'human',
      reason: 'family',
    });
  });
});

describe('suggestDowngrade (US25)', () => {
  it('propose de redescendre quand le taux chute, avec assez de lectures', () => {
    expect(suggestDowngrade(3, DEFAULT_RULES, { lines: 40, acceptedRate: 80 })).toBe(true);
    expect(suggestDowngrade(3, DEFAULT_RULES, { lines: 5, acceptedRate: 40 })).toBe(false);
    expect(suggestDowngrade(1, DEFAULT_RULES, { lines: 40, acceptedRate: 40 })).toBe(false);
    expect(suggestDowngrade(2, DEFAULT_RULES, { lines: 40, acceptedRate: 92 })).toBe(false);
  });
});
