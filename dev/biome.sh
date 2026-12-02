#!/bin/bash
# Analyse le JavaScript (js/) et le CSS (css/) du module avec Biome et la configuration dev/biome.jsonc.
#
# Usage (depuis n'importe quel dossier) :
#   dev/biome.sh                       analyse js/ et css/ ; échoue s'il y a des erreurs (pas pour des avertissements)
#   dev/biome.sh --write               applique en plus les corrections sûres proposées par Biome (relire le diff)
#   dev/biome.sh --error-on-warnings   échoue aussi sur les avertissements
#   dev/biome.sh <options> <fichiers>  toute autre option est transmise à « biome lint » ; des fichiers donnés
#                                      (relatifs à la racine du dépôt) remplacent js/ et css/ ; les options
#                                      à valeur s'écrivent --option=valeur (ex. --reporter=github)
#
# Prérequis : dev/fetch-tools.sh.
set -euo pipefail

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd -P)"
ROOT_DIR="$(cd "$SCRIPT_DIR/.." && pwd -P)"
BIOME="$SCRIPT_DIR/tools/biome"

case "${1:-}" in
    -h|--help) sed -n '2,12p' "${BASH_SOURCE[0]}"; exit 0 ;;
esac

if [ ! -x "$BIOME" ]; then
    echo "❌ Erreur : $BIOME introuvable. Lancez d'abord dev/fetch-tools.sh."
    exit 1
fi

# Les options commencent par « - » ; le reste désigne les fichiers ou dossiers à analyser
OPTIONS=()
TARGETS=()
for arg in "$@"; do
    case "$arg" in
        -*) OPTIONS+=("$arg") ;;
        *)  TARGETS+=("$arg") ;;
    esac
done
if [ "${#TARGETS[@]}" -eq 0 ]; then
    TARGETS=(js css)
fi

cd "$ROOT_DIR"
exec "$BIOME" lint --config-path="$SCRIPT_DIR/biome.jsonc" --max-diagnostics=none "${OPTIONS[@]}" "${TARGETS[@]}"
