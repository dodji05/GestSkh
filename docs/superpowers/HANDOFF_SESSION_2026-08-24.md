# Handoff de session — Projet SKH — 2026-08-24

Document d'export de session pour reprise sur un autre poste de travail. Rédigé pour un assistant (Claude Code)
qui n'a aucun autre contexte que ce fichier + le dépôt git + la mémoire persistante (`~/.claude/projects/.../memory/`,
si accessible depuis le nouveau poste — sinon voir la section dédiée plus bas, son contenu est reproduit ici).

---

## 1. Nature du projet et règles absolues (résumé de CLAUDE.md)

**SKH** = réécriture iso-fonctionnelle (Symfony 8) d'une application WinDev de gestion de stock, en production,
**qui fonctionne bien**. Le changement est technique, pas fonctionnel. **Le fichier `CLAUDE.md` à la racine du
dépôt fait foi** — ce résumé peut être incomplet ou légèrement daté, toujours le relire en entier avant de coder.

**Règles non négociables :**

1. **Structure des 15 tables legacy figée.** Aucune colonne ajoutée/modifiée/supprimée, sauf 2 exceptions
   explicitement validées et documentées :
   - `user.IDMagasin` (table CIBLE Symfony, pas legacy) — cloisonnement par magasin.
   - `BonLivraison.NumProforma` (table LEGACY, exception plus lourde car partagée avec WinDev en production) —
     ajoutée le 2026-08-23, documentée dans `docs/00_REVISION_v2.4_Champs_Facture_Proforma_Livraison.md`.
   Toute AUTRE demande de colonne sur une table legacy doit être signalée et validée explicitement, jamais décidée
   seul.
2. **Seules 4 tables nouvelles** : `MouvementStock`, `AuditLog`, `Inventaire`, `LigneInventaire`.
3. **Aucune logique métier dans les contrôleurs.** Contrôleur → service applicatif (use case, transaction) →
   service métier (règles) → entités.
4. **`GestionnaireStock` est le SEUL composant autorisé** à écrire dans `Stock` et `MouvementStock`.
5. **Toute opération métier = une transaction Doctrine unique** (document + mouvements + stock + audit, tout ou
   rien). Patron `wrapInTransaction()` OU transaction manuelle
   (`beginTransaction()`/`commit()`/`rollBack()`) selon si le contrôleur doit pouvoir réafficher un formulaire
   après refus dans la MÊME requête (transaction manuelle, ex. `CreerCommandeUseCase`) ou non (`wrapInTransaction()`,
   ex. `SupprimerProduitUseCase`, `SupprimerCommandeUseCase`).
6. **`MouvementStock` et `AuditLog` immuables** : pas de setter, pas de `remove()`, pas d'UPDATE/DELETE.
7. **Cohabitation** : WinDev tourne en parallèle sur la même base. Chaque écriture Symfony porte
   `Application = 'SYMFONY'`.
8. **Messages d'erreur = ceux de la matrice des règles** (`docs/Lot2/07_Matrice_Regles_Metier.md`), mot pour mot.

**Invariants du stock** : augmente uniquement par appro/annulation livraison/ajustement positif/init ; diminue
uniquement par livraison/annulation appro/ajustement négatif ; jamais négatif (blocage strict) ; une commande NE
modifie JAMAIS le stock ; verrou pessimiste (`SELECT ... FOR UPDATE`) sur `Stock`, produits triés par IDProduit
(anti-interblocage).

**Les 3 workflows de vente** (chacun son propre menu) :

| Cas | Type | Description |
|---|---|---|
| Cas 1 | `ALC` | BC saisi → BL prérempli → livraisons **multiples** possibles |
| Cas 2 | `SBC` | BL saisi directement → BC auto-généré, numéro **provisoire**, `EstRegularise=0` → régularisation ultérieure |
| Cas 3 | `VD` | BL saisi directement → BC auto-généré **et auto-régularisé immédiatement** |

**Méthode de travail imposée** : lire la doc avant de coder, signaler toute contradiction doc/code plutôt que de
trancher seul, ne jamais inventer une règle métier — demander.

---

## 2. Ma méthode de travail (process suivi tout au long de cette session)

### 2.0 Dépendance : le plugin `superpowers`

Toutes les skills citées ci-dessous viennent du plugin **`superpowers`** (marketplace `claude-plugins-official`),
installé **localement** sur le poste où cette session a tourné (`~/.claude/plugins/cache/claude-plugins-official/superpowers/`).
Ce n'est PAS synchronisé automatiquement via le compte — sur un nouveau poste, il faut le réinstaller :
`/plugin marketplace add claude-plugins-official` puis `/plugin install superpowers` (depuis un terminal
interactif Claude Code, pas depuis une session déjà démarrée) — ou `/plugin` seul pour chercher "superpowers"
dans le gestionnaire si ces commandes exactes ont changé.

**Si le plugin n'est pas disponible sur le nouveau poste** : la méthode décrite en 2.1-2.3 reste applicable À LA
MAIN, sans invoquer les skills formellement — c'est la DISCIPLINE qui compte (conception validée avant code,
spec+plan écrits, dispatch d'agents frais par tâche avec revue systématique, jamais de confiance aveugle dans un
rapport d'agent), pas l'outillage `Skill` en tant que tel. Continuer à écrire les specs/plans dans
`docs/superpowers/specs/` et `docs/superpowers/plans/` (les répertoires eux-mêmes ne dépendent pas du plugin) et
à utiliser l'outil `Agent` directement pour le dispatch, en reproduisant manuellement les étapes du cycle SDD
décrit en 2.2 (BASE avant dispatch, paquet de revue avant chaque revue, ledger de suivi, etc.).

### 2.1 Skills invoquées systématiquement

- **`superpowers:brainstorming`** — invoquée AVANT toute action dès qu'une demande de feature arrive, même
  "simple". Process : explorer le contexte projet → poser des questions de clarification UNE PAR UNE → proposer
  2-3 approches → présenter la conception par sections → écrire la spec dans
  `docs/superpowers/specs/YYYY-MM-DD-<sujet>-design.md` → auto-relecture → faire valider par le porteur de projet
  → seulement ensuite passer au plan. **Jamais de code avant validation de la conception.**
- **`superpowers:writing-plans`** — transforme la spec validée en plan d'implémentation détaillé
  (`docs/superpowers/plans/YYYY-MM-DD-<sujet>.md`), tâche par tâche, avec le code exact à écrire (pas de
  placeholder), les fichiers à toucher, les interfaces produites/consommées entre tâches.
- **`superpowers:subagent-driven-development`** (SDD) — exécution du plan, choisie systématiquement par le
  porteur de projet ("Subagent-Driven") plutôt que l'exécution inline. Voir détail en 2.2.
- **`superpowers:finishing-a-development-branch`** — à la fin de chaque lot : vérifier les tests, détecter
  l'environnement git, présenter les options (fusion locale / PR / garder tel quel), exécuter le choix,
  nettoyer.

### 2.2 Le cycle SDD (Subagent-Driven Development), répété pour chaque lot

1. Créer une branche `feature/<nom-du-lot>` depuis `main` (jamais commiter directement sur `main` — un hook du
   projet bloque ça de toute façon, il faut passer par une branche).
2. Résoudre l'espace de travail du plan : `scripts/sdd-workspace <plan>` → répertoire git-ignoré
   `.superpowers/sdd/<nom-du-plan>/`, contient le ledger (`progress.md`) et tous les artefacts (briefs, rapports,
   diffs de revue) de CE plan uniquement.
3. Créer le ledger avec en première ligne `# SDD ledger — plan: <chemin du plan>`.
4. Pour chaque tâche du plan :
   - `scripts/task-brief <plan> <N>` → extrait le texte complet de la tâche dans un fichier dédié.
   - Dispatcher un agent implémenteur (outil `Agent`, `subagent_type: "claude"` ou `"general-purpose"` selon le
     cas, **toujours avec un `model` explicite** — `haiku` pour le mécanique/complètement spécifié, `sonnet` pour
     le jugement/l'intégration/les vérifications réelles en navigateur, `opus` réservé à la revue finale de
     branche). Le prompt de dispatch contient : le chemin du brief (à lire en premier), le contexte minimal
     (où ça s'insère), les décisions/interfaces des tâches précédentes que le brief ne peut pas connaître, le
     chemin du fichier de rapport à écrire, les contraintes CLAUDE.md pertinentes.
   - **Exigence systématique répétée dans chaque dispatch** : toute vérification manuelle doit être RÉELLEMENT
     exécutée (vrai compte de test jetable créé puis supprimé, vraie requête HTTP/navigateur, vraie requête SQL
     collée en brut) — jamais une déduction du code présentée comme un résultat observé. Ce point a été violé
     plusieurs fois par des implémenteurs (notamment aux tout premiers lots), toujours détecté en revue et corrigé
     par un round de fix — la consigne est maintenant explicite dans chaque dispatch pour l'éviter.
   - Une fois l'implémenteur `DONE` : générer le paquet de revue
     (`scripts/review-package <plan> <BASE> <HEAD>`, BASE = commit AVANT le dispatch, jamais `HEAD~1`) et
     dispatcher un agent reviewer (modèle scalé à la complexité/au risque du diff — `sonnet` la plupart du temps).
   - Si la revue trouve un défaut Important/Critical : round de correction — reprendre le MÊME agent implémenteur
     (via `SendMessage` à son `agentId`, jamais un nouveau dispatch pour les rounds 1-3) avec les findings exacts,
     puis re-revue CIBLÉE (scope = seulement les findings, pas une revue complète refaite).
   - Findings Minor : consignés dans le ledger, jamais de round de correction pour un Minor seul.
   - Compléter la tâche dans le ledger (`Task N: complete (commits X..Y, review clean)`).
5. Une fois toutes les tâches faites : revue finale de branche complète (modèle `opus`, sur TOUT le diff de la
   branche depuis `git merge-base main HEAD`), qui voit des choses invisibles tâche par tâche (cohérence
   cross-fichiers, régression sur un point d'appel non prévu par le plan, etc. — c'est arrivé plusieurs fois).
6. Si la revue finale trouve des findings : **UN SEUL** agent de correction pour TOUS les findings combinés
   (jamais un agent par finding), puis UNE SEULE re-revue ciblée. Peut nécessiter un 2e round si la re-revue
   trouve une régression introduite par le 1er round de fix (c'est arrivé une fois, sur le lot BL Cas 1/2/3).
7. Une fois la revue finale clean : supprimer l'espace de travail du plan (`rm -rf .superpowers/sdd/<nom-du-plan>/`
   — l'historique git fait foi désormais), puis `superpowers:finishing-a-development-branch`.

### 2.3 Discipline générale appliquée tout au long de la session

- **Ne jamais faire confiance aveuglément au rapport d'un agent** — les reviewers relisent le code source
  réel, relancent les tests eux-mêmes, vérifient les affirmations avec des `grep`/lectures indépendantes plutôt
  que de prendre le rapport pour argent comptant. Plusieurs fois, un reviewer a corrigé/complété l'explication
  technique d'un implémenteur après vérification indépendante.
- **Signaler plutôt que trancher seul** dès qu'une contradiction doc/code ou une ambiguïté de règle métier
  apparaît (ex. le changement de permission CREER_COMMANDE, l'exception NumProforma).
- **Correctifs triviaux (une ligne, cosmétiques)** : faits directement par moi (le contrôleur de session), pas
  par un dispatch d'agent — évite la surcharge d'un agent pour un changement d'une ligne.
- **Erreurs commises et corrigées pendant cette session, à ne pas reproduire** :
  - `git add -A` a une fois embarqué des fichiers internes de session (`.claude/orchestration/`,
    `.claude/telemetry/`...) dans un commit — corrigé en les retirant du suivi git et en complétant `.gitignore`.
    **Toujours vérifier `git status` avant un `git add -A` large.**
  - Un round de fix a une fois été lancé par erreur avec `isolation: "worktree"` — un fix-loop doit rester sur la
    MÊME branche que le travail original, jamais dans un worktree isolé.
  - Un `git commit`/`git checkout` combinés dans une seule commande bash peuvent être bloqués par le hook de
    protection de branche (qui vérifie la branche AVANT l'exécution de la commande composée) — toujours séparer
    `git checkout -b ...` et `git commit` en deux appels Bash distincts.

---

## 3. Outils / plugins / agents utilisés

- **Skills du plugin `superpowers`** : `brainstorming`, `writing-plans`, `subagent-driven-development`,
  `finishing-a-development-branch`, `using-git-worktrees` (pour les correctifs isolés hors du flux SDD principal).
- **Outil `Agent`** (dispatch de sous-agents) — `subagent_type` utilisés : `"claude"` (générique, la plupart des
  implémenteurs/reviewers), `"Explore"` (exploration en lecture seule du code avant conception). Modèles :
  `haiku` (tâches mécaniques, code complet fourni dans le brief), `sonnet` (jugement, intégration, vérification
  réelle en navigateur), `opus` (revue finale de branche uniquement).
- **`SendMessage`** — pour reprendre un agent déjà dispatché (rounds de correction), jamais un nouveau `Agent`
  pour les rounds 1-3 d'un fix loop.
- **Outil `Bash`** — exécution directe de commandes git/composer/phpunit/mysql par moi-même (le contrôleur),
  jamais par les agents pour les opérations git sensibles au niveau branche.
- **Navigateur intégré** (`mcp__Claude_Browser__*`) — vérification visuelle manuelle des écrans (screenshots,
  navigation, lecture de page) faite par moi directement dans certains cas (ex. vérification finale de la
  réorganisation des menus), en plus des vérifications faites par les agents implémenteurs eux-mêmes.
- **Mémoire persistante** (`~/.claude/projects/-Applications-MAMP-htdocs-SKH/memory/`) — fichiers markdown, un
  fait par fichier, indexés dans `MEMORY.md`. Contenu actuel reproduit en section 7 de ce document (au cas où le
  nouveau poste n'a pas accès à ce répertoire).
- **Environnement technique** :
  - PHP 8.4.17 : `/Applications/MAMP/bin/php/php8.4.17/bin/php` — **exporter le PATH avant chaque commande**
    (`export PATH="/Applications/MAMP/bin/php/php8.4.17/bin:$PATH"`).
  - MySQL via MAMP, arrête souvent entre sessions : `bash /Applications/MAMP/bin/startMysql.sh` pour redémarrer.
  - Serveur de dev configuré dans `.claude/launch.json` (`php -S 127.0.0.1:8901 -t public`).
  - L'utilisateur applicatif MySQL `skh_app` n'a AUCUN droit DDL — toute migration nécessite un override
    `DATABASE_URL=mysql://root:root@...` ponctuel (voir commentaire dans `config/packages/doctrine.yaml`).

---

## 4. Ce qui est fait ✓ (fusionné dans `main`, HEAD actuel = `b23ece2`)

Dans l'ordre chronologique de cette session (et un peu avant) :

1. **Refonte AdminLTE** (module UI, avant le début du tracking détaillé de cette session) — habillage visuel de
   toute l'app, structure `app-wrapper`/`app-header`/`app-sidebar`/`app-main`, navigation, tests.
2. **Correction CREER_COMMANDE** : retiré de `ROLE_SECRETAIRE`, réservé à `ROLE_MAGASINIER` + admin (révision
   v2.2).
3. **Confirmation post-BC + modification de BC** (Cas 1) : écran "Voulez-vous livrer maintenant ?" avec 3 boutons
   (Oui/Non/Modifier), modification complète du BC tant qu'aucun BL n'existe, numéro de BC facultatif
   auto-généré (`BC-{magasin}-{année}-{mois}-{séquence}`) — révision v2.3.
4. **Formulaire de saisie de vente dynamique** (recherche client/produit en autocomplete, tableau réactif,
   modal d'ajout rapide de client, RG-VTE-10 répliquée à la création de BC) — sur les 3 formulaires de vente.
   Revue finale ayant trouvé et corrigé : modal cassé (Bootstrap JS jamais vendorisé), N+1 massif, parcours
   RG-VTE-10 cassé de bout en bout.
5. **Liste de gestion des bons de commande** (`/commandes`, Cas 1+2) avec actions conditionnelles par
   type/état (Générer le BL / Voir détails / Modifier / Régulariser / Supprimer), + implémentation de la
   suppression d'un BC (RG-VTE-12, jamais codée avant), + verrou pessimiste anti-TOCTOU sur cette suppression
   (cohabitation WinDev), + lien de détails sur l'écran de régularisation existant.
6. **Réorganisation des menus** : "Vente directe"/"Livraison sans BC"/"Nouveau bon de commande" pointent
   désormais vers une LISTE (pas directement le formulaire), chaque liste a un bouton "+ Nouveau", colonnes
   Magasin/Type/État retirées des tableaux, actions en icônes (pas de texte).
7. **Champs facture/proforma/date de livraison + stock + client visible sur les 3 BL** (dernier lot fusionné) :
   - Migration `BonLivraison.NumProforma` (exception validée, table legacy).
   - N° de facture (facultatif, 3 Cas), n° proforma (facultatif, Cas 1/2 SEULEMENT), date de livraison (devient
     une vraie saisie utilisateur, remplace la date système).
   - Stock affiché dans le tableau du Cas 1 (déjà présent Cas 2/3).
   - Quantité à livrer non pré-remplie (Cas 1).
   - Client mis en évidence visuellement sur les 3 écrans.
   - **2 vrais bugs trouvés et corrigés en cours de route** : `BonLivraisonController::modifier()` plantait
     (`ArgumentCountError`) sur la modification d'un BL Cas 1 déjà validé ; la date de livraison repartait
     silencieusement sur aujourd'hui si le formulaire Cas 1 se réaffichait après une erreur métier.
   - **2 rounds de correction en revue finale** : limite de longueur manquante sur facture/proforma/n° de BL
     (risque de 500 "Data too long"), régression introduite par le round 1 lui-même sur le report de
     `dateLivraison` pour un BL legacy à date NULL.

---

## 5. Ce qui est en cours 🔄

**Rien n'est en cours au sens strict** — toutes les tâches lancées ont été menées à leur terme (fusionnées ou
explicitement mises en pause, voir section 6). Le dépôt est dans un état propre (`git status` vide, sur `main`).

---

## 6. Ce qui reste à faire 📋

### 6.1 Demande explicitement mise en pause par le porteur de projet — priorité déclarée

**Écran de résumé après soumission d'un bon de livraison (Cas 1/2/3) avec boutons Modifier/Supprimer.**

Demandé le 2026-08-24, exploration déjà faite, mise en pause avec l'instruction explicite "garde ça en mémoire,
on l'implémentera plus tard". Détail complet dans la mémoire persistante (section 7 ci-dessous) ou dans
`~/.claude/projects/-Applications-MAMP-htdocs-SKH/memory/ecran_resume_bl_a_faire.md`.

**Résumé du blocage central** : `BonLivraisonController::modifier()`/`::annuler()` sont AUJOURD'HUI restreints
au Cas 1 (ALC) uniquement (403 pour Cas 2/3) à cause d'un risque de **"commande fantôme"** : pour les Cas 2/3, le
bon de commande (`Commande`) est auto-généré EN MÊME TEMPS que le BL — si on annule/modifie le BL sans traiter
cette Commande, elle reste orpheline en base (bloquée à vie dans l'écran de régularisation pour SBC, ou vente
soldée fictive pour VD).

**Décision déjà validée par le porteur de projet** (à ne pas redemander) :
- Étendre Modifier/Supprimer aux 3 Cas (pas seulement Cas 1).
- Lors de la SUPPRESSION (annulation) d'un BL Cas 2/Cas 3, le bon de commande auto-généré associé doit
  ÉGALEMENT être supprimé (suppression en cascade, même transaction).
- Cas particulier d'un SBC déjà RÉGULARISÉ (vrai n° de BC saisi, `EstRegularise=1`) : sa Commande a alors une
  identité métier légitime, PAS un cas fantôme — **reste à trancher séparément avec le porteur de projet, ne pas
  supposer.**

**Mécanique minimale sûre déjà esquissée par l'exploration** (à valider en conception avant de coder) :
- Annulation Cas 2 (non régularisé)/Cas 3 : supprimer en cascade la `Commande` (+ ses `LigneCde`) dans la même
  transaction que la suppression du BL.
- Modification Cas 2/3 : resynchroniser les `LigneCde` de la Commande à partir des nouvelles `LigneBL` du BL
  modifié, dans la même transaction.
- Fichiers déjà identifiés comme centraux : `src/Controller/Vente/BonLivraisonController.php`
  (`refuserSiCommandeNonAlc()`, lignes ~620-629 ; `modifier()` ~267-330 ; `annuler()` ~497-545),
  `src/Application/UseCase/ModifierAnnulerBonLivraisonUseCase.php`.

**Prochaine étape concrète pour reprendre** : suivre le process habituel (brainstorming → spec → plan → SDD),
en partant de cette mécanique déjà esquissée plutôt que de re-explorer depuis zéro.

### 6.2 Dette non bloquante, notée mais pas planifiée

Fichier de référence complet : `docs/superpowers/dette-tests-formulaire-vente-dynamique.md` (committé sur
`main`). Résumé :

- **Formulaire de vente dynamique** : aucun test automatisé sur les 3 endpoints de
  `RechercheDocumentVenteController` (recherche client, recherche produit + cloisonnement magasin, création
  rapide de client), ni sur les 3 contrôleurs Stimulus JS.
- **Liste de gestion des BC** : aucun test sur le rendu de `/commandes` (matrice actions × type × état), et
  surtout le **verrou anti-TOCTOU de `SupprimerCommandeUseCase`** n'a aucun test de concurrence réelle (vérifié
  seulement par lecture du code Doctrine/contrainte FK — point le plus important si on y revient).
- **Champs facture/proforma/livraison** : aucun test n'affirme la persistance réelle des valeurs saisies
  (vérifié manuellement à chaque tâche), ni la correction du round 2 de la revue finale (BL legacy à
  `DateLivraison` NULL, `numBonLivraison` Cas 1 > 50 caractères).
- **Turbo Drive avale les réponses 200 aux formulaires invalides** — bug préexistant, présent sur TOUTE
  l'application, pas propre à un lot en particulier. Neutralisé localement (`data-turbo="false"`) sur les
  formulaires de vente concernés, mais le problème de fond (config Turbo globale) n'est pas corrigé.
- **`config/packages/doctrine.yaml`** : le commentaire sur le comportement de `doctrine:migrations:diff`
  (affirme que `SchemaTool` "réélargit" le `schema_filter") est FAUX pour `migrations:diff` spécifiquement
  (vrai seulement pour `doctrine:schema:update`, commande retirée du conteneur) — signalé dans le docblock de
  `migrations/Version20260823210028.php` et la révision v2.4, jamais corrigé dans `doctrine.yaml` lui-même.
- **Refonte design visuelle de l'app** — le porteur de projet juge le design global mauvais, explicitement mis
  de côté pour plus tard, pas de chantier lancé.

### 6.3 Questions ouvertes historiques du projet (jamais résolues, antérieures à cette session)

Copiées depuis CLAUDE.md — toujours d'actualité au 2026-08-24 :
1. Qui a le droit de transférer un produit d'un magasin à un autre ?
2. Codes-barres en doublon (114) : tout régénérer, ou seulement le plus récent de chaque paire ?
3. Produits obsolètes : aucune colonne « actif » possible — liste d'exclusion applicative ?
4. Modèles d'édition WinDev : à fournir avant le module M8.

---

## 7. Mémoire persistante — contenu actuel (reproduit ici au cas où)

Chemin normal : `~/.claude/projects/-Applications-MAMP-htdocs-SKH/memory/`, indexé par `MEMORY.md`. Si le
nouveau poste de travail a accès au même compte/répertoire utilisateur, ces fichiers seront chargés
automatiquement en contexte — sinon, en voici le contenu résumé :

1. **`feedback_no_coauthor_trailer.md`** — le porteur de projet ne veut PAS de ligne `Co-Authored-By: Claude`
   dans les messages de commit sur ce projet. Respecté dans tous les commits de cette session.
2. **`dette_tests_vente_dynamique.md`** — pointe vers `docs/superpowers/dette-tests-formulaire-vente-dynamique.md`
   (contenu complet reproduit en section 6.2 ci-dessus).
3. **`design_refonte_a_faire.md`** — le porteur de projet juge le design global de l'app mauvais, à traiter plus
   tard, pas maintenant (contenu complet reproduit en section 6.2 ci-dessus).
4. **`ecran_resume_bl_a_faire.md`** — la demande en pause détaillée en section 6.1 ci-dessus, avec tout le détail
   de l'exploration sur le risque de commande fantôme.

---

## 8. Pour reprendre concrètement sur le nouveau poste

```bash
cd /Applications/MAMP/htdocs/SKH   # ou l'équivalent sur le nouveau poste
git status                          # doit être clean, sur main, HEAD = b23ece2 (ou plus récent)
git log --oneline -5                # confirmer l'état
export PATH="/Applications/MAMP/bin/php/php8.4.17/bin:$PATH"
bash /Applications/MAMP/bin/startMysql.sh
php -d memory_limit=1G bin/phpunit  # doit être vert (573 tests au moment de la rédaction)
```

Puis relire ce fichier + `CLAUDE.md` en entier avant de reprendre le chantier en pause (section 6.1) ou toute
nouvelle demande.
