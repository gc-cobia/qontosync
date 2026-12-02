#!/bin/bash
# Faux serveur de l'API Qonto (développement seulement), sur la fausse base de dev/qonto-mock/data/.
#
# Usage : dev/qonto-mock/serve.sh [start|stop|restart|status|run|reset|logs]
#   start    lance le serveur en arrière-plan (défaut) ; la copie de travail repart de la base statique
#   stop     l'arrête
#   restart  stop puis start
#   status   indique s'il tourne, ses ports et ses identifiants
#   run      le lance au premier plan (Ctrl+C pour arrêter)
#   reset    remet la copie de travail à zéro sans redémarrer (écritures, scénarios d'erreur, journal)
#   logs     suit le journal
#
# Points d'entrée (127.0.0.1) :
#   http://127.0.0.1:${QONTO_MOCK_HTTP_PORT:-8092}/v2/...           production ; /sandbox/v2/... pour la sandbox ; /__mock/... pilotage
#   proxy  127.0.0.1:${QONTO_MOCK_PROXY_PORT:-8093}                  HTTPS vers thirdparty.qonto.com et
#            thirdparty-sandbox.staging.qonto.co, à condition de faire confiance à dev/qonto-mock/var/certs/ca.pem
# Identifiants : dev/qonto-mock/data/credentials.json. QONTO_MOCK_PROXY_PORT=0 désactive le proxy.
set -euo pipefail

MOCK_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd -P)"
DEV_DIR="$(cd "$MOCK_DIR/.." && pwd -P)"
PHP_BIN="$DEV_DIR/php/php"
VAR_DIR="${QONTO_MOCK_VAR_DIR:-$MOCK_DIR/var}"
PID_FILE="$VAR_DIR/server.pid"
LOG_FILE="$VAR_DIR/server.log"
export QONTO_MOCK_HTTP_PORT="${QONTO_MOCK_HTTP_PORT:-8092}"
export QONTO_MOCK_PROXY_PORT="${QONTO_MOCK_PROXY_PORT:-8093}"
export QONTO_MOCK_VAR_DIR="$VAR_DIR"

pid_alive() {
    [ -f "$PID_FILE" ] && kill -0 "$(cat "$PID_FILE")" 2>/dev/null
}

port_in_use() {
    (exec 3<>"/dev/tcp/127.0.0.1/$1") 2>/dev/null
}

check_prerequisites() {
    if [ ! -x "$PHP_BIN" ]; then
        echo "❌ PHP absent : lancez dev/setup/fetch-php.sh"
        exit 1
    fi
    if [ ! -f "$MOCK_DIR/data/credentials.json" ]; then
        echo "❌ Fausse base absente : lancez $PHP_BIN dev/qonto-mock/generate.php"
        exit 1
    fi
}

do_start() {
    check_prerequisites
    if pid_alive; then
        echo "ℹ️  Faux serveur Qonto déjà lancé (PID $(cat "$PID_FILE"))"
        return 0
    fi
    local port
    for port in "$QONTO_MOCK_HTTP_PORT" "$QONTO_MOCK_PROXY_PORT"; do
        if [ "$port" != "0" ] && port_in_use "$port"; then
            echo "❌ Le port $port est déjà utilisé (QONTO_MOCK_HTTP_PORT / QONTO_MOCK_PROXY_PORT pour en changer)"
            exit 1
        fi
    done
    mkdir -p "$VAR_DIR"
    : >"$LOG_FILE"
    setsid "$PHP_BIN" "$MOCK_DIR/server.php" "$@" >>"$LOG_FILE" 2>&1 </dev/null &
    echo $! >"$PID_FILE"
    for _ in $(seq 1 50); do
        if port_in_use "$QONTO_MOCK_HTTP_PORT"; then
            break
        fi
        pid_alive || break
        sleep 0.1
    done
    if ! pid_alive || ! port_in_use "$QONTO_MOCK_HTTP_PORT"; then
        echo "❌ Le faux serveur Qonto n'a pas démarré :"
        tail -n 20 "$LOG_FILE"
        rm -f "$PID_FILE"
        exit 1
    fi
    do_status
}

do_stop() {
    if pid_alive; then
        kill "$(cat "$PID_FILE")"
        for _ in $(seq 1 30); do
            pid_alive || break
            sleep 0.1
        done
        echo "🛑 Faux serveur Qonto arrêté"
    fi
    rm -f "$PID_FILE"
}

do_status() {
    if ! pid_alive; then
        echo "⚪ Faux serveur Qonto arrêté"
        return 3
    fi
    echo "🟢 Faux serveur Qonto lancé (PID $(cat "$PID_FILE"))"
    echo "   Direct : http://127.0.0.1:$QONTO_MOCK_HTTP_PORT/v2/... (sandbox : /sandbox/v2/..., pilotage : /__mock/...)"
    if [ "$QONTO_MOCK_PROXY_PORT" != "0" ]; then
        echo "   Proxy  : 127.0.0.1:$QONTO_MOCK_PROXY_PORT (CA : $VAR_DIR/certs/ca.pem)"
    fi
    echo "   Identifiants : $MOCK_DIR/data/credentials.json"
    echo "   Journal : $LOG_FILE"
}

case "${1:-start}" in
start)
    shift || true
    do_start "$@"
    ;;
stop) do_stop ;;
restart)
    do_stop
    shift || true
    do_start "$@"
    ;;
status) do_status ;;
run)
    check_prerequisites
    shift || true
    exec "$PHP_BIN" "$MOCK_DIR/server.php" "$@"
    ;;
reset)
    curl -fsS -X POST "http://127.0.0.1:$QONTO_MOCK_HTTP_PORT/__mock/reset" >/dev/null
    echo "♻️  Copie de travail remise à zéro"
    ;;
logs) tail -f "$LOG_FILE" ;;
-h | --help) sed -n '2,17p' "$0" ;;
*)
    echo "Usage : $0 [start|stop|restart|status|run|reset|logs]"
    exit 1
    ;;
esac
