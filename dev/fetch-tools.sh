#!/bin/bash
# Télécharge PHPStan (archive phar) dans dev/tools/, pour l'exécuter avec le binaire PHP local de dev/php/
# (voir dev/fetch-php.sh). Rien n'est committé (dev/tools/ est dans .gitignore) ni livré dans l'archive de
# release (dev/ est exclu par dev/packager.sh).
#
# Usage :
#   dev/fetch-tools.sh            installe PHPStan s'il est absent ou différent de la version figée ci-dessous
#   dev/fetch-tools.sh --force    réinstalle même si la bonne version est déjà présente
#
# Lancement de l'analyse (depuis la racine du dépôt) :
#   dev/php/php dev/tools/phpstan.phar analyse -c dev/phpstan.neon
#
# Version figée : le même script installe toujours le même fichier, vérifié par son SHA256 avant toute
# exécution. Pour passer à une nouvelle version :
#   1. télécharger https://github.com/phpstan/phpstan/releases/download/<VERSION>/phpstan.phar et .asc ;
#   2. vérifier la signature : gpg --verify phpstan.phar.asc phpstan.phar (clé de PHPStan, voir son README) ;
#   3. reporter la version et le résultat de sha256sum phpstan.phar ci-dessous ;
#   4. relancer l'analyse et régénérer dev/phpstan-baseline.neon si besoin (voir dev/phpstan.neon).
set -euo pipefail

PHPSTAN_VERSION="2.3.7"
PHPSTAN_SHA256="87fa9aa451bb9b61d7c65d40ec7d14d5bab67e3ad74ce75a09b3140d6f22631a"
PHPSTAN_URL="https://github.com/phpstan/phpstan/releases/download/$PHPSTAN_VERSION/phpstan.phar"

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd -P)"
TOOLS_DIR="$SCRIPT_DIR/tools"
TARGET="$TOOLS_DIR/phpstan.phar"

FORCE=0
while [ $# -gt 0 ]; do
    case "$1" in
        --force)   FORCE=1; shift ;;
        -h|--help) sed -n '2,18p' "${BASH_SOURCE[0]}"; exit 0 ;;
        *) echo "❌ Option inconnue : $1"; exit 1 ;;
    esac
done

# 1. Prérequis
for cmd in curl sha256sum; do
    if ! command -v "$cmd" >/dev/null 2>&1; then
        echo "❌ Erreur : La commande '$cmd' est introuvable."
        exit 1
    fi
done

# 2. Déjà installé ? Le fichier présent est comparé au SHA256 figé, sans téléchargement.
if [ "$FORCE" -eq 0 ] && [ -f "$TARGET" ] \
    && [ "$(sha256sum "$TARGET" | awk '{print $1}')" = "$PHPSTAN_SHA256" ]; then
    echo "✅ PHPStan $PHPSTAN_VERSION est déjà installé : $TARGET (utilisez --force pour le réinstaller)."
    exit 0
fi

# 3. Téléchargement dans un dossier temporaire, nettoyé automatiquement
TMP_DIR="$(mktemp -d -t fetch-tools.XXXXXX)"
trap 'rm -rf "$TMP_DIR"' EXIT

echo "⬇️  Téléchargement de PHPStan $PHPSTAN_VERSION..."
curl -fsSL -o "$TMP_DIR/phpstan.phar" "$PHPSTAN_URL"

# 4. Vérification du SHA256 avant toute exécution du fichier
ACTUAL_SHA256="$(sha256sum "$TMP_DIR/phpstan.phar" | awk '{print $1}')"
if [ "$ACTUAL_SHA256" != "$PHPSTAN_SHA256" ]; then
    echo "❌ Erreur : SHA256 inattendu ($ACTUAL_SHA256, attendu $PHPSTAN_SHA256). Archive rejetée."
    exit 1
fi

# 5. Installation (remplacement atomique du fichier précédent)
mkdir -p "$TOOLS_DIR"
mv -f "$TMP_DIR/phpstan.phar" "$TARGET"
echo "🎉 PHPStan $PHPSTAN_VERSION installé : $TARGET"
