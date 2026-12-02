#!/bin/bash
# Télécharge le binaire PHP CLI statique (static-php-cli) dans dev/php/ pour les contrôles locaux
# (php -l, PHPStan). Le binaire n'est jamais committé (dev/php/ est dans .gitignore) ni livré dans
# l'archive de release (dev/ est exclu par dev/packager.sh).
#
# Usage :
#   dev/setup/fetch-php.sh                      installe la dernière version CLI disponible sur le miroir
#   dev/setup/fetch-php.sh --version 8.2.30    installe une version précise (ex. pour tester le minimum 8.2)
#   dev/setup/fetch-php.sh --sha256 HASH       vérifie l'archive contre un SHA256 obtenu par ailleurs
#   dev/setup/fetch-php.sh --force             réinstalle même si la version demandée est déjà présente
#
# Le miroir ne publie pas de somme de contrôle : sans --sha256, l'intégrité repose sur HTTPS et le
# SHA256 de l'archive est enregistré dans dev/php/SHA256SUMS pour pouvoir être comparé plus tard.
set -euo pipefail

MIRROR="https://dl.static-php.dev/static-php-cli/bulk"
# Ce script est dans dev/setup/ ; le binaire est installé dans dev/php/
DEV_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd -P)"
INSTALL_DIR="$DEV_DIR/php"

REQUESTED_VERSION=""
EXPECTED_SHA256=""
FORCE=0
while [ $# -gt 0 ]; do
    case "$1" in
        --version) REQUESTED_VERSION="${2:?--version exige une valeur}"; shift 2 ;;
        --sha256)  EXPECTED_SHA256="${2:?--sha256 exige une valeur}"; shift 2 ;;
        --force)   FORCE=1; shift ;;
        -h|--help) sed -n '2,12p' "${BASH_SOURCE[0]}"; exit 0 ;;
        *) echo "❌ Option inconnue : $1"; exit 1 ;;
    esac
done

# 1. Prérequis
for cmd in curl tar sha256sum python3; do
    if ! command -v "$cmd" >/dev/null 2>&1; then
        echo "❌ Erreur : La commande '$cmd' est introuvable."
        exit 1
    fi
done

if [ "$(uname -s)" != "Linux" ]; then
    echo "❌ Erreur : ce script ne prend en charge que Linux (le miroir propose aussi macOS, à adapter)."
    exit 1
fi

case "$(uname -m)" in
    x86_64|aarch64) ARCH="$(uname -m)" ;;
    *) echo "❌ Erreur : architecture non prise en charge : $(uname -m)"; exit 1 ;;
esac

# 2. Détermination de la version : la plus élevée parmi les archives CLI Linux du miroir, sauf --version
if [ -z "$REQUESTED_VERSION" ]; then
    echo "🔎 Recherche de la dernière version PHP CLI disponible sur le miroir..."
    REQUESTED_VERSION="$(curl -fsSL "$MIRROR/?format=json" | python3 -c '
import json, re, sys
arch = sys.argv[1]
pattern = re.compile(r"^php-(\d+)\.(\d+)\.(\d+)-cli-linux-" + re.escape(arch) + r"\.tar\.gz$")
versions = []
for item in json.load(sys.stdin):
    match = pattern.match(item.get("name", ""))
    if match:
        versions.append(tuple(int(part) for part in match.groups()))
if not versions:
    sys.exit("aucune archive trouvée")
print(".".join(str(part) for part in max(versions)))
' "$ARCH")"
fi

if ! [[ "$REQUESTED_VERSION" =~ ^[0-9]+\.[0-9]+\.[0-9]+$ ]]; then
    echo "❌ Erreur : version invalide : $REQUESTED_VERSION (attendu : X.Y.Z)"
    exit 1
fi

# 3. Déjà installé ?
if [ "$FORCE" -eq 0 ] && [ -x "$INSTALL_DIR/php" ] && [ "$(cat "$INSTALL_DIR/VERSION" 2>/dev/null || true)" = "$REQUESTED_VERSION" ]; then
    echo "✅ PHP $REQUESTED_VERSION est déjà installé dans $INSTALL_DIR/php (utilisez --force pour le réinstaller)."
    exit 0
fi

# 4. Téléchargement dans un dossier temporaire isolé, nettoyé automatiquement
ARCHIVE_NAME="php-$REQUESTED_VERSION-cli-linux-$ARCH.tar.gz"
TMP_DIR="$(mktemp -d -t fetch-php.XXXXXX)"
trap 'rm -rf "$TMP_DIR"' EXIT
mkdir "$TMP_DIR/extract"

echo "⬇️  Téléchargement de $ARCHIVE_NAME..."
curl -fsSL -o "$TMP_DIR/$ARCHIVE_NAME" "$MIRROR/$ARCHIVE_NAME"

ACTUAL_SHA256="$(sha256sum "$TMP_DIR/$ARCHIVE_NAME" | awk '{print $1}')"
echo "   SHA256 : $ACTUAL_SHA256"
if [ -n "$EXPECTED_SHA256" ] && [ "$ACTUAL_SHA256" != "$EXPECTED_SHA256" ]; then
    echo "❌ Erreur : le SHA256 ne correspond pas à la valeur attendue ($EXPECTED_SHA256). Archive rejetée."
    exit 1
fi

# 5. L'archive ne doit contenir que le binaire 'php' (pas de chemins relatifs ni d'autres fichiers)
if [ "$(tar -tzf "$TMP_DIR/$ARCHIVE_NAME")" != "php" ]; then
    echo "❌ Erreur : l'archive ne contient pas uniquement le binaire 'php' :"
    tar -tzf "$TMP_DIR/$ARCHIVE_NAME" | sed 's/^/    /'
    exit 1
fi
tar -xzf "$TMP_DIR/$ARCHIVE_NAME" -C "$TMP_DIR/extract" php
chmod +x "$TMP_DIR/extract/php"

# 6. Contrôles fonctionnels : version et extensions utilisées par le module
if ! "$TMP_DIR/extract/php" -v | head -1 | grep -q "^PHP $REQUESTED_VERSION "; then
    echo "❌ Erreur : le binaire ne se présente pas comme PHP $REQUESTED_VERSION."
    exit 1
fi
MODULES="$("$TMP_DIR/extract/php" -m)"
for ext in curl json mbstring openssl dom zip; do
    if ! grep -qix "$ext" <<<"$MODULES"; then
        echo "❌ Erreur : l'extension '$ext' est absente du binaire."
        exit 1
    fi
done

# 7. Installation (remplacement atomique du binaire précédent)
mkdir -p "$INSTALL_DIR"
mv -f "$TMP_DIR/extract/php" "$INSTALL_DIR/php"
echo "$REQUESTED_VERSION" > "$INSTALL_DIR/VERSION"
echo "$ACTUAL_SHA256  $ARCHIVE_NAME" > "$INSTALL_DIR/SHA256SUMS"

echo "🎉 Installé : $INSTALL_DIR/php"
"$INSTALL_DIR/php" -v | head -1
