#!/bin/bash
set -euo pipefail

# Résolution des chemins par rapport à l'emplacement du script (dossier dev/)
# Chemins physiques (pwd -P) : git donne la racine du dépôt sans lien symbolique (/home -> /var/home par exemple)
SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd -P)"
SRC_DIR="$(cd "$SCRIPT_DIR/.." && pwd -P)"
OUTPUT_DIR="$SCRIPT_DIR"

# Nom du module (tout en minuscules, requis par Dolibarr à la racine du zip)
MODULE_NAME="qontosync"

# L'archive est construite à partir du commit courant (git archive HEAD), pas à partir du dossier de travail :
# elle ne contient que les fichiers suivis par git, dans l'état du commit, et le même commit donne toujours le
# même contenu. Les dossiers ignorés (dev/lab, miroirs de référence) ne sont jamais copiés.
# Mode de secours, sans la commande git ou hors d'un dépôt git (copie du code téléchargée sans dossier .git) :
# l'archive est construite à partir du dossier de travail tel quel, et ne correspond à aucun commit.

# 1. Vérification des prérequis et du dossier source
for cmd in zip tar; do
    if ! command -v "$cmd" >/dev/null 2>&1; then
        echo "❌ Erreur : La commande '$cmd' est introuvable."
        exit 1
    fi
done

USE_GIT=1
FALLBACK_REASON=""
if ! command -v git >/dev/null 2>&1; then
    USE_GIT=0
    FALLBACK_REASON="la commande 'git' est introuvable"
elif [ "$(git -C "$SRC_DIR" rev-parse --show-toplevel 2>/dev/null || true)" != "$SRC_DIR" ] \
    || ! git -C "$SRC_DIR" rev-parse --verify --quiet HEAD >/dev/null 2>&1; then
    # Le dossier doit être lui-même la racine d'un dépôt avec au moins un commit, pas un sous-dossier d'un autre dépôt
    USE_GIT=0
    FALLBACK_REASON="'$SRC_DIR' n'est pas la racine d'un dépôt git avec au moins un commit"
fi

CLASS_PATH="core/modules/modQontosync.class.php"

if [ "$USE_GIT" -eq 1 ]; then
    # 2. Le dossier de travail doit correspondre exactement au commit : une modification non committée ou un fichier
    #    non suivi (hors .gitignore) n'irait pas dans l'archive, l'archive ne serait donc pas ce que l'on croit livrer.
    CHANGES="$(git -C "$SRC_DIR" status --porcelain --untracked-files=normal)"
    if [ -n "$CHANGES" ]; then
        echo "❌ Erreur : le dossier de travail contient des modifications non committées ou des fichiers non suivis :"
        echo "$CHANGES" | sed 's/^/    /'
        echo "   Committez-les (ou retirez-les) puis relancez : l'archive est construite à partir du commit courant."
        exit 1
    fi

    COMMIT="$(git -C "$SRC_DIR" rev-parse --short HEAD)"
    SOURCE_LABEL="commit $COMMIT"

    # 3. Lecture du fichier de classe principal dans le commit
    if ! CLASS_CONTENT="$(git -C "$SRC_DIR" show "HEAD:$CLASS_PATH" 2>/dev/null)"; then
        echo "❌ Erreur : Le fichier $CLASS_PATH est introuvable dans le commit $COMMIT."
        exit 1
    fi
else
    echo "⚠️  Mode de secours : $FALLBACK_REASON."
    echo "   L'archive est construite à partir du dossier de travail tel quel : elle ne correspond à aucun commit,"
    echo "   et tout fichier présent dans les dossiers du module (brouillon, fichier modifié) y sera inclus."
    SOURCE_LABEL="dossier de travail"

    # 3. Lecture du fichier de classe principal dans le dossier de travail
    if [ ! -f "$SRC_DIR/$CLASS_PATH" ]; then
        echo "❌ Erreur : Le fichier $SRC_DIR/$CLASS_PATH est introuvable."
        exit 1
    fi
    CLASS_CONTENT="$(cat "$SRC_DIR/$CLASS_PATH")"
fi

# Extraction de la version (cherche la ligne $this->version = 'X.X';)
VERSION="$(printf '%s\n' "$CLASS_CONTENT" | grep -m1 '\$this->version' | awk -F"['\"]" '{print $2}' || true)"

if [ -z "$VERSION" ]; then
    echo "❌ Erreur : Impossible de lire la version dans $CLASS_PATH ($SOURCE_LABEL)."
    exit 1
fi

echo "✅ Version détectée : $VERSION ($SOURCE_LABEL)"

# Le fichier VERSION est lu sur la branche main par les instances Dolibarr pour proposer une mise à jour : il ne doit
# annoncer qu'une version déjà publiée, donc déjà taguée. Sans git, les tags ne sont pas vérifiables.
if [ "$USE_GIT" -eq 1 ]; then
    ANNOUNCED="$(git -C "$SRC_DIR" show HEAD:VERSION 2>/dev/null | tr -d '[:space:]' || true)"
    if [ -z "$ANNOUNCED" ]; then
        echo "❌ Erreur : le fichier VERSION est absent ou vide dans le commit $COMMIT."
        exit 1
    fi
    if ! git -C "$SRC_DIR" rev-parse --verify --quiet "refs/tags/$ANNOUNCED" >/dev/null; then
        echo "❌ Erreur : le fichier VERSION annonce la version $ANNOUNCED, mais aucun tag '$ANNOUNCED' n'existe."
        echo "   Remettez-y la dernière version publiée (ou récupérez les tags : git fetch --tags)."
        exit 1
    fi
fi

# Nom et chemin de l'archive finale
ARCHIVE_NAME="module_${MODULE_NAME}-${VERSION}.zip"
ARCHIVE_PATH="$OUTPUT_DIR/$ARCHIVE_NAME"

# Dossier de travail temporaire isolé (hors de SRC_DIR) et nettoyé automatiquement
BUILD_DIR="$(mktemp -d -t "build_${MODULE_NAME}_XXXXXX")"
trap 'rm -rf "$BUILD_DIR"' EXIT
TARGET_DIR="$BUILD_DIR/$MODULE_NAME"

# 4. Préparation du dossier temporaire
echo "⚙️  Préparation du dossier de build ($SOURCE_LABEL)..."
if [ "$USE_GIT" -eq 1 ]; then
    git -C "$SRC_DIR" archive --format=tar --prefix="$MODULE_NAME/" HEAD | tar -x -C "$BUILD_DIR"
else
    # Copie du dossier de travail sans dev/ ni .git, pour ne pas copier des centaines de Mo pour rien
    mkdir -p "$TARGET_DIR"
    tar -C "$SRC_DIR" --exclude=./dev --exclude=./.git -cf - . | tar -x -C "$TARGET_DIR"
fi

# 5. Nettoyage des fichiers de développement
echo "🧹 Suppression des fichiers parasites..."
rm -rf "$TARGET_DIR/.agents"
rm -rf "$TARGET_DIR/.claude"
rm -f "$TARGET_DIR/AGENTS.md"
rm -f "$TARGET_DIR/.gitignore"
rm -f "$TARGET_DIR/VERSION"
rm -rf "$TARGET_DIR/dev"
rm -rf "$TARGET_DIR/docs"
rm -f "$TARGET_DIR/module_${MODULE_NAME}-"*.zip
find "$TARGET_DIR" -name ".DS_Store" -type f -delete 2>/dev/null || true
find "$TARGET_DIR" -name "Thumbs.db" -type f -delete 2>/dev/null || true

# 6. Création de l'archive Zip depuis le dossier temporaire
echo "📦 Création de l'archive $ARCHIVE_NAME..."
rm -f "$ARCHIVE_PATH"
(cd "$BUILD_DIR" && zip -rq "$ARCHIVE_PATH" "$MODULE_NAME")

echo "🎉 Terminé ! L'archive ($SOURCE_LABEL) est prête et valide pour Dolibarr : $ARCHIVE_PATH"
echo "ℹ️  Une fois la release $VERSION publiée (tag et zip), mettez $VERSION dans le fichier VERSION de la branche main."
