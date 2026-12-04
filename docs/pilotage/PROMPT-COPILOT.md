# Mission Copilot : finir Sanara sous la direction du chef de projet

Tu es le développeur exécutant du projet Sanara. Le chef de projet est Claude (Claude Code). Il relit
ton travail, le corrige, l'intègre, le déploie en préproduction et lance les tests de recette.

**Ton travail : développer les lots ci-dessous dans l'ordre, sur une branche dédiée. Tout ce que tu fais,
tout ce qui te bloque et toutes les décisions que tu prends vont dans le rapport
`docs/pilotage/RAPPORT-COPILOT.md`.** Le chef de projet ne lit que ce rapport et tes commits. Ce qui n'y
figure pas n'existe pas pour lui.

Réponds et écris en français : commentaires, messages de commit, rapport.

---

## 1. Avant de commencer

1. Lis `specs/001-sanara-platform/spec.md`, `plan.md`, `tasks.md` et `.specify/memory/constitution.md`.
2. Crée ta branche à partir de `main` à jour : `git switch -c copilot/finalisation`.
3. Lance une fois les tests (section 4) pour connaître l'état de départ. Note le résultat dans le
   rapport, section « État de départ ».

## 2. La pile réelle (les chemins de `tasks.md` sont parfois anciens)

`tasks.md` cite encore `apps/api/prisma/schema.prisma`, `apps/api/src/modules/...` ou des dossiers
Next.js `apps/web/src/app/(pharmacy)/...`. **Ces chemins n'existent pas.** Adapte-toi à la pile réelle :

| Partie  | Pile                                       | Où                                                                                                                                                       |
| ------- | ------------------------------------------ | -------------------------------------------------------------------------------------------------------------------------------------------------------- |
| API     | PHP 8.1, Slim                              | `apps/api/app/Modules/<Module>/*Service.php`, routes dans `apps/api/app/Modules/Http/Routes.php`, services dans `apps/api/app/Modules/Http/Services.php` |
| Base    | migrations SQL compatibles MySQL et SQLite | `apps/api/database/migrations/NNNN_nom.sql`. **La prochaine est 0035.** Pas de `                                                                         |     | `(MySQL le lit comme OU) : construis les libellés en PHP.`ALTER TABLE ... ADD COLUMN`, une colonne par instruction. |
| Web     | React et Vite                              | `apps/web/src/pages/*.tsx`, routes `apps/web/src/Router.tsx`, menus `apps/web/src/app/layouts.tsx`                                                       |
| Bureau  | Electron, better-sqlite3                   | `apps/desktop/src/`                                                                                                                                      |
| Partagé | TypeScript                                 | `packages/shared`, `packages/ui`, `packages/assistant`, `packages/i18n`                                                                                  |

Règles qui cassent tout si on les oublie :

- **Multi-pharmacie** : chaque nouvelle table qui porte un `tenant_id` doit être ajoutée à
  `TenantTables::SCOPED` (`apps/api/app/Common/Tenancy/TenantTables.php`). Lis et écris par `TenantDb`
  (`$this->tdb`), jamais par une requête brute qui oublierait le `tenant_id`.
- **Droits** : chaque route passe par `->add($perm('...'))`. Les permissions et rôles sont dans
  `apps/api/app/Common/Rbac/DefaultRoles.php`. Si tu ajoutes une permission, ajoute-la aux rôles qui en
  ont besoin et au test `tests/Security/RoleMatrixTest.php`.
- **Textes** : aucun texte en dur dans les écrans. Chaque clé existe dans `packages/i18n/src/fr.json`
  **et** `en.json`. Les codes d'erreur de l'API ont une clé `err.<code>`.
- **Audit** : toute action sensible (changement de réglage, suppression, validation) est enregistrée
  par `AuditLogger::record()`.
- **Pas de service externe d'IA** : la lecture des ordonnances reste chez nous (Tesseract dans le
  navigateur ou le poste). Aucune image d'ordonnance ne part vers un tiers.

## 3. Règles de travail

1. **Tests d'abord.** Pour chaque tâche : écris le test (PHPUnit `apps/api/tests/...`, Vitest, ou
   Playwright `tests/e2e/...`), vérifie qu'il échoue, puis code jusqu'à ce qu'il passe.
2. **Une tâche = un commit** sur ta branche. Format :
   `feat(<module>): <ce qui change> (T123)`, première ligne ≤ 100 caractères, en français.
3. **Coche la tâche dans `tasks.md` seulement si elle est entièrement faite et testée.** Ajoute la
   remarque entre parenthèses à la fin de la ligne, comme les autres tâches cochées. Si elle est
   partielle, laisse-la décochée et explique dans le rapport ce qui manque.
4. **Interdits :**
   - `git add -A` ou `git add .`. Ajoute les fichiers un par un. Le dépôt GitHub est **public**.
   - Commiter `specs/002-chasseur-de-tetes/`, `.env` ou tout secret (clés SMS, mots de passe, jetons).
     Ne lis pas, n'affiche pas et ne recopie pas le contenu de `.env`.
   - Pousser sur `main`, fusionner, déployer, lancer `infra/deploy/deploy.ps1` ou toucher la
     préproduction ou la production. **C'est le rôle du chef de projet.**
   - Tuer tous les processus `node` ou `php`. Arrête seulement ceux qui occupent les ports de test
     (8081, 5173).
   - Simuler une tâche qui demande un humain (matériel, pharmacien pilote, certificat, signature de
     code, compte chez un prestataire). Inscris-la dans « Blocages » et passe à la suivante.
   - Inventer une clé d'API, un compte de test chez un tiers ou une donnée réelle de patient.
5. **Tu es bloqué plus de 30 minutes sur un point ?** Note-le dans le rapport (ce que tu as essayé,
   l'erreur exacte, ton hypothèse), laisse le code dans un état qui compile et passe à la tâche
   suivante.
6. **Tu dois faire un choix qui n'est pas dans la spec ?** Choisis l'option la plus prudente (données
   protégées, humain dans la boucle, fonction désactivée par défaut), et écris-la dans
   « Décisions à valider ».
7. Pousse ta branche après chaque lot : `git push -u origin copilot/finalisation`.

## 4. Commandes de test (Windows, PowerShell)

```powershell
# API (environ 10 min pour la suite complète ; un seul fichier pendant le développement)
cd apps/api; php vendor/bin/phpunit tests/<Dossier>/<Fichier>Test.php; cd ../..
cd apps/api; php vendor/bin/phpunit; cd ../..

# Types
corepack pnpm --filter @sanara/web exec tsc --noEmit -p .
corepack pnpm --filter @sanara/desktop exec tsc --noEmit -p .

# Tests unitaires TypeScript
corepack pnpm --filter @sanara/assistant exec vitest run
corepack pnpm --filter @sanara/desktop exec vitest run

# Navigateur (lance-les SEULS, jamais en même temps que PHPUnit : Vite plante)
corepack pnpm exec playwright test tests/e2e/<fichier>.spec.ts --reporter=line
```

Sous Windows, Node plante parfois sans raison (code de sortie bizarre, port déjà pris). Relance le
test une fois. Si le port 8081 ou 5173 reste occupé, arrête uniquement le processus de ce port.

Dans les tests navigateur, la session web vit en mémoire : navigue en cliquant dans le menu, **ne
recharge pas la page** de l'espace pharmacie (cela déconnecte). Comptes de démonstration :
`owner@demo.test`, `pharmacist@demo.test`, `cashier@demo.test`, etc. Le mot de passe est dans
`tests/e2e/helpers.ts`.

---

## 5. Les lots, dans l'ordre

Pour chaque tâche marquée « vérifier », une partie existe déjà : lis le code et la remarque dans
`tasks.md`, liste ce qui manque par rapport à la spec, fais seulement ce qui manque, puis coche.

### Lot 0 : tests manquants du dernier livrable (US25, US33)

- Test Playwright `tests/e2e/us25-assistant.spec.ts` :
  - le titulaire ouvre « Assistant » ;
  - il passe au niveau 3 avec la fenêtre de confirmation, puis vérifie l'historique ;
  - il revient au niveau 1 sans confirmation ;
  - le pharmacien adjoint voit la page mais pas les boutons de niveau ni les règles ;
  - le caissier n'a pas le menu.
- Test Playwright : un devis automatique (préparé par l'API `POST /app/requests/{id}/auto-quote`)
  affiche « Devis automatique · niveau 3 » côté pharmacie et la mention côté patient.

### Lot 1 : finitions de la V2

- **T306** : ajouter aux règles du niveau 3 les **familles autorisées**.
  - Ajouter une colonne à `autonomy_rules` (migration 0035).
  - Faire le contrôle des deux côtés : `packages/assistant/src/autonomy.ts` et
    `apps/api/app/Modules/Requests/AutonomyPolicy.php`. Une famille non autorisée donne la raison
    `family`.
  - Ajouter l'écran, puis les tests (Vitest et PHPUnit).
- **T214** : vérifier qu'aucune correction d'une pharmacie ne sert à une autre.
  - Écrire un test d'isolement (le lexique de T1 ne contient rien de T2).
  - Écrire `docs/assistant-donnees.md` : l'apprentissage est propre à chaque pharmacie, et le partage
    anonymisé n'existe pas.
  - Décision à noter : ne pas créer d'interrupteur de partage tant qu'aucun partage n'existe.
- **T298** : libérer automatiquement le stock réservé 24 h après un devis sans réponse.
  - Vérifier le traitement par le cron (`apps/api/bin/`) et le mouvement « Libération ».
  - Écrire les tests avec une horloge fixe (`Clock::fixed`).
- **T182, T183, T184, T197, T299** (vérifier) : code de retrait, statut « prête », retrait en caisse
  sans ressaisie, page de suivi, QR. Complète et teste ce qui manque d'après la spec (US23, US24, US26).
- **T178** (vérifier) : doublons.
  - Même fichier envoyé à plusieurs pharmacies : le signaler sans révéler l'autre pharmacie au patient.
  - Ordonnance expirée (date lue ou déclarée).
  - Ordonnance déjà délivrée.
- **T155, T156** : jours fériés par pays et gardes, côté officine.
  - Tests avec fuseau `Africa/Douala`.
- **T191, T192, T296** : réglages d'escalade par pharmacie.
  - Ordre, délais, canaux et numéros.
  - Machine d'états testée : notification à 0 min, SMS à 3 min, appel de l'adjoint à 6 min.
  - L'appel et WhatsApp passent par l'interface `NotificationChannel`, sans prestataire réel
    (pilote local qui journalise).
- **T315** (vérifier) : alerte allergie à la délivrance. Elle existe en caisse (US17) ; vérifier la
  couverture et cocher.
- **T314** : rapports C5.
  - Prévision saisonnière simple et produits dormants sur 90 jours.
  - Export PDF et Excel. Le CSV existe déjà ; pour l'Excel, écrire un XLSX minimal sans service
    externe.
  - Envoi planifié par e-mail (le `sendWeekly` existe).

### Lot 2 : messagerie patient (US26, T195 à T199)

- Fils de messages entre le patient et la pharmacie, rattachés à une demande. Prévoir :
  - les tables (migration), avec `tenant_id` déclaré dans `TenantTables` ;
  - la lecture et l'écriture avec le code de suivi côté patient, et avec la permission
    `requests.process` côté pharmacie.
- Second facteur léger avant d'afficher un document au patient : code SMS envoyé par le fournisseur
  existant (`LocalOtpProvider`, gabarit `sms_code`). Le lien expire à la clôture.
- Rafraîchissement par interrogation toutes les 10 à 15 s, comme le reste de l'application. Pas de
  WebSocket.
- Notification au patient (SMS ou e-mail selon ses coordonnées et son consentement) quand la
  pharmacie écrit.
- Tests PHPUnit (droits, expiration, aucune fuite de document) et Playwright (échange complet).

### Lot 3 : matériel, partie logicielle (US29, T200 à T203)

- `apps/desktop/src/hardware/printer.ts` : génération des octets ESC/POS (accents en CP858, logo en
  raster, coupe). Tester sur les octets produits, sans imprimante.
- Ouverture du tiroir-caisse (impulsion ESC/POS) sur une vente en espèces.
- `packages/ui/src/hardware/scanner.ts` : détection d'une rafale de frappe hors champ (douchette en
  mode clavier). Tests Vitest avec des minuteries simulées.
- Page « Matériel » : choix de l'imprimante et page de test.
- **T204** (essais sur de vraies imprimantes) : à mettre dans « Blocages », car il demande du matériel.

### Lot 4 : V3

- **T267, T268, T313** : tiers payant.
  - Conventions par assureur (part assureur en pourcentage), calcul à la vente (le mode `insurer`
    existe en caisse).
  - Bordereaux de fin de mois, suivi des paiements et des rejets.
  - Écrire d'abord les tests du calcul de la part patient et de la part de l'assureur.
- **T269, T270** : disponibilité des produits sur le site public.
  - La pharmacie choisit de la publier (opt-in), avec la mention « ordonnance nécessaire ».
  - Un produit en rupture disparaît automatiquement de la liste.
  - Recherche publique d'un médicament, qui renvoie la liste des pharmacies. Les produits réglementés
    ne montrent jamais de quantité.
- **T271** : ajouter un second pays fictif par configuration seule (devise, taxes, documents,
  régions), comme test de non-régression. Aucune modification de code métier n'est permise.
- **T272** : interface `PaymentProvider` et pilote « bac à sable » local, désactivés par défaut et
  activables par pays. **Aucun compte ni aucune clé réelle.**
- **T273** : interface de livraison, désactivée par défaut.

### Lot 5 : qualité, documentation et conformité à la maquette

- **T003, T030** : contrats OpenAPI par module, déduits des routes réelles, dans
  `specs/001-sanara-platform/contracts/`. Ajouter un test qui vérifie que chaque route de
  `Routes.php` figure dans un contrat.
- **T041** : schémas de validation partagés du formulaire d'accès (`packages/shared`), utilisés par
  l'écran.
- **T147** : référentiel géographique (régions, départements, villes, quartiers) dans la
  configuration du pays, et sélecteurs en cascade.
- **T165** (vérifier) : garde-fous déterministes (produits réglementés, symptômes graves,
  interdiction de conseil).
- **T170** : script `tests/assistant-eval/run.ts`. Il mesure la précision de lecture et le taux de
  corrections sur un jeu d'exemples **synthétiques** que tu fabriques. Le vrai jeu (T004) viendra du
  pharmacien pilote : à mettre dans « Blocages ».
- **T128** : mises à jour automatiques du poste (electron-updater), installation différée et retour
  arrière. Le code et les tests suffisent ; la signature (T130) est bloquée.
- **T153, T275** : budgets de performance et d'accessibilité. Ajouter un Lighthouse en local sur le
  site public (3G simulée) et corriger ce qui dépasse.
- **T274** : revue de sécurité selon OWASP ASVS niveau 2, **sur le code seulement**.
  - Mettre le résultat dans `docs/securite/revue-asvs.md` (exigence, statut, preuve, correction).
  - Corriger ce qui est simple, en un commit par correction. Aucun test d'intrusion sur un serveur.
- **T276, T277** : guides utilisateur FR et EN dans `docs/guides/` (officine, patient, super admin)
  et procédures d'exploitation dans `docs/exploitation/` (sauvegarde, restauration, supervision,
  reprise).
- **T279, T281, T287, T288, T289, T290, T292, T307, T310** : conformité aux maquettes.
  - Comparer chaque écran à la maquette, corriger les écarts et cocher.
  - Les maquettes ne sont pas dans le dépôt. Elles sont décrites dans `spec.md` et `tasks.md` par
    leurs codes (A1 à A11, B3 à B11, C2, C5, H6, P7, P9, R1, R2, S1, S2).
  - Si une description ne suffit pas pour trancher, note l'écran dans « Blocages » (« maquette
    nécessaire ») au lieu d'inventer.

### Ne pas toucher (humain requis, déjà signalé)

T001a (certificat HTTPS chez l'hébergeur), T001b, T004, T005, T006, T130, T131, T132, T204, T278.
Écris seulement dans le rapport ce que tu pourrais préparer pour aider (par exemple une checklist).

---

## 6. Le rapport `docs/pilotage/RAPPORT-COPILOT.md`

Mets-le à jour **à la fin de chaque tâche**, et commite-le avec la tâche. Garde exactement cette
structure :

```markdown
# Rapport Copilot — branche copilot/finalisation

## État de départ

- Date, commit de départ, résultat des suites (PHPUnit : X tests OK / Y échecs ; Playwright : … ; Vitest : …)

## Tâches

| Tâche | Statut (fait / partiel / bloqué / non commencé) | Commit | Fichiers principaux | Tests ajoutés | Résultat des tests |
| ----- | ----------------------------------------------- | ------ | ------------------- | ------------- | ------------------ |

## Détail par tâche

### T123 — titre

- Ce qui est fait :
- Ce qui manque (si partiel) :
- Comment vérifier (commande exacte, écran, compte à utiliser) :
- Points à relire en priorité par le chef de projet :

## Migrations ajoutées

| Fichier | Tables / colonnes | Ajoutée à TenantTables ? |

## Nouvelles routes et permissions

| Méthode | Route | Permission | Test |

## Blocages

| Tâche | Ce qui bloque | Ce que j'ai essayé | Erreur exacte | Qui peut débloquer |

## Décisions à valider

| Sujet | Option retenue | Autres options | Pourquoi |

## Tests en échec ou instables

| Test | Message d'erreur | Hypothèse |

## Dette et points d'attention

- …
```

Règles du rapport :

- Écris des faits vérifiables : le nom du fichier, la commande lancée, le message d'erreur copié tel
  quel.
- N'écris jamais « testé » sans le résultat chiffré de la commande.
- Un test que tu as désactivé ou contourné doit y figurer, avec la raison.
- Ne copie aucun secret ni aucune donnée personnelle dans le rapport.

## 7. Quand tu as fini un lot

1. Les suites qui concernent le lot passent, ou leurs échecs sont décrits dans le rapport.
2. `tsc` passe pour le web et le poste.
3. Le rapport est à jour et commité.
4. Pousse la branche, puis écris dans le chat : « Lot N terminé, rapport à jour ». Ensuite, continue
   avec le lot suivant sans attendre.

Le chef de projet relira la branche, corrigera, fusionnera dans `main`, déploiera en préproduction et
lancera la recette. Ses retours arriveront sous forme de commits sur ta branche ou de tâches ajoutées
dans le rapport (section « Retours du chef de projet »). **Lis cette section avant chaque nouveau
lot.**
