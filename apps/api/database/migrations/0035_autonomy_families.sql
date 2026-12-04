-- T306 : familles de produits autorisées à partir seules au niveau 3 de l'assistant.
-- NULL = toutes les familles autorisées (comportement inchangé pour les pharmacies déjà réglées).
ALTER TABLE autonomy_rules ADD COLUMN allowed_families TEXT;
