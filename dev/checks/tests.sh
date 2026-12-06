#!/bin/bash
# Lance les tests unitaires du module (PHPUnit, sans Dolibarr) avec le PHP local de dev/php/.
#
# Usage (depuis n'importe quel dossier) :
#   dev/checks/tests.sh                  lance tous les tests unitaires
#   dev/checks/tests.sh <options>        toute option est transmise à PHPUnit (ex. --filter imputation)
#
# Prérequis : dev/setup/fetch-php.sh et dev/setup/fetch-tools.sh phpunit.
set -euo pipefail

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd -P)"
DEV_DIR="$(cd "$SCRIPT_DIR/.." && pwd -P)"
PHP="$DEV_DIR/php/php"
PHPUNIT="$DEV_DIR/tools/phpunit.phar"

case "${1:-}" in
    -h|--help) sed -n '2,8p' "${BASH_SOURCE[0]}"; exit 0 ;;
esac

if [ ! -x "$PHP" ]; then
    echo "❌ Erreur : $PHP introuvable. Lancez d'abord dev/setup/fetch-php.sh."
    exit 1
fi
if [ ! -f "$PHPUNIT" ]; then
    echo "❌ Erreur : $PHPUNIT introuvable. Lancez d'abord dev/setup/fetch-tools.sh phpunit."
    exit 1
fi

exec "$PHP" "$PHPUNIT" -c "$DEV_DIR/tests/phpunit.xml" "$@"
