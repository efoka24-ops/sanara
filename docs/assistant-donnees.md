# Données de l'assistant de lecture d'ordonnances (T214)

## Ce que l'assistant apprend

Pour chaque ligne lue sur une ordonnance et validée par un pharmacien, le lecteur retient
l'association entre le texte reconnu (normalisé : minuscules, sans accents ni ponctuation) et le
produit du catalogue finalement retenu. Ce lexique est reconstruit à la demande à partir des 90
derniers jours de `quote_lines`, jamais stocké à part — voir
`ProcessingService::lexicon()` (`apps/api/app/Modules/Requests/ProcessingService.php`) et
`GET /app/assistant/lexicon`.

## Isolation entre pharmacies

**L'apprentissage est strictement propre à chaque pharmacie (tenant).** Le lexique est reconstruit à
partir de `quotes` et `quote_lines`, lus par `TenantDb` (`$this->tdb`), qui filtre automatiquement sur
le `tenant_id` de l'utilisateur connecté ; les produits associés sont eux aussi recherchés dans le
catalogue du même tenant. Une correction faite dans la pharmacie A n'apparaît donc jamais dans le
lexique de la pharmacie B, même si les deux pharmacies vendent les mêmes produits sous les mêmes noms
commerciaux.

Ce comportement est vérifié par un test d'isolement entre deux tenants :
`apps/api/tests/Requests/PatientRequestHttpTest.php::testTheReaderLearnsFromThePharmacistsChoices`
(assertion « chaque pharmacie apprend pour elle »). Le test crée les corrections dans le tenant `T1`,
puis vérifie que `GET /app/assistant/lexicon` interrogé par un utilisateur du tenant `T2` renvoie une
liste vide.

## Partage anonymisé entre pharmacies (T214, V2/US25)

**Aucun partage anonymisé des corrections entre pharmacies n'existe aujourd'hui.** La spécification
(US25, T214) prévoit un consentement explicite de la pharmacie avant toute utilisation
inter-pharmacies de ses corrections, mais cette fonctionnalité n'est pas implémentée : il n'y a ni
agrégation inter-tenant, ni export, ni import d'un lexique partagé.

### Décision

Tant qu'aucun mécanisme de partage n'existe réellement, **aucun interrupteur de consentement n'est
ajouté à l'écran Assistant.** Ajouter un réglage « autoriser le partage anonymisé » sans fonctionnalité
derrière induirait la pharmacie en erreur (elle croirait contribuer à, ou bénéficier d'un partage qui
n'a pas lieu). Le jour où un partage inter-pharmacies sera construit, le consentement devra être :

- explicite et désactivé par défaut ;
- révocable à tout moment, avec effet sur les futures lectures seulement ;
- documenté dans ce fichier avant mise en service.
