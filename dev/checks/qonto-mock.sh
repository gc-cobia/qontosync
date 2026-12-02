#!/bin/bash
# Contrôle le faux serveur de l'API Qonto (dev/qonto-mock/) :
#   1. la base commitée (dev/qonto-mock/data/) est bien celle que produit generate.php (régénération comparée) ;
#   2. un serveur temporaire (ports libres, état jetable) répond comme la documentation locale le décrit :
#      dev/qonto-mock/check.php appelle chaque point d'API et valide les réponses contre les schémas de dev/docs-qonto/ ;
#   3. le proxy HTTPS sert l'API Qonto avec le certificat du lab.
# Un faux serveur déjà lancé par dev/qonto-mock/serve.sh n'est pas touché.
#
# Usage : dev/checks/qonto-mock.sh [--no-generate]
#   --no-generate  saute la comparaison avec le générateur (qui demande dev/einvoicing/)
#
# Prérequis : dev/setup/fetch-php.sh et les références locales (python3 dev/setup/sync-refs.py).
set -euo pipefail

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd -P)"
ROOT_DIR="$(cd "$SCRIPT_DIR/../.." && pwd -P)"
PHP_BIN="$ROOT_DIR/dev/php/php"
MOCK_DIR="$ROOT_DIR/dev/qonto-mock"

GENERATE=1
case "${1:-}" in
    -h|--help) sed -n '2,13p' "${BASH_SOURCE[0]}"; exit 0 ;;
    --no-generate) GENERATE=0 ;;
    "") ;;
    *) echo "Option inconnue : $1"; exit 1 ;;
esac

if [ ! -x "$PHP_BIN" ]; then
    echo "❌ Erreur : $PHP_BIN introuvable. Lancez d'abord dev/setup/fetch-php.sh."
    exit 1
fi
if [ ! -d "$ROOT_DIR/dev/docs-qonto/api-reference/business-api" ]; then
    echo "❌ Erreur : documentation Qonto locale absente. Lancez python3 dev/setup/sync-refs.py --only qonto."
    exit 1
fi

WORK_DIR="$(mktemp -d "${TMPDIR:-/tmp}/qonto-mock-check.XXXXXX")"
SERVER_PID=""
cleanup() {
    if [ -n "$SERVER_PID" ]; then
        kill "$SERVER_PID" 2>/dev/null || true
        wait "$SERVER_PID" 2>/dev/null || true
    fi
    rm -rf "${WORK_DIR:?}"
}
trap cleanup EXIT

FAILED=0

# 1. Base commitée et générateur
if [ "$GENERATE" = 1 ]; then
    if [ -d "$ROOT_DIR/dev/einvoicing/vendor" ]; then
        "$PHP_BIN" "$MOCK_DIR/generate.php" "$WORK_DIR/data" >/dev/null
        if diff -rq "$MOCK_DIR/data" "$WORK_DIR/data"; then
            echo "✅ dev/qonto-mock/data/ correspond au générateur"
        else
            echo "❌ dev/qonto-mock/data/ diffère de ce que produit generate.php : relancez $PHP_BIN dev/qonto-mock/generate.php et commitez"
            FAILED=1
        fi
    else
        echo "⚠️  dev/einvoicing/ absent : comparaison avec le générateur sautée (python3 dev/setup/sync-refs.py --only einvoicing)"
    fi
fi

# 2. Serveur temporaire sur deux ports libres
free_port() {
    "$PHP_BIN" -r '$s = stream_socket_server("tcp://127.0.0.1:0"); $n = stream_socket_get_name($s, false); echo substr($n, strrpos($n, ":") + 1);'
}
HTTP_PORT="$(free_port)"
PROXY_PORT="$(free_port)"
QONTO_MOCK_VAR_DIR="$WORK_DIR/var" QONTO_MOCK_TUNNEL=0 \
    "$PHP_BIN" "$MOCK_DIR/server.php" --http-port "$HTTP_PORT" --proxy-port "$PROXY_PORT" >"$WORK_DIR/server.log" 2>&1 &
SERVER_PID=$!
for _ in $(seq 1 50); do
    if (exec 3<>"/dev/tcp/127.0.0.1/$HTTP_PORT") 2>/dev/null; then
        break
    fi
    sleep 0.1
done

if ! "$PHP_BIN" "$MOCK_DIR/check.php" "http://127.0.0.1:$HTTP_PORT"; then
    FAILED=1
fi

# 3. Proxy HTTPS : connexion épinglée sur une adresse IP, comme le fait Dolibarr (getURLContent)
CREDS="$("$PHP_BIN" -r '$c = json_decode(file_get_contents($argv[1]), true); echo $c["slug"], ":", $c["secret_key"];' "$MOCK_DIR/data/credentials.json")"
PROXY_CODE="$(curl -s -o "$WORK_DIR/proxy.json" -w '%{http_code}' --max-time 10 \
    --proxy "http://127.0.0.1:$PROXY_PORT" --cacert "$WORK_DIR/var/certs/ca.pem" \
    --connect-to thirdparty.qonto.com:443:192.0.2.1:443 \
    -H "Authorization: $CREDS" https://thirdparty.qonto.com/v2/organization || true)"
if [ "$PROXY_CODE" = "200" ] && grep -q '"organization"' "$WORK_DIR/proxy.json"; then
    echo "✅ Proxy HTTPS : thirdparty.qonto.com servi avec le certificat du lab"
else
    echo "❌ Proxy HTTPS : code $PROXY_CODE"
    tail -n 5 "$WORK_DIR/server.log"
    FAILED=1
fi

if grep -qE 'Deprecated|Warning|Notice|Fatal|ERREUR' "$WORK_DIR/server.log"; then
    echo "❌ Le journal du serveur contient des erreurs PHP :"
    grep -E 'Deprecated|Warning|Notice|Fatal|ERREUR' "$WORK_DIR/server.log" | sort | uniq -c | head -n 10
    FAILED=1
fi

exit "$FAILED"
