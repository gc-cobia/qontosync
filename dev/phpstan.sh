#!/bin/bash
# Lance PHPStan sur le module avec le PHP local de dev/php/ et la configuration dev/phpstan.neon.
#
# Usage (depuis n'importe quel dossier) :
#   dev/phpstan.sh                      analyse le module ; seules les erreurs absentes de la baseline sont signalées
#   dev/phpstan.sh --generate-baseline  régénère dev/phpstan-baseline.neon après correction d'erreurs connues
#   dev/phpstan.sh <options PHPStan>    toute autre option est transmise à « phpstan analyse »
#
# Prérequis : dev/fetch-php.sh, dev/fetch-tools.sh et python3 dev/sync-refs.py --only dolibarr,einvoicing.
set -euo pipefail

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd -P)"
PHP="$SCRIPT_DIR/php/php"
PHPSTAN="$SCRIPT_DIR/tools/phpstan.phar"

case "${1:-}" in
    -h|--help) sed -n '2,9p' "${BASH_SOURCE[0]}"; exit 0 ;;
esac

# 1. Prérequis
if [ ! -x "$PHP" ]; then
    echo "❌ Erreur : $PHP introuvable. Lancez d'abord dev/fetch-php.sh."
    exit 1
fi
if [ ! -f "$PHPSTAN" ]; then
    echo "❌ Erreur : $PHPSTAN introuvable. Lancez d'abord dev/fetch-tools.sh."
    exit 1
fi
for ref in dolibarr/htdocs einvoicing; do
    if [ ! -d "$SCRIPT_DIR/$ref" ]; then
        echo "❌ Erreur : dev/$ref introuvable. Lancez d'abord python3 dev/sync-refs.py --only dolibarr,einvoicing."
        exit 1
    fi
done

# 2. Analyse. La mémoire par défaut du PHP statique (128M) ne suffit pas pour lire les sources de Dolibarr.
ARGS=()
for arg in "$@"; do
    if [ "$arg" = "--generate-baseline" ]; then
        ARGS+=("--generate-baseline=$SCRIPT_DIR/phpstan-baseline.neon")
    else
        ARGS+=("$arg")
    fi
done
exec "$PHP" "$PHPSTAN" analyse -c "$SCRIPT_DIR/phpstan.neon" --memory-limit=1G "${ARGS[@]}"
