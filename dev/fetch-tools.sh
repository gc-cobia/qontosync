#!/bin/bash
# Télécharge Composer, PHPUnit et PHPStan (archives phar) dans dev/tools/, pour les exécuter avec le
# binaire PHP local de dev/php/ (voir dev/fetch-php.sh). Rien n'est committé (dev/tools/ est dans
# .gitignore) ni livré dans l'archive de release (dev/ est exclu par dev/packager.sh).
#
# Usage :
#   dev/fetch-tools.sh            installe ou met à jour les outils dont la version a changé
#   dev/fetch-tools.sh --force    réinstalle tous les outils même si la version est déjà présente
#
# Exécution, par exemple :
#   dev/php/php dev/tools/phpstan.phar analyse ...
#   dev/php/php dev/tools/phpunit.phar
#   dev/php/php dev/tools/composer.phar --version
#
# Intégrité :
#   - Composer : le SHA256 publié par getcomposer.org est vérifié.
#   - PHPUnit et PHPStan : aucune somme de contrôle n'est publiée sur le canal de téléchargement. Le SHA256
#     est enregistré dans dev/tools/<outil>.sha256 pour être comparé plus tard. PHPStan publie aussi une
#     signature GPG (phpstan.phar.asc) que ce script ne vérifie pas.
set -euo pipefail

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd -P)"
PHP="$SCRIPT_DIR/php/php"
TOOLS_DIR="$SCRIPT_DIR/tools"

FORCE=0
while [ $# -gt 0 ]; do
    case "$1" in
        --force)   FORCE=1; shift ;;
        -h|--help) sed -n '2,13p' "${BASH_SOURCE[0]}"; exit 0 ;;
        *) echo "❌ Option inconnue : $1"; exit 1 ;;
    esac
done

# 1. Prérequis
for cmd in curl sha256sum python3; do
    if ! command -v "$cmd" >/dev/null 2>&1; then
        echo "❌ Erreur : La commande '$cmd' est introuvable."
        exit 1
    fi
done
if [ ! -x "$PHP" ]; then
    echo "❌ Erreur : $PHP introuvable. Lancez d'abord dev/fetch-php.sh."
    exit 1
fi

TMP_DIR="$(mktemp -d -t fetch-tools.XXXXXX)"
trap 'rm -rf "$TMP_DIR"' EXIT

# 2. Installation d'un outil.
#    $1 : nom (composer, phpunit ou phpstan)
#    $2 : URL de l'archive phar
#    $3 : URL du fichier SHA256 publié par l'éditeur, ou vide
fetch_tool() {
    local name="$1" url="$2" sha_url="$3"
    local phar="$TMP_DIR/$name.phar"

    echo "⬇️  $name : téléchargement depuis $url"
    curl -fsSL -o "$phar" "$url"

    local actual_sha
    actual_sha="$(sha256sum "$phar" | awk '{print $1}')"
    if [ -n "$sha_url" ]; then
        local expected_sha
        expected_sha="$(curl -fsSL "$sha_url" | awk '{print $1}')"
        if [ "$actual_sha" != "$expected_sha" ]; then
            echo "❌ Erreur : le SHA256 de $name ne correspond pas à celui publié ($expected_sha). Archive rejetée."
            exit 1
        fi
        echo "   SHA256 vérifié contre la valeur publiée par l'éditeur."
    fi

    # Version lue dans le binaire lui-même (première occurrence X.Y.Z de la sortie de --version)
    local version
    version="$("$PHP" "$phar" --version 2>/dev/null | grep -oE '[0-9]+\.[0-9]+\.[0-9]+' | head -1 || true)"
    if [ -z "$version" ]; then
        echo "❌ Erreur : impossible de lire la version de $name avec $PHP."
        exit 1
    fi

    if [ "$FORCE" -eq 0 ] && [ -f "$TOOLS_DIR/$name.phar" ] && [ "$(cat "$TOOLS_DIR/$name.version" 2>/dev/null || true)" = "$version" ]; then
        echo "✅ $name $version est déjà installé (utilisez --force pour le réinstaller)."
        return 0
    fi

    mkdir -p "$TOOLS_DIR"
    mv -f "$phar" "$TOOLS_DIR/$name.phar"
    echo "$version" > "$TOOLS_DIR/$name.version"
    echo "$actual_sha  $name.phar" > "$TOOLS_DIR/$name.sha256"
    echo "🎉 $name $version installé : $TOOLS_DIR/$name.phar (SHA256 $actual_sha)"
}

# 3. Composer : dernière version stable indiquée par getcomposer.org, avec son SHA256 publié
COMPOSER_PATH="$(curl -fsSL https://getcomposer.org/versions | python3 -c '
import json, sys
print(json.load(sys.stdin)["stable"][0]["path"])
')"
fetch_tool composer "https://getcomposer.org$COMPOSER_PATH" "https://getcomposer.org$COMPOSER_PATH.sha256sum"

# 4. PHPUnit : l'URL stable redirige vers l'archive versionnée ; pas de somme de contrôle publiée
fetch_tool phpunit "https://phar.phpunit.de/phpunit.phar" ""

# 5. PHPStan : dernière release GitHub ; pas de somme de contrôle publiée (signature GPG seulement)
fetch_tool phpstan "https://github.com/phpstan/phpstan/releases/latest/download/phpstan.phar" ""
