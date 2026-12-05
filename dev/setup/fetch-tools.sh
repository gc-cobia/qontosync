#!/bin/bash
# Télécharge les outils d'analyse dans dev/tools/ :
#   - PHPStan (archive phar), exécuté avec le PHP local de dev/php/ (voir dev/setup/fetch-php.sh) ;
#   - Biome (binaire statique Linux, sans Node), pour le JavaScript et le CSS ;
#   - MariaDB (archive « bintar » officielle, x86_64 uniquement), serveur de base de données du lab de test
#     (dev/lab/). Seuls le serveur, les clients et share/ sont gardés, binaires strippés si `strip` existe
#     (environ 50 Mo au lieu de 1,5 Go). Le téléchargement fait environ 435 Mo.
# Rien n'est committé (dev/tools/ est dans .gitignore) ni livré dans l'archive de release (dev/ est exclu par
# dev/packager.sh).
#
# Usage :
#   dev/setup/fetch-tools.sh                  installe les outils absents ou différents des versions figées ci-dessous
#   dev/setup/fetch-tools.sh phpstan biome    n'installe que les outils nommés (phpstan, biome, mariadb)
#   dev/setup/fetch-tools.sh --force          réinstalle même si la bonne version est déjà présente
#
# Lancement des analyses : dev/checks/phpstan.sh et dev/checks/biome.sh ; lab : dev/lab/up.sh
#
# Versions figées : le même script installe toujours les mêmes fichiers, vérifiés par leur SHA256 avant toute
# exécution. Pour passer à une nouvelle version :
#   - PHPStan : télécharger https://github.com/phpstan/phpstan/releases/download/<VERSION>/phpstan.phar et .asc,
#     vérifier la signature (gpg --verify phpstan.phar.asc phpstan.phar) : clé « PHPStan Bot » d'empreinte
#     CA7C2C7A30C8E8E1274A847651C67305FFC2E5C0 (https://keys.openpgp.org/vks/v1/by-fingerprint/<EMPREINTE>), la même
#     depuis 2023 ; une autre clé est à refuser sans confirmation. Contrôler aussi le SHA256 avec le champ « digest »
#     de l'API GitHub, puis
#     reporter la version et le sha256sum ci-dessous, relancer dev/checks/phpstan.sh (et régénérer la baseline si besoin) ;
#   - Biome : reporter la version et, pour chaque architecture, l'empreinte sha256 affichée par GitHub pour les
#     fichiers biome-linux-x64-musl et biome-linux-arm64-musl de la release (aussi donnée par l'API GitHub,
#     champ « digest » des assets), mettre à jour l'URL du « $schema » de dev/checks/biome.jsonc, relancer dev/checks/biome.sh ;
#   - MariaDB : prendre une version LTS sur https://mariadb.org/download/ ; le sha256 de l'archive
#     mariadb-<VERSION>-linux-systemd-x86_64.tar.gz est publié par https://downloads.mariadb.org/rest-api/mariadb/<VERSION>/
#     (champ « sha256sum »). Supprimer dev/lab/var/ ensuite si la nouvelle version ne relit pas l'ancienne base.
set -euo pipefail

PHPSTAN_VERSION="2.4.0"
PHPSTAN_SHA256="1c11abdb3f030d51decea6c533be6d1f7145c672a06bb1213e466857c2a57b76"

BIOME_VERSION="2.6.10"
BIOME_SHA256_X64="560c8abd9d0d3de7f38ec43dc22e34fce94201ff8fc8bde4ba62d6d599afee1c"
BIOME_SHA256_ARM64="a68bcddffa701c1ef6f2fb745aff09b4c9a6dfd2147aff22ed0e702c8bf1fedf"

MARIADB_VERSION="12.3.4"
MARIADB_SHA256_X64="26868ab54e3fffa822ffe433537e9c6dde0bdaa45f45a83ef43bd72e29b58baa"

# Ce script est dans dev/setup/ ; les outils sont installés dans dev/tools/
DEV_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd -P)"
TOOLS_DIR="$DEV_DIR/tools"

FORCE=0
WANT_PHPSTAN=0; WANT_BIOME=0; WANT_MARIADB=0
while [ $# -gt 0 ]; do
    case "$1" in
        --force)   FORCE=1; shift ;;
        -h|--help) sed -n '2,16p' "${BASH_SOURCE[0]}"; exit 0 ;;
        phpstan)   WANT_PHPSTAN=1; shift ;;
        biome)     WANT_BIOME=1; shift ;;
        mariadb)   WANT_MARIADB=1; shift ;;
        *) echo "❌ Option ou outil inconnu : $1 (outils : phpstan, biome, mariadb)"; exit 1 ;;
    esac
done
# Aucun outil nommé : tous
ALL_TOOLS=0
if [ $((WANT_PHPSTAN + WANT_BIOME + WANT_MARIADB)) -eq 0 ]; then
    ALL_TOOLS=1; WANT_PHPSTAN=1; WANT_BIOME=1; WANT_MARIADB=1
fi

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
MARIADB_SHA256=""   # MariaDB ne publie pas d'archive bintar arm64
case "$(uname -m)" in
    x86_64)  BIOME_ASSET="biome-linux-x64-musl";   BIOME_SHA256="$BIOME_SHA256_X64"
             MARIADB_ASSET="mariadb-$MARIADB_VERSION-linux-systemd-x86_64"; MARIADB_SHA256="$MARIADB_SHA256_X64" ;;
    aarch64) BIOME_ASSET="biome-linux-arm64-musl"; BIOME_SHA256="$BIOME_SHA256_ARM64" ;;
    *) echo "❌ Erreur : architecture non prise en charge : $(uname -m)"; exit 1 ;;
esac

TMP_DIR="$(mktemp -d -t fetch-tools.XXXXXX)"
MARIADB_TMP=""
trap 'rm -rf "$TMP_DIR" ${MARIADB_TMP:+"$MARIADB_TMP"}' EXIT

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

# 3. MariaDB : archive vérifiée puis réduite à ce qu'utilise le lab, installée dans dev/tools/mariadb/.
#    Le SHA256 de l'archive est noté dans dev/tools/mariadb/ARCHIVE_SHA256 pour savoir si l'installation est à jour
#    (les binaires strippés n'ont plus l'empreinte d'origine).
install_mariadb() {
    local label="MariaDB $MARIADB_VERSION" target="$TOOLS_DIR/mariadb"

    if [ -z "$MARIADB_SHA256" ]; then
        if [ "$ALL_TOOLS" -eq 1 ]; then
            echo "ℹ️  MariaDB ignoré : pas d'archive Linux publiée pour l'architecture $(uname -m) (le lab n'est pas disponible)."
            return 0
        fi
        echo "❌ Erreur : MariaDB ne publie pas d'archive Linux pour l'architecture $(uname -m)."
        exit 1
    fi
    if [ "$FORCE" -eq 0 ] && [ -f "$target/ARCHIVE_SHA256" ] \
        && [ "$(cat "$target/ARCHIVE_SHA256")" = "$MARIADB_SHA256" ]; then
        echo "✅ $label est déjà installé : $target"
        return 0
    fi

    # Dossier temporaire sur le même disque que dev/tools/ : l'archive est trop grosse pour un /tmp en mémoire,
    # et le remplacement final reste un simple renommage.
    mkdir -p "$TOOLS_DIR"
    MARIADB_TMP="$(mktemp -d "$TOOLS_DIR/.mariadb-download.XXXXXX")"
    local archive="$MARIADB_TMP/$MARIADB_ASSET.tar.gz" staging="$MARIADB_TMP/mariadb"

    echo "⬇️  Téléchargement de $label (environ 435 Mo)..."
    curl -fL --progress-bar -o "$archive" \
        "https://downloads.mariadb.org/rest-api/mariadb/$MARIADB_VERSION/$MARIADB_ASSET.tar.gz"

    local actual_sha256
    actual_sha256="$(sha256sum "$archive" | awk '{print $1}')"
    if [ "$actual_sha256" != "$MARIADB_SHA256" ]; then
        echo "❌ Erreur : SHA256 inattendu pour $label ($actual_sha256, attendu $MARIADB_SHA256). Fichier rejeté."
        exit 1
    fi

    # Extraction partielle : serveur, clients, script d'initialisation, fichiers SQL et messages d'erreur, licence
    echo "📦 Extraction des fichiers utiles..."
    mkdir -p "$staging"
    tar -xzf "$archive" -C "$staging" --strip-components=1 --wildcards \
        "$MARIADB_ASSET/COPYING" \
        "$MARIADB_ASSET/bin/mariadbd" \
        "$MARIADB_ASSET/bin/mariadb" \
        "$MARIADB_ASSET/bin/mariadb-admin" \
        "$MARIADB_ASSET/bin/mariadb-dump" \
        "$MARIADB_ASSET/bin/my_print_defaults" \
        "$MARIADB_ASSET/bin/resolveip" \
        "$MARIADB_ASSET/scripts/mariadb-install-db" \
        "$MARIADB_ASSET/share/*"
    rm -f "$archive"

    # Les binaires sont livrés avec leurs symboles de débogage (mariadbd : 472 Mo, 35 Mo strippé)
    if command -v strip >/dev/null 2>&1; then
        strip "$staging"/bin/*
    else
        echo "ℹ️  'strip' introuvable : binaires gardés tels quels (environ 600 Mo au lieu de 50 Mo)."
    fi

    echo "$MARIADB_SHA256" > "$staging/ARCHIVE_SHA256"
    echo "$MARIADB_VERSION" > "$staging/VERSION"
    rm -rf "$target"
    mv "$staging" "$target"
    echo "🎉 $label installé : $target"
}

if [ "$WANT_PHPSTAN" -eq 1 ]; then
    install_pinned "PHPStan $PHPSTAN_VERSION" \
        "https://github.com/phpstan/phpstan/releases/download/$PHPSTAN_VERSION/phpstan.phar" \
        "$PHPSTAN_SHA256" phpstan.phar
fi

# Le nom de la release Biome contient « @biomejs/biome@ », encodé dans l'URL
if [ "$WANT_BIOME" -eq 1 ]; then
    install_pinned "Biome $BIOME_VERSION" \
        "https://github.com/biomejs/biome/releases/download/%40biomejs%2Fbiome%40$BIOME_VERSION/$BIOME_ASSET" \
        "$BIOME_SHA256" biome
fi

if [ "$WANT_MARIADB" -eq 1 ]; then
    install_mariadb
fi
