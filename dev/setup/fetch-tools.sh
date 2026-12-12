#!/bin/bash
# Télécharge les outils d'analyse dans dev/tools/ :
#   - PHPStan (archive phar), exécuté avec le PHP local de dev/php/ (voir dev/setup/fetch-php.sh) ;
#   - PHPUnit (archive phar), pour les tests unitaires de dev/tests/, exécuté avec le même PHP local ;
#   - Biome (binaire statique Linux, sans Node), pour le JavaScript et le CSS ;
#   - MariaDB (archive « bintar » officielle, x86_64 uniquement), serveur de base de données du lab de test
#     (dev/lab/). Seuls le serveur, les clients et share/ sont gardés, binaires strippés si `strip` existe
#     (environ 50 Mo au lieu de 1,5 Go). Le téléchargement fait environ 435 Mo ;
#   - navigateur headless (outil « browser »), pour afficher les pages du lab, en faire des captures et relever les
#     erreurs JavaScript (dev/lab/browse.sh) : chrome-headless-shell de Chrome for Testing (Chromium sans interface,
#     environ 130 Mo à télécharger), Python autonome de python-build-standalone (dev/tools/python/, environ 37 Mo,
#     indépendant du Python du système) et Playwright dans un environnement virtuel construit sur ce Python ;
#     polices Liberation (dev/tools/fonts/) seulement si le système n'a aucune police. Contrairement aux autres
#     outils, Chromium prend des bibliothèques sur le système : glibc 2.28+, NSS, GLib, X11/xcb, libgbm, ALSA...
#     (aucun écran nécessaire). Chaque lancement les vérifie, dit ce qui manque et démarre Chromium une fois ;
#     s'il manque quelque chose, l'outil est sauté si aucun outil n'est nommé, en erreur sinon.
# Rien n'est committé (dev/tools/ est dans .gitignore) ni livré dans l'archive de release (dev/ est exclu par
# dev/packager.sh).
#
# Usage :
#   dev/setup/fetch-tools.sh                  installe les outils absents ou différents des versions figées ci-dessous
#   dev/setup/fetch-tools.sh phpstan biome    n'installe que les outils nommés (phpstan, phpunit, biome, mariadb, browser)
#   dev/setup/fetch-tools.sh --force          réinstalle même si la bonne version est déjà présente
#   dev/setup/fetch-tools.sh --check-updates  cherche tout de suite des versions plus récentes des outils figés
#   dev/setup/fetch-tools.sh --no-update-check  ne cherche pas de nouvelles versions
#
# Nouvelles versions : au plus une fois tous les 7 jours (date dans dev/tools/.updates-checked), le script cherche
# si des versions plus récentes des outils figés ci-dessous sont publiées (dev/setup/tool-updates.py) et les
# signale. Il ne les installe pas : changer de version se fait à la main, selon la procédure ci-dessous.
#
# Lancement des analyses : dev/checks/phpstan.sh, dev/checks/tests.sh et dev/checks/biome.sh ; lab : dev/lab/up.sh ; navigateur : dev/lab/browse.sh
#
# Versions figées : le même script installe toujours les mêmes fichiers, vérifiés par leur SHA256 avant toute
# exécution. Pour passer à une nouvelle version :
#   - PHPStan : télécharger https://github.com/phpstan/phpstan/releases/download/<VERSION>/phpstan.phar et .asc,
#     vérifier la signature (gpg --verify phpstan.phar.asc phpstan.phar) : clé « PHPStan Bot » d'empreinte
#     CA7C2C7A30C8E8E1274A847651C67305FFC2E5C0 (https://keys.openpgp.org/vks/v1/by-fingerprint/<EMPREINTE>), la même
#     depuis 2023 ; une autre clé est à refuser sans confirmation. Contrôler aussi le SHA256 avec le champ « digest »
#     de l'API GitHub, puis
#     reporter la version et le sha256sum ci-dessous, relancer dev/checks/phpstan.sh (et régénérer la baseline si besoin) ;
#   - PHPUnit : télécharger https://phar.phpunit.de/phpunit-<VERSION>.phar et .asc, vérifier la signature
#     (gpg --verify phpunit-<VERSION>.phar.asc phpunit-<VERSION>.phar) : clé « Sebastian Bergmann » d'empreinte
#     D8406D0D82947747293778314AA394086372C20A (https://keys.openpgp.org/vks/v1/by-fingerprint/<EMPREINTE>) ; une
#     autre clé est à refuser sans confirmation. Vérifier que la nouvelle version tourne avec le PHP de dev/php/
#     (une version majeure de PHPUnit relève souvent le PHP minimum), mettre à jour l'URL du schéma de
#     dev/tests/phpunit.xml si la version majeure change, reporter la version et le sha256sum ci-dessous, relancer
#     dev/checks/tests.sh ;
#   - Biome : reporter la version et, pour chaque architecture, l'empreinte sha256 affichée par GitHub pour les
#     fichiers biome-linux-x64-musl et biome-linux-arm64-musl de la release (aussi donnée par l'API GitHub,
#     champ « digest » des assets), mettre à jour l'URL du « $schema » de dev/checks/biome.jsonc, relancer dev/checks/biome.sh ;
#   - MariaDB : prendre une version LTS sur https://mariadb.org/download/ ; le sha256 de l'archive
#     mariadb-<VERSION>-linux-systemd-x86_64.tar.gz est publié par https://downloads.mariadb.org/rest-api/mariadb/<VERSION>/
#     (champ « sha256sum »). Supprimer dev/lab/var/ ensuite si la nouvelle version ne relit pas l'ancienne base ;
#   - navigateur : changer de version de Playwright dans dev/setup/browser-requirements.txt (empreintes PyPI), puis
#     reporter ici la version de Chromium qu'il attend (playwright/driver/package/browsers.json dans la roue, entrée
#     « chromium-headless-shell ») et le sha256sum des archives chrome-headless-shell-linux64.zip et
#     chrome-headless-shell-linux-arm64.zip de https://storage.googleapis.com/chrome-for-testing-public/<VERSION>/
#     (Chrome for Testing ne publie pas d'empreinte : celle notée ici est celle du premier téléchargement, ce qui
#     garantit au moins de toujours réinstaller le même binaire) ;
#   - Python autonome : prendre la dernière publication de https://github.com/astral-sh/python-build-standalone/releases
#     et reporter la version, la date de publication (PYTHON_BUILD) et l'empreinte (champ « digest » de l'API GitHub)
#     des fichiers cpython-<VERSION>+<BUILD>-{x86_64,aarch64}-unknown-linux-gnu-install_only_stripped.tar.gz. En
#     changeant de version mineure (3.14 → 3.15), remplacer aussi les roues de greenlet dans browser-requirements.txt ;
#   - polices Liberation : l'archive liberation-fonts-ttf-<VERSION>.tar.gz est liée depuis les notes de publication
#     de https://github.com/liberationfonts/liberation-fonts/releases (URL propre à chaque version, sans empreinte
#     publiée : celle notée ici est celle du premier téléchargement).
set -euo pipefail

PHPSTAN_VERSION="2.4.0"
PHPSTAN_SHA256="1c11abdb3f030d51decea6c533be6d1f7145c672a06bb1213e466857c2a57b76"

PHPUNIT_VERSION="13.5.2"
PHPUNIT_SHA256="1e7392ca29b4e0caec0a8a7891947e671dd3620204e2b3f38056fdea846c93a8"

BIOME_VERSION="2.6.11"
BIOME_SHA256_X64="79a2aa4263eaea099f36d54718476eb419aea23baffc3b9bbcad157497c8a893"
BIOME_SHA256_ARM64="05e787e03ae6fab32f20da72cecfd46f9791ae5794358e7aafd2c3af8c21a770"

MARIADB_VERSION="12.3.4"
MARIADB_SHA256_X64="26868ab54e3fffa822ffe433537e9c6dde0bdaa45f45a83ef43bd72e29b58baa"

CHROME_VERSION="160.0.8195.19"
CHROME_SHA256_X64="0809928b7d89fff5fbb0f135afd93b950be8d4260631eda83f9ab7bda23e5e2b"
CHROME_SHA256_ARM64="ed459b696ed0f854e19facbd7f231b2282f1d707fe0c48d153e8ba4e872c846b"

PYTHON_VERSION="3.14.11"
PYTHON_BUILD="20261211"
PYTHON_SHA256_X64="aaa35bdf0d0e1319bebdeb87b480c990ad47aecf3d76ac20bcfcb4f482907aaa"
PYTHON_SHA256_ARM64="e3f52f9be7062b915c5c45d3d7f91dd757f3e28c9ad4e76d19f8fc75b0c8797e"

FONTS_VERSION="2.1.5"
FONTS_URL="https://github.com/liberationfonts/liberation-fonts/files/7261482/liberation-fonts-ttf-2.1.5.tar.gz"
FONTS_SHA256="7191c669bf38899f73a2094ed00f7b800553364f90e2637010a69c0e268f25d0"

# Intervalle entre deux recherches de nouvelles versions (en jours)
UPDATE_CHECK_DAYS=7

# Ce script est dans dev/setup/ ; les outils sont installés dans dev/tools/
DEV_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd -P)"
TOOLS_DIR="$DEV_DIR/tools"

FORCE=0
UPDATE_CHECK=auto
WANT_PHPSTAN=0; WANT_PHPUNIT=0; WANT_BIOME=0; WANT_MARIADB=0; WANT_BROWSER=0
while [ $# -gt 0 ]; do
    case "$1" in
        --force)   FORCE=1; shift ;;
        --check-updates)   UPDATE_CHECK=now; shift ;;
        --no-update-check) UPDATE_CHECK=never; shift ;;
        -h|--help) sed -n '2,31p' "${BASH_SOURCE[0]}"; exit 0 ;;
        phpstan)   WANT_PHPSTAN=1; shift ;;
        phpunit)   WANT_PHPUNIT=1; shift ;;
        biome)     WANT_BIOME=1; shift ;;
        mariadb)   WANT_MARIADB=1; shift ;;
        browser)   WANT_BROWSER=1; shift ;;
        *) echo "❌ Option ou outil inconnu : $1 (outils : phpstan, phpunit, biome, mariadb, browser)"; exit 1 ;;
    esac
done
# Aucun outil nommé : tous
ALL_TOOLS=0
if [ $((WANT_PHPSTAN + WANT_PHPUNIT + WANT_BIOME + WANT_MARIADB + WANT_BROWSER)) -eq 0 ]; then
    ALL_TOOLS=1; WANT_PHPSTAN=1; WANT_PHPUNIT=1; WANT_BIOME=1; WANT_MARIADB=1; WANT_BROWSER=1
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
             MARIADB_ASSET="mariadb-$MARIADB_VERSION-linux-systemd-x86_64"; MARIADB_SHA256="$MARIADB_SHA256_X64"
             CHROME_PLATFORM="linux64";     CHROME_SHA256="$CHROME_SHA256_X64"
             PYTHON_ARCH="x86_64";          PYTHON_SHA256="$PYTHON_SHA256_X64" ;;
    aarch64) BIOME_ASSET="biome-linux-arm64-musl"; BIOME_SHA256="$BIOME_SHA256_ARM64"
             CHROME_PLATFORM="linux-arm64"; CHROME_SHA256="$CHROME_SHA256_ARM64"
             PYTHON_ARCH="aarch64";         PYTHON_SHA256="$PYTHON_SHA256_ARM64" ;;
    *) echo "❌ Erreur : architecture non prise en charge : $(uname -m)"; exit 1 ;;
esac

TMP_DIR="$(mktemp -d -t fetch-tools.XXXXXX)"
MARIADB_TMP=""
BROWSER_TMP=""
trap 'rm -rf "$TMP_DIR" ${MARIADB_TMP:+"$MARIADB_TMP"} ${BROWSER_TMP:+"$BROWSER_TMP"}' EXIT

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

# Téléchargement vérifié : le fichier n'est gardé que si son SHA256 est celui attendu
#    $1 : libellé   $2 : URL   $3 : SHA256 attendu   $4 : fichier de destination
download_verified() {
    local label="$1" url="$2" expected_sha256="$3" out="$4" actual_sha256
    curl -fL --progress-bar -o "$out" "$url"
    actual_sha256="$(sha256sum "$out" | awk '{print $1}')"
    if [ "$actual_sha256" != "$expected_sha256" ]; then
        rm -f "$out"
        echo "❌ Erreur : SHA256 inattendu pour $label ($actual_sha256, attendu $expected_sha256). Fichier rejeté."
        exit 1
    fi
}

# Prérequis système du navigateur, vérifiés avant tout téléchargement. Affiche le premier qui manque et renvoie 1.
# Python n'en fait pas partie : le navigateur utilise son propre Python (dev/tools/python/).
browser_prerequisites() {
    if ! command -v tar >/dev/null 2>&1 || ! command -v gzip >/dev/null 2>&1; then
        echo "les commandes tar et gzip sont nécessaires pour extraire les archives"
        return 1
    fi
    # Chromium, le Python autonome et les roues de Playwright et greenlet (manylinux_2_28) demandent la glibc 2.28 :
    # les distributions musl (Alpine) ne conviennent pas
    local glibc
    glibc="$(getconf GNU_LIBC_VERSION 2>/dev/null | awk '{print $2}')"
    if [ -z "$glibc" ]; then
        echo "bibliothèque C glibc introuvable (musl ?) : Chromium et Python demandent la glibc 2.28 ou plus récente"
        return 1
    fi
    if [ "$(printf '%s\n' 2.28 "$glibc" | sort -V | head -1)" != "2.28" ]; then
        echo "glibc $glibc trop ancienne : Chromium et Python demandent la glibc 2.28 ou plus récente"
        return 1
    fi
}

# Python autonome (python-build-standalone) dans dev/tools/python/ : Playwright ne dépend ainsi ni de la présence
# ni de la version du Python du système, et ses roues figées correspondent toujours à la bonne version.
install_python() {
    local label="Python $PYTHON_VERSION ($PYTHON_BUILD)" target="$TOOLS_DIR/python"
    if [ "$FORCE" -eq 0 ] && [ -f "$target/ARCHIVE_SHA256" ] \
        && [ "$(cat "$target/ARCHIVE_SHA256")" = "$PYTHON_SHA256" ]; then
        echo "✅ $label est déjà installé : $target"
        return 0
    fi
    BROWSER_TMP="$(mktemp -d "$TOOLS_DIR/.browser-download.XXXXXX")"
    local archive="$BROWSER_TMP/python.tar.gz"
    echo "⬇️  Téléchargement de $label (environ 37 Mo)..."
    download_verified "$label" \
        "https://github.com/astral-sh/python-build-standalone/releases/download/$PYTHON_BUILD/cpython-$PYTHON_VERSION%2B$PYTHON_BUILD-$PYTHON_ARCH-unknown-linux-gnu-install_only_stripped.tar.gz" \
        "$PYTHON_SHA256" "$archive"
    tar -xzf "$archive" -C "$BROWSER_TMP"
    if ! "$BROWSER_TMP/python/bin/python3" -I -c 'import ensurepip, ssl, venv'; then
        echo "❌ Erreur : $label ne démarre pas sur ce système."
        exit 1
    fi
    echo "$PYTHON_SHA256" > "$BROWSER_TMP/python/ARCHIVE_SHA256"
    echo "$PYTHON_VERSION+$PYTHON_BUILD" > "$BROWSER_TMP/python/VERSION"
    rm -rf "$target"
    mv "$BROWSER_TMP/python" "$target"
    rm -rf "$BROWSER_TMP"; BROWSER_TMP=""
    echo "🎉 $label installé : $target"
}

# Vrai si le système a au moins une police (sans compter dev/tools/fonts/)
system_has_fonts() {
    if command -v fc-list >/dev/null 2>&1; then
        [ -n "$(env -u FONTCONFIG_FILE fc-list 2>/dev/null | head -1)" ]
    else
        [ -n "$(find /usr/share/fonts /usr/local/share/fonts "$HOME/.local/share/fonts" "$HOME/.fonts" \
            \( -name '*.ttf' -o -name '*.otf' -o -name '*.ttc' -o -name '*.pfb' \) -print -quit 2>/dev/null || true)" ]
    fi
}

# Polices Liberation dans dev/tools/fonts/, pour un système sans aucune police (serveur, conteneur) : sans police,
# Chromium ne dessine pas le texte. fonts.conf reprend la configuration du système s'il y en a une, ajoute ces
# polices et les désigne pour les familles génériques et pour Arial, Helvetica, Times et Courier (mêmes métriques).
# dev/lab/browse.sh le donne à Chromium (FONTCONFIG_FILE) dès qu'il existe.
install_fonts() {
    local label="polices Liberation $FONTS_VERSION" target="$TOOLS_DIR/fonts"
    if [ "$FORCE" -eq 0 ] && [ -f "$target/ARCHIVE_SHA256" ] \
        && [ "$(cat "$target/ARCHIVE_SHA256")" = "$FONTS_SHA256" ]; then
        echo "✅ Aucune police sur le système : $label déjà installées ($target)"
        return 0
    fi
    echo "⬇️  Aucune police sur le système : téléchargement des $label..."
    BROWSER_TMP="$(mktemp -d "$TOOLS_DIR/.browser-download.XXXXXX")"
    download_verified "$label" "$FONTS_URL" "$FONTS_SHA256" "$BROWSER_TMP/fonts.tar.gz"
    tar -xzf "$BROWSER_TMP/fonts.tar.gz" -C "$BROWSER_TMP"
    local staging="$BROWSER_TMP/fonts"
    mkdir -p "$staging"
    mv "$BROWSER_TMP"/liberation-fonts-ttf-*/*.ttf "$BROWSER_TMP"/liberation-fonts-ttf-*/LICENSE "$staging/"
    rm -rf "$target"
    mv "$staging" "$target"
    cat > "$target/fonts.conf" <<FONTCONF
<?xml version="1.0"?>
<!DOCTYPE fontconfig SYSTEM "urn:fontconfig:fonts.dtd">
<!-- Écrit par dev/setup/fetch-tools.sh : polices Liberation pour Chromium (dev/lab/browse.sh) -->
<fontconfig>
  <include ignore_missing="yes">/etc/fonts/fonts.conf</include>
  <dir>$target</dir>
  <cachedir>$target/cache</cachedir>
  <alias><family>sans-serif</family><prefer><family>Liberation Sans</family></prefer></alias>
  <alias><family>serif</family><prefer><family>Liberation Serif</family></prefer></alias>
  <alias><family>monospace</family><prefer><family>Liberation Mono</family></prefer></alias>
  <alias binding="same"><family>Arial</family><accept><family>Liberation Sans</family></accept></alias>
  <alias binding="same"><family>Helvetica</family><accept><family>Liberation Sans</family></accept></alias>
  <alias binding="same"><family>Times New Roman</family><accept><family>Liberation Serif</family></accept></alias>
  <alias binding="same"><family>Courier New</family><accept><family>Liberation Mono</family></accept></alias>
</fontconfig>
FONTCONF
    echo "$FONTS_SHA256" > "$target/ARCHIVE_SHA256"
    echo "$FONTS_VERSION" > "$target/VERSION"
    rm -rf "$BROWSER_TMP"; BROWSER_TMP=""
    echo "🎉 $label installées : $target"
}

# Diagnostic de chrome-headless-shell, refait à chaque lancement (une bibliothèque peut disparaître, dev/tools/ peut
# avoir été copié depuis une autre machine) : bibliothèques partagées manquantes, polices, puis démarrage réel.
# Le binaire n'embarque ni la glibc, ni NSS, ni X11/xcb, ni ALSA, ni libgbm... : il les prend sur le système.
# Renvoie 1 si le navigateur ne peut pas fonctionner.
check_browser_runtime() {
    local chrome="$1" missing
    missing="$(ldd "$chrome" 2>/dev/null | awk '/not found/ {print $1}' | sort -u)"
    if [ -n "$missing" ]; then
        echo "❌ Bibliothèques système manquantes pour chrome-headless-shell :"
        sed 's/^/     /' <<< "$missing"
        echo "   Elles viennent des paquets du système (ce script n'installe rien sur le système). Par exemple :"
        echo "     Fedora / RHEL : sudo dnf install $(sed "s/.*/'&()(64bit)'/" <<< "$missing" | paste -sd ' ')"
        echo "     Debian / Ubuntu : sudo apt install apt-file && sudo apt-file update, puis apt-file search <bibliothèque>"
        echo "     Fedora atomique (Silverblue, Kinoite...) : travailler dans une toolbox, ou rpm-ostree install."
        echo "   Liste complète des paquets attendus : $(dirname "$chrome")/rpm.deps et deb.deps."
        return 1
    fi

    # Sans aucune police, le texte des pages n'est pas dessiné : polices Liberation en secours
    if ! system_has_fonts; then
        install_fonts
    fi
    local fontconfig=()
    if [ -f "$TOOLS_DIR/fonts/fonts.conf" ]; then
        fontconfig=(env "FONTCONFIG_FILE=$TOOLS_DIR/fonts/fonts.conf")
    fi

    # Démarrage réel : couvre aussi les bibliothèques chargées en cours de route, que ldd ne voit pas.
    # --no-sandbox comme Playwright (dev/lab/browse.sh) : le bac à sable de Chromium demande des espaces de noms
    # utilisateur, souvent refusés (bac à sable Flatpak, AppArmor d'Ubuntu 24.04+) ; il ne sert pas pour le lab local.
    local out
    if ! out="$(timeout 60 "${fontconfig[@]}" "$chrome" --headless --no-sandbox --disable-gpu --dump-dom \
            'data:text/html,<p id=ok>qontosync</p>' 2>&1)" || ! grep -q 'id="ok"' <<< "$out"; then
        echo "❌ chrome-headless-shell ne démarre pas. Sortie :"
        tail -n 15 <<< "$out" | sed 's/^/     /'
        return 1
    fi
    echo "✅ chrome-headless-shell démarre et affiche une page."
}

# 4. Navigateur headless : Python autonome dans dev/tools/python/, chrome-headless-shell dans
#    dev/tools/chrome-headless-shell/, Playwright dans l'environnement virtuel dev/tools/playwright/ (construit sur
#    ce Python), polices dans dev/tools/fonts/ si besoin. Playwright ne télécharge aucun navigateur :
#    dev/lab/browse.sh lui donne le chemin de chrome-headless-shell. Si un prérequis système manque, l'outil est
#    sauté (avec un message) quand tous les outils sont demandés, et le script échoue quand « browser » est nommé.
install_browser() {
    local chrome_label="chrome-headless-shell $CHROME_VERSION" chrome_target="$TOOLS_DIR/chrome-headless-shell"
    local venv_target="$TOOLS_DIR/playwright" requirements="$DEV_DIR/setup/browser-requirements.txt"
    local python="$TOOLS_DIR/python/bin/python3" problem
    if ! problem="$(browser_prerequisites)"; then
        if [ "$ALL_TOOLS" -eq 1 ]; then
            echo "ℹ️  Navigateur headless ignoré : $problem."
            return 0
        fi
        echo "❌ Erreur : navigateur headless impossible : $problem."
        exit 1
    fi
    mkdir -p "$TOOLS_DIR"
    install_python

    # chrome-headless-shell : archive vérifiée, dossier racine retiré, SHA256 de l'archive noté comme pour MariaDB
    if [ "$FORCE" -eq 0 ] && [ -f "$chrome_target/ARCHIVE_SHA256" ] \
        && [ "$(cat "$chrome_target/ARCHIVE_SHA256")" = "$CHROME_SHA256" ]; then
        echo "✅ $chrome_label est déjà installé : $chrome_target"
    else
        BROWSER_TMP="$(mktemp -d "$TOOLS_DIR/.browser-download.XXXXXX")"
        local archive="$BROWSER_TMP/chrome-headless-shell.zip"
        echo "⬇️  Téléchargement de $chrome_label (environ 130 Mo)..."
        download_verified "$chrome_label" \
            "https://storage.googleapis.com/chrome-for-testing-public/$CHROME_VERSION/$CHROME_PLATFORM/chrome-headless-shell-$CHROME_PLATFORM.zip" \
            "$CHROME_SHA256" "$archive"
        # Extraction par Python plutôt que unzip (souvent absent) ; zipfile ne garde pas les droits d'exécution,
        # remis d'après les attributs Unix de l'archive
        "$python" -I -c '
import os, sys, zipfile
with zipfile.ZipFile(sys.argv[1]) as z:
    for info in z.infolist():
        path = z.extract(info, sys.argv[2])
        mode = (info.external_attr >> 16) & 0o777
        if mode and not info.is_dir():
            os.chmod(path, mode)
' "$archive" "$BROWSER_TMP"
        rm -f "$archive"
        local staging="$BROWSER_TMP/chrome-headless-shell-$CHROME_PLATFORM"
        echo "$CHROME_SHA256" > "$staging/ARCHIVE_SHA256"
        echo "$CHROME_VERSION" > "$staging/VERSION"
        rm -rf "$chrome_target"
        mv "$staging" "$chrome_target"
        rm -rf "$BROWSER_TMP"; BROWSER_TMP=""
        echo "🎉 $chrome_label installé : $chrome_target"
    fi
    local runtime_ok=1
    check_browser_runtime "$chrome_target/chrome-headless-shell" || runtime_ok=0

    # Playwright : à jour si ni le fichier d'exigences ni le Python autonome n'ont changé, et que l'environnement
    # fonctionne encore
    local venv_stamp
    venv_stamp="$(sha256sum "$requirements" | awk '{print $1}') python-$PYTHON_VERSION+$PYTHON_BUILD"
    if [ "$FORCE" -eq 0 ] && [ -f "$venv_target/INSTALLED_FROM" ] \
        && [ "$(cat "$venv_target/INSTALLED_FROM")" = "$venv_stamp" ] \
        && "$venv_target/bin/python" -I -c 'import playwright.sync_api' 2>/dev/null; then
        echo "✅ Playwright est déjà installé : $venv_target"
    else
        # Un environnement virtuel contient son chemin absolu : il est créé directement à sa place. Une installation
        # interrompue n'a pas de INSTALLED_FROM et sera refaite au prochain lancement.
        echo "⬇️  Installation de Playwright (environ 55 Mo)..."
        rm -rf "$venv_target"
        "$python" -I -m venv "$venv_target"
        "$venv_target/bin/python" -I -m pip install --quiet --disable-pip-version-check --no-cache-dir \
            --require-hashes --only-binary :all: --no-deps -r "$requirements"
        echo "$venv_stamp" > "$venv_target/INSTALLED_FROM"
        echo "🎉 Playwright installé : $venv_target"
    fi

    if [ "$runtime_ok" -eq 0 ]; then
        if [ "$ALL_TOOLS" -eq 1 ]; then
            echo "ℹ️  Navigateur headless installé mais inutilisable sur ce système (voir ci-dessus) ; les autres outils sont prêts."
            return 0
        fi
        echo "❌ Erreur : navigateur headless installé mais inutilisable sur ce système (voir ci-dessus)."
        exit 1
    fi
}

if [ "$WANT_PHPSTAN" -eq 1 ]; then
    install_pinned "PHPStan $PHPSTAN_VERSION" \
        "https://github.com/phpstan/phpstan/releases/download/$PHPSTAN_VERSION/phpstan.phar" \
        "$PHPSTAN_SHA256" phpstan.phar
fi

if [ "$WANT_PHPUNIT" -eq 1 ]; then
    install_pinned "PHPUnit $PHPUNIT_VERSION" \
        "https://phar.phpunit.de/phpunit-$PHPUNIT_VERSION.phar" \
        "$PHPUNIT_SHA256" phpunit.phar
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

if [ "$WANT_BROWSER" -eq 1 ]; then
    install_browser
fi

# 5. Nouvelles versions des outils figés : au plus une fois tous les UPDATE_CHECK_DAYS jours, signalées sans rien
#    installer. La date n'est notée que si toutes les sources ont répondu (sinon, nouvel essai au prochain lancement).
check_updates() {
    local stamp="$TOOLS_DIR/.updates-checked" python
    if [ "$UPDATE_CHECK" = never ]; then
        return 0
    fi
    if [ "$UPDATE_CHECK" = auto ] && [ -f "$stamp" ] \
        && [ -n "$(find "$stamp" -mtime -"$UPDATE_CHECK_DAYS" 2>/dev/null)" ]; then
        return 0
    fi
    python="$(command -v python3 || true)"
    [ -x "$TOOLS_DIR/python/bin/python3" ] && python="$TOOLS_DIR/python/bin/python3"
    if [ -z "$python" ]; then
        echo "ℹ️  Recherche de nouvelles versions impossible : aucun Python disponible."
        return 0
    fi
    local playwright_version greenlet_version
    playwright_version="$(sed -n 's/^playwright==\([^ ]*\).*/\1/p' "$DEV_DIR/setup/browser-requirements.txt")"
    greenlet_version="$(sed -n 's/^greenlet==\([^ ]*\).*/\1/p' "$DEV_DIR/setup/browser-requirements.txt")"
    echo "🔎 Recherche de nouvelles versions des outils figés (tous les $UPDATE_CHECK_DAYS jours)..."
    local status=0
    "$python" -I "$DEV_DIR/setup/tool-updates.py" \
        "phpstan=$PHPSTAN_VERSION" "phpunit=$PHPUNIT_VERSION" "biome=$BIOME_VERSION" "mariadb=$MARIADB_VERSION" \
        "playwright=$playwright_version" "greenlet=$greenlet_version" \
        "python=$PYTHON_VERSION+$PYTHON_BUILD" "fonts=$FONTS_VERSION" | tee "$TMP_DIR/updates.txt" || status=$?
    if grep -q '🔔' "$TMP_DIR/updates.txt"; then
        echo "   Mise à jour manuelle : procédure en tête de dev/setup/fetch-tools.sh (versions et SHA256 figés)."
    fi
    if [ "$status" -eq 0 ]; then
        mkdir -p "$TOOLS_DIR"
        touch "$stamp"
    fi
}

check_updates
