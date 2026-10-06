# Déploiement automatique — mise en place

Le workflow `deploy.yml` sépare deux choses :

1. **`tests`** — tourne sur **chaque push sur `main`** (garde-fou continu) : installe les dépendances et lance `bin/phpunit` contre une base MySQL éphémère fournie par GitHub Actions (indépendante de la base de production).
2. **`deploy`** — ne se déclenche **jamais automatiquement sur un commit** (décision explicite du porteur de projet). Uniquement à la demande : onglet **Actions** du dépôt GitHub → sélectionner le workflow "Déploiement production (FTP mutualisé)" → bouton **"Run workflow"**. Il construit le projet en mode production (`composer install --no-dev`, `asset-map:compile`) puis envoie les fichiers sur l'hébergement par FTP. **Ne touche pas à la base de données** — les migrations sont appliquées à part, à la main (voir plus bas).

## Secrets GitHub à configurer

Dans le dépôt GitHub : **Settings → Secrets and variables → Actions → New repository secret**.

| Secret | Valeur |
|---|---|
| `FTP_SERVER` | Adresse du serveur FTP (ex. `ftp.skhountondji.com`) |
| `FTP_USERNAME` | Identifiant FTP |
| `FTP_PASSWORD` | Mot de passe FTP |
| `FTP_SERVER_DIR` | Dossier distant racine du projet (ex. `/www/` ou `/htdocs/` selon LWS — **pas forcément la racine FTP**, voir plus bas) |

**Aucun de ces secrets ne doit être committé** — ils vivent uniquement dans la configuration GitHub, jamais dans `.env.local` versionné.

## ⚠️ Bloqueurs à lever avant que ce workflow serve à quelque chose

1. **PHP doit être activé côté panel LWS pour ce domaine.** Sans ça, le déploiement uploadera des fichiers, mais le serveur continuera de renvoyer "Forbidden" sur toute requête `.php` — voir l'échange précédent sur ce sujet. Ce n'est pas quelque chose que ce workflow (ni le FTP en général) peut résoudre.
2. **`.env.local` doit exister UNE FOIS sur le serveur, créé manuellement** (pas par ce workflow — il est explicitement exclu de l'upload pour ne jamais l'écraser). Contenu minimal :
   ```
   APP_ENV=prod
   APP_SECRET=<généré, différent du dev>
   DATABASE_URL="mysql://user:motdepasse@host:3306/skh_db?serverVersion=8.0.32&charset=utf8mb4"
   ```
3. **`var/` doit être accessible en écriture** par le process PHP côté serveur (permissions FTP/CHMOD 775), pour que le cache prod se régénère tout seul à la première requête après chaque déploiement (le workflow n'uploade jamais `var/cache/`, volontairement — les chemins absolus compilés en local ne correspondent pas à ceux du serveur).
4. **`var/sessions/` doit être accessible en écriture — bloqueur confirmé en production le 06/10/2026.** Sans `session.save_path` explicite (`config/packages/framework.yaml`), Symfony dépendait du chemin de session PHP par défaut de l'hébergeur, pas accessible en écriture sur cet hébergement mutualisé (Hostinger) : la session ne persistait JAMAIS entre deux requêtes, donc ni le message d'erreur de connexion, ni la connexion elle-même (cookie `PHPSESSID` invalidé immédiatement) ne fonctionnaient — en silence, sans aucune erreur visible. Diagnostiqué par test HTTP direct (`curl`), voir l'historique de session de debug. Le workflow crée désormais `var/sessions/` et l'inclut dans l'upload FTP (il n'est **pas** exclu, contrairement à `var/cache/`/`var/log/`) — si les permissions FTP ne donnent pas l'écriture au process PHP après upload, les corriger manuellement via le gestionnaire de fichiers de l'hébergeur (CHMOD 775 sur `var/` et `var/sessions/`).

## Vérifier le `FTP_SERVER_DIR`

C'est le point le plus souvent mal réglé sur du mutualisé : le dossier FTP racine n'est pas toujours le dossier servi par le domaine. Connecte-toi une fois avec un client FTP classique (FileZilla, etc.) et repère le dossier qui contient déjà `public/` une fois un premier upload manuel fait, ou demande confirmation à l'hébergeur. `FTP_SERVER_DIR` doit pointer sur la racine du **projet complet** (celle qui contient `composer.json`), pas sur `public/` — le document root HTTP, lui, doit être configuré côté panel LWS pour pointer sur le sous-dossier `public/` de cette racine (voir échange précédent sur le déploiement mutualisé).

## `vendor/` n'est PAS envoyé par ce workflow

Décision explicite du porteur de projet (18/09/2026), suite à un premier déploiement bloqué : `vendor/` d'un projet Symfony contient plusieurs milliers de fichiers, et l'hébergement mutualisé ferme la connexion FTP après 3600s (1h) de session — un sync complet de `vendor/` ne peut structurellement pas tenir dans ce délai.

`vendor/` est donc exclu du transfert FTP (`exclude: **/vendor/**` dans `deploy.yml`) et doit être géré **à la main** :

1. **Premier déploiement** : générer localement `composer install --no-dev --optimize-autoloader` (et `php bin/console asset-map:compile --env=prod` pour les assets), puis envoyer `vendor/` (et le reste du projet) via FileZilla — voir aussi le contournement "un seul fichier zip" utilisé la première fois si le nombre de fichiers pose encore problème.
2. **À chaque changement de `composer.lock`** (nouvelle dépendance, mise à jour de version) : recommencer l'étape 1 pour `vendor/` uniquement — ce workflow ne le fera **jamais** automatiquement.
3. Le `deploy` du workflow continue de gérer le reste (code applicatif, `public/assets/` compilés) normalement, sans ce blocage.

## Les migrations Doctrine ne sont PAS automatisées

Décision explicite du porteur de projet : ce workflow ne touche jamais à la base de données. Quand une migration doit être appliquée en production, elle se fait à la main (ex. le SQL généré dans `docs/deploiement_creation_tables_symfony.sql`), séparément et consciemment — jamais comme effet de bord d'un déploiement de fichiers.
