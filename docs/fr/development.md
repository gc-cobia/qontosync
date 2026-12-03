# Environnement de développement

[Documentation](index.md) · [English](../development.md)

Le dépôt fournit son propre outillage de développement dans `dev/` : ni PHP système, ni base de données, ni Node, ni conteneur ne sont nécessaires, et rien n'est installé sur le système. Tout cet outillage est exclu du zip de version. Prérequis : Linux, `bash`, `python3` et `curl`. Le lab de test demande en plus une machine x86_64, car MariaDB ne publie pas d'archive Linux ARM64.

## Installation

Depuis la racine du dépôt :

```bash
dev/setup/fetch-php.sh              # PHP CLI statique dans dev/php/
dev/setup/fetch-tools.sh            # PHPStan, Biome et MariaDB dans dev/tools/ (SHA256 vérifié)
python3 dev/setup/sync-refs.py      # références locales : doc de l'API Qonto, dernières versions de Dolibarr et EInvoicing
```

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
dev/lab/down.sh                     # arrêter
```

QontoSync est copié dans le lab, pas lié : relancez `dev/lab/up.sh` après chaque modification du code.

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
