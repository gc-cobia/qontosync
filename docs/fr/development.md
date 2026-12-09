# Environnement de développement

[Documentation](index.md) · [English](../development.md)

Le dépôt fournit son propre outillage de développement dans `dev/` : ni PHP système, ni base de données, ni Node, ni conteneur ne sont nécessaires, et rien n'est installé sur le système. Tout cet outillage est exclu du zip de version. Prérequis : Linux, `bash`, `python3` et `curl`. Le lab de test demande en plus une machine x86_64, car MariaDB ne publie pas d'archive Linux ARM64. Le navigateur headless s'appuie aussi sur des bibliothèques du système (voir [Navigateur headless](#navigateur-headless)).

## Installation

Depuis la racine du dépôt :

```bash
dev/setup/fetch-php.sh              # PHP CLI statique dans dev/php/
dev/setup/fetch-tools.sh            # PHPStan, Biome, MariaDB et le navigateur headless dans dev/tools/ (SHA256 vérifié)
python3 dev/setup/sync-refs.py      # références locales : doc de l'API Qonto, dernières versions de Dolibarr et EInvoicing
```

`fetch-tools.sh` installe des versions figées, chacune vérifiée par son SHA256 avant utilisation. Au plus une fois tous les 7 jours, il cherche aussi des versions plus récentes de ces outils et les liste. Il ne les installe pas : chaque version va avec son SHA256 dans le script, donc changer de version est une modification manuelle, décrite en tête de `dev/setup/fetch-tools.sh`. `--check-updates` lance la recherche tout de suite, `--no-update-check` la saute.

## Contrôles du code

```bash
dev/checks/phpstan.sh               # analyse statique PHP (niveau 5, PHP 8.2 à 8.5)
dev/checks/biome.sh                 # lint JavaScript et CSS
dev/checks/qonto-mock.sh            # fausse API Qonto contrôlée par rapport à la documentation Qonto
```

## Lab de test

`dev/lab/up.sh` démarre un Dolibarr jetable avec EInvoicing et QontoSync activés, sur `http://127.0.0.1:8091` (identifiants `admin` / `admin`). Il fait tourner MariaDB et le serveur intégré de PHP sous l'utilisateur courant, en écoute sur 127.0.0.1 uniquement, et garde tout son état dans `dev/lab/var/`.

```bash
dev/lab/up.sh                       # démarrer (installe tout au premier lancement)
dev/lab/up.sh --reset               # réinstaller depuis zéro
dev/lab/up.sh --real-qonto          # utiliser la vraie API Qonto au lieu de la fausse
dev/lab/down.sh                     # arrêter (depuis n'importe quel environnement)
dev/php/php dev/lab/seed-documents.php   # créer les documents de test (lab vide)
```

QontoSync est copié dans le lab, pas lié : relancez `dev/lab/up.sh` après chaque modification du code.

Un lab neuf n'a aucune facture. `dev/lab/seed-documents.php` crée les documents qui servent à essayer la fenêtre de rapprochement avancé : les tiers TIERS TEST ALPHA et TIERS TEST BETA, 11 factures et avoirs clients et 11 factures et avoirs fournisseurs, datés du 1er octobre 2026 et validés. Il ne fait rien si le lab contient déjà une facture.

`up.sh` lance aussi un petit surveillant (`dev/lab/lib/watch.sh`, journal `dev/lab/var/log/watch.log`) qui arrête le lab quand `dev/lab/down.sh` le lui demande, ou après `LAB_IDLE_TIMEOUT` secondes sans requête web (14400 par défaut, soit 4 heures ; `0` désactive). Ainsi `down.sh` arrête le lab depuis n'importe quel environnement, par exemple un terminal normal et celui de VS Code installé en Flatpak, dont les identifiants de processus sont séparés mais qui partagent fichiers et ports. `down.sh` n'affiche « Lab arrêté » que si les ports sont réellement fermés ; sinon il échoue et donne les commandes à lancer dans un terminal de la machine hôte (`ss -ltnp | grep -E ':(8091|33306|8092|8093)'`, puis `kill <pid>`). Lancer `up.sh` sur un lab déjà actif ailleurs ne démarre rien en double.

### Navigateur headless

`dev/lab/browse.sh` ouvre une page du lab dans un Chromium sans interface, connecté en `admin`, et en fait une capture d'écran dans `dev/lab/var/screenshots/`. Il signale aussi les erreurs JavaScript, les requêtes en échec et les nouvelles erreurs PHP. Des actions peuvent être enchaînées : cliquer, remplir un champ, choisir une option, attendre un élément, exécuter du JavaScript. `dev/setup/fetch-tools.sh browser` l'installe dans `dev/tools/` : Chrome for Testing, un Python autonome et Playwright.

```bash
dev/lab/browse.sh custom/qontosync/reconciliation.php
dev/lab/browse.sh custom/qontosync/reconciliation.php --select '#month=11' --click 'input[value=Rechercher]' --full
dev/lab/browse.sh --help            # toutes les options et actions
```

Le navigateur n'installe rien sur le système : ni root, ni paquet. Il apporte ce qu'il lui faut :

- **Python** : un CPython autonome de python-build-standalone, dans `dev/tools/python/`. Playwright tourne dans un environnement virtuel construit dessus : le navigateur fonctionne de la même façon que le système ait Python ou non, et une mise à jour du Python du système ne le casse pas.
- **Polices**, seulement quand le système n'en a aucune : les polices Liberation dans `dev/tools/fonts/`, aux mêmes métriques qu'Arial, Times New Roman et Courier New. Sans aucune police, Chromium ne dessine pas le texte sur les captures.

Contrairement à PHP et Biome, qui sont des binaires statiques, Chromium utilise quand même ce que le système fournit :

- **Bibliothèque C** : glibc 2.28 ou plus récente. Les distributions musl comme Alpine ne sont pas prises en charge.
- **Bibliothèques partagées** que Chromium n'embarque pas : NSS/NSPR, GLib, ATK et AT-SPI, D-Bus, X11/xcb (`libX11`, `libxcb`, `libXcomposite`, `libXdamage`, `libXext`, `libXfixes`, `libXrandr`), `libxkbcommon`, `libgbm`, `libdrm`, ALSA (`libasound`), `libudev` et `expat`. Aucun écran ni serveur X n'est nécessaire, seulement les bibliothèques. Une installation de bureau les a déjà. Il en manque en général sur les serveurs minimaux, les conteneurs et les images de CI.
- **Commandes** : `tar` et `gzip`, pour extraire les archives.
- **Architecture** : x86_64 ou ARM64. ARM64 n'est pas testé, et le lab lui-même demande x86_64.
- **Espace disque** : environ 580 Mo dans `dev/tools/` (Chromium 280 Mo, Python 115 Mo, Playwright et son Node intégré 185 Mo), pour environ 220 Mo téléchargés.

La bibliothèque C et les bibliothèques partagées ne peuvent pas être téléchargées de la même façon : elles font partie de la distribution, et des copies prises ailleurs devraient correspondre à sa glibc et apporter leurs propres dépendances. Le script indique plutôt lesquelles installer.

`dev/setup/fetch-tools.sh browser` vérifie tout cela à chaque lancement, même quand le navigateur est déjà installé :

- Il liste les bibliothèques manquantes, avec la commande `dnf` qui les installe sur Fedora.
- Il installe les polices Liberation quand le système n'a aucune police.
- Il démarre Chromium une fois sur une page de test.

Quand tout est installé avec `dev/setup/fetch-tools.sh` sans nommer d'outil, un prérequis manquant fait seulement sauter le navigateur : les autres outils sont quand même installés. Sur Fedora Silverblue et les autres variantes atomiques, ajoutez les bibliothèques manquantes dans une toolbox.

Chromium tourne sans son bac à sable (`--no-sandbox`, le réglage par défaut de Playwright). Le bac à sable demande des espaces de noms utilisateur non privilégiés, souvent indisponibles, par exemple dans Flatpak ou sous AppArmor avec Ubuntu 24.04 et suivantes. C'est sans risque pour les pages du lab local, mais n'utilisez pas ce navigateur pour visiter des sites non fiables.

## Fausse API Qonto

Par défaut, le lab dialogue avec une fausse API Qonto (`dev/qonto-mock/`), ce qui permet d'essayer le module sans compte Qonto. Elle est déjà configurée : identifiants, comptes bancaires, fournisseurs et fournisseur EInvoicing.

- **Données** : une fausse entreprise figée avec 3 comptes bancaires, des transactions de tous types, des relevés PDF mensuels, des justificatifs et des e-factures fournisseurs (UBL et Factur-X).
- **Modes** : production et sandbox, avec les mêmes faux identifiants. La sandbox demande en plus son jeton et n'a pas de facturation électronique, comme chez Qonto.
- **Comportement** : conforme à la documentation de l'API Qonto, y compris la pagination, les filtres et les réponses d'erreur.
- **Accès** : Dolibarr passe par son réglage de proxy HTTPS, le code du module reste donc inchangé.
- **Scénarios d'erreur** : des routes font échouer les prochains appels, par exemple pour reproduire une panne de Qonto.
- **Utilisation seule** : `dev/qonto-mock/serve.sh start` la sert hors du lab, pour essayer des appels d'API avec `curl`.

## Version

`dev/packager.sh` construit `dev/module_qontosync-x.y.zip` à partir du commit courant (`git archive HEAD`) ; le dossier de travail doit être propre. Les fichiers de développement (`dev/`, `docs/`, `.agents/`, `.claude/`, `AGENTS.md`, `VERSION`) sont exclus du zip.

Le fichier `VERSION` à la racine contient la dernière version **publiée** : les instances installées le lisent sur la branche `main` pour signaler les mises à jour. Ce n'est pas la version en cours de développement (`$this->version` dans le descripteur du module). Publiez dans cet ordre :

1. Construisez le zip avec `dev/packager.sh`.
2. Taguez le commit `x.y`, poussez le tag et publiez la version avec son zip.
3. Ensuite seulement, mettez `x.y` dans `VERSION` et poussez-le sur `main`.

`dev/packager.sh` refuse de construire le zip si `VERSION` désigne une version sans tag git.

## Documentation

Cette documentation se trouve dans `docs/`, en anglais, avec la traduction française dans `docs/fr/` sous les mêmes noms de fichiers. Mettez à jour les deux langues dans la même modification.

Le détail de chaque outil est dans [`.agents/skills/qontosync/SKILL.md`](../../.agents/skills/qontosync/SKILL.md) (en anglais).
