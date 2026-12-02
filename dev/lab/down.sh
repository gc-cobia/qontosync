#!/bin/bash
# Arrête le lab de test local (serveur web PHP et MariaDB) démarré par dev/lab/up.sh.
# Les données restent dans dev/lab/var/ : dev/lab/up.sh relance le lab tel quel.
set -euo pipefail

# shellcheck source=lib/common.sh
source "$(dirname "${BASH_SOURCE[0]}")/lib/common.sh"

if pid_alive "$PHP_PID"; then
    echo "🛑 Arrêt du serveur web"
    kill "$(cat "$PHP_PID")"
fi
rm -f "$PHP_PID"

if pid_alive "$MARIADB_PID"; then
    echo "🛑 Arrêt de MariaDB"
    mariadb_env
    if ! "$MARIADB_DIR/bin/mariadb-admin" --no-defaults --socket="$DB_SOCKET" --user="$(id -un)" shutdown 2>/dev/null; then
        kill "$(cat "$MARIADB_PID")"
    fi
    for _ in $(seq 1 60); do
        pid_alive "$MARIADB_PID" || break
        sleep 0.5
    done
fi

"$MOCK_DIR/serve.sh" stop

echo "✅ Lab arrêté"
