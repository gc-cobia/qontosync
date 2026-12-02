#!/bin/bash
# Télécharge les outils d'analyse dans dev/tools/ :
#   - PHPStan (archive phar), exécuté avec le PHP local de dev/php/ (voir dev/setup/fetch-php.sh) ;
#   - Biome (binaire statique Linux, sans Node), pour le JavaScript et le CSS.
# Rien n'est committé (dev/tools/ est dans .gitignore) ni livré dans l'archive de release (dev/ est exclu par
# dev/packager.sh).
#
# Usage :
#   dev/setup/fetch-tools.sh            installe les outils absents ou différents des versions figées ci-dessous
#   dev/setup/fetch-tools.sh --force    réinstalle même si la bonne version est déjà présente
#
# Lancement des analyses : dev/checks/phpstan.sh et dev/checks/biome.sh
#
# Versions figées : le même script installe toujours les mêmes fichiers, vérifiés par leur SHA256 avant toute
# exécution. Pour passer à une nouvelle version :
#   - PHPStan : télécharger https://github.com/phpstan/phpstan/releases/download/<VERSION>/phpstan.phar et .asc,
#     vérifier la signature (gpg --verify phpstan.phar.asc phpstan.phar, clé de PHPStan, voir son README),
#     reporter la version et le sha256sum ci-dessous, relancer dev/checks/phpstan.sh (et régénérer la baseline si besoin) ;
#   - Biome : reporter la version et, pour chaque architecture, l'empreinte sha256 affichée par GitHub pour les
#     fichiers biome-linux-x64-musl et biome-linux-arm64-musl de la release (aussi donnée par l'API GitHub,
#     champ « digest » des assets), mettre à jour l'URL du « $schema » de dev/checks/biome.jsonc, relancer dev/checks/biome.sh.
set -euo pipefail

PHPSTAN_VERSION="2.3.7"
PHPSTAN_SHA256="87fa9aa451bb9b61d7c65d40ec7d14d5bab67e3ad74ce75a09b3140d6f22631a"

BIOME_VERSION="2.6.9"
BIOME_SHA256_X64="b39d1fcf5972f7975edec75ca378be0c8241200292ae05c8b6aeec638354f4fb"
BIOME_SHA256_ARM64="50dad6aea034a9551e5fba75137911c143a78e6beae108e48a6b2dc5a282db97"

# Ce script est dans dev/setup/ ; les outils sont installés dans dev/tools/
DEV_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd -P)"
TOOLS_DIR="$DEV_DIR/tools"

FORCE=0
while [ $# -gt 0 ]; do
    case "$1" in
        --force)   FORCE=1; shift ;;
        -h|--help) sed -n '2,21p' "${BASH_SOURCE[0]}"; exit 0 ;;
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

if [ "$(uname -s)" != "Linux" ]; then
    echo "❌ Erreur : ce script ne prend en charge que Linux."
    exit 1
fi
case "$(uname -m)" in
    x86_64)  BIOME_ASSET="biome-linux-x64-musl";   BIOME_SHA256="$BIOME_SHA256_X64" ;;
    aarch64) BIOME_ASSET="biome-linux-arm64-musl"; BIOME_SHA256="$BIOME_SHA256_ARM64" ;;
    *) echo "❌ Erreur : architecture non prise en charge : $(uname -m)"; exit 1 ;;
esac

TMP_DIR="$(mktemp -d -t fetch-tools.XXXXXX)"
trap 'rm -rf "$TMP_DIR"' EXIT

# 2. Installation d'un outil à version figée
#    $1 : libellé (ex. « PHPStan 2.3.7 »)   $2 : URL   $3 : SHA256 attendu   $4 : nom du fichier dans dev/tools/
install_pinned() {
    local label="$1" url="$2" expected_sha256="$3" name="$4"
    local target="$TOOLS_DIR/$name" downloaded="$TMP_DIR/$name"

    # Déjà installé ? Le fichier présent est comparé au SHA256 figé, sans téléchargement.
    if [ "$FORCE" -eq 0 ] && [ -f "$target" ] \
        && [ "$(sha256sum "$target" | awk '{print $1}')" = "$expected_sha256" ]; then
        echo "✅ $label est déjà installé : $target"
        return 0
    fi

    echo "⬇️  Téléchargement de $label..."
    curl -fsSL -o "$downloaded" "$url"

    # Vérification du SHA256 avant toute exécution du fichier
    local actual_sha256
    actual_sha256="$(sha256sum "$downloaded" | awk '{print $1}')"
    if [ "$actual_sha256" != "$expected_sha256" ]; then
        echo "❌ Erreur : SHA256 inattendu pour $label ($actual_sha256, attendu $expected_sha256). Fichier rejeté."
        exit 1
    fi

    # Installation (remplacement atomique du fichier précédent)
    mkdir -p "$TOOLS_DIR"
    chmod +x "$downloaded"
    mv -f "$downloaded" "$target"
    echo "🎉 $label installé : $target"
}

install_pinned "PHPStan $PHPSTAN_VERSION" \
    "https://github.com/phpstan/phpstan/releases/download/$PHPSTAN_VERSION/phpstan.phar" \
    "$PHPSTAN_SHA256" phpstan.phar

# Le nom de la release Biome contient « @biomejs/biome@ », encodé dans l'URL
install_pinned "Biome $BIOME_VERSION" \
    "https://github.com/biomejs/biome/releases/download/%40biomejs%2Fbiome%40$BIOME_VERSION/$BIOME_ASSET" \
    "$BIOME_SHA256" biome
