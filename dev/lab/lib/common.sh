# Variables et fonctions communes aux scripts du lab (sourcé par dev/lab/up.sh et dev/lab/down.sh).
# shellcheck shell=bash

LAB_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd -P)"
DEV_DIR="$(cd "$LAB_DIR/.." && pwd -P)"
REPO_DIR="$(cd "$DEV_DIR/.." && pwd -P)"

# Tout l'état du lab (base, Dolibarr installé, documents, logs) est dans var/, ignoré par git
VAR_DIR="$LAB_DIR/var"
RUN_DIR="$VAR_DIR/run"
LOG_DIR="$VAR_DIR/log"
DB_DATA_DIR="$VAR_DIR/mysql"
DOLI_DIR="$VAR_DIR/dolibarr"
DOLI_HTDOCS="$DOLI_DIR/htdocs"
DOLI_DOCUMENTS="$VAR_DIR/documents"

PHP_BIN="$DEV_DIR/php/php"
MARIADB_DIR="$DEV_DIR/tools/mariadb"

LAB_HTTP_PORT="${LAB_HTTP_PORT:-8091}"
LAB_DB_PORT="${LAB_DB_PORT:-33306}"
LAB_LANG="${LAB_LANG:-fr_FR}"
LAB_ADMIN_LOGIN="${LAB_ADMIN_LOGIN:-admin}"
LAB_ADMIN_PASS="${LAB_ADMIN_PASS:-admin}"
LAB_DB_NAME="dolibarr"
LAB_DB_USER="dolibarr"

MARIADB_PID="$RUN_DIR/mariadb.pid"
PHP_PID="$RUN_DIR/php-server.pid"

# Faux serveur de l'API Qonto (dev/qonto-mock/), branché par défaut : Dolibarr y passe par son proxy HTTPS
MOCK_DIR="$DEV_DIR/qonto-mock"
export QONTO_MOCK_HTTP_PORT="${QONTO_MOCK_HTTP_PORT:-8092}"
export QONTO_MOCK_PROXY_PORT="${QONTO_MOCK_PROXY_PORT:-8093}"
MOCK_CA="$MOCK_DIR/var/certs/ca.pem"
# Certificats de confiance du serveur web : ceux du système plus l'autorité du faux serveur
CA_BUNDLE="$RUN_DIR/ca-bundle.pem"
# Mode retenu au dernier lancement (mock ou real)
QONTO_MODE_FILE="$VAR_DIR/qonto-mode"

# Un socket Unix est limité à 108 caractères : repli sur un chemin court si le dépôt est profond
DB_SOCKET="$RUN_DIR/mariadb.sock"
if [ "${#DB_SOCKET}" -gt 100 ]; then
    DB_SOCKET="${XDG_RUNTIME_DIR:-/tmp}/qontosync-lab-$(id -u).sock"
fi

# Vrai si le processus dont le PID est dans le fichier $1 tourne encore
pid_alive() {
    [ -f "$1" ] && kill -0 "$(cat "$1")" 2>/dev/null
}

# Vrai si un service écoute déjà sur le port TCP local $1
port_in_use() {
    port_open 127.0.0.1 "$1"
}

# Vrai si un service répond sur le port TCP $2 de l'hôte $1 (délai court). Les ports sont partagés entre les
# environnements (terminal normal, VS Code Flatpak) alors que leurs PID ne le sont pas : c'est le seul test fiable.
port_open() {
    timeout 1 bash -c 'exec 3<>"/dev/tcp/$1/$2"' _ "$1" "$2" 2>/dev/null
}

# Heure de dernière modification (secondes) du fichier $1 ; échoue s'il n'existe pas
file_mtime() {
    stat -c %Y "$1" 2>/dev/null
}

# Surveillant (lib/watch.sh) : arrête le lab sur demande (fichier stop) ou après une période sans requête. Il tourne
# dans l'environnement qui a lancé le lab, donc voit ses processus. Les autres environnements ne partagent que le
# système de fichiers : ils lui parlent par des fichiers de run/ (stop, last-request, battement watch.beat).
STOP_FILE="$RUN_DIR/stop"
LAST_REQUEST_FILE="$RUN_DIR/last-request"
WATCH_PID="$RUN_DIR/watch.pid"
WATCH_BEAT="$RUN_DIR/watch.beat"
LAB_IDLE_TIMEOUT="${LAB_IDLE_TIMEOUT:-14400}"
[[ "$LAB_IDLE_TIMEOUT" =~ ^[0-9]+$ ]] || LAB_IDLE_TIMEOUT=14400


# Faux serveur Qonto : son fichier PID est celui de dev/qonto-mock/serve.sh, qui le supprime même si le processus
# n'est pas visible d'ici ; on ne lui laisse donc la main que si le processus est visible ou le port fermé.
MOCK_PID="${QONTO_MOCK_VAR_DIR:-$MOCK_DIR/var}/server.pid"
stop_mock() {
    if pid_alive "$MOCK_PID" || ! port_open 127.0.0.1 "$QONTO_MOCK_HTTP_PORT"; then
        "$MOCK_DIR/serve.sh" stop
    fi
}

# Vrai si un surveillant tourne, même dans un autre environnement (son battement date de moins de 10 s)
watcher_alive() {
    pid_alive "$WATCH_PID" && return 0
    local beat
    beat="$(file_mtime "$WATCH_BEAT")" && [ $(($(date +%s) - beat)) -lt 10 ]
}

# Lance le surveillant en arrière-plan, sauf s'il tourne déjà
start_watcher() {
    if watcher_alive; then
        echo "✅ Surveillant déjà lancé"
        return 0
    fi
    rm -f "$STOP_FILE"
    touch "$LAST_REQUEST_FILE"
    setsid nohup "$LAB_DIR/lib/watch.sh" < /dev/null >> "$LOG_DIR/watch.log" 2>&1 &
    for _ in $(seq 1 20); do
        pid_alive "$WATCH_PID" && break
        sleep 0.1
    done
    if [ "$LAB_IDLE_TIMEOUT" -gt 0 ]; then
        echo "👁️  Surveillant lancé : arrêt automatique après $LAB_IDLE_TIMEOUT s sans requête (LAB_IDLE_TIMEOUT)"
    else
        echo "👁️  Surveillant lancé : arrêt automatique sur inactivité désactivé (LAB_IDLE_TIMEOUT=0)"
    fi
}

# Ports du lab, séparés par des espaces
lab_ports() {
    local ports=("$LAB_HTTP_PORT" "$LAB_DB_PORT")
    ports+=("$QONTO_MOCK_HTTP_PORT")
    [ "$QONTO_MOCK_PROXY_PORT" = "0" ] || ports+=("$QONTO_MOCK_PROXY_PORT")
    echo "${ports[*]}"
}

# Affiche les ports du lab qui répondent encore ; échoue s'il n'y en a aucun
lab_open_ports() {
    local port open=()
    for port in $(lab_ports); do
        if port_open 127.0.0.1 "$port"; then
            open+=("$port")
        fi
    done
    [ "${#open[@]}" -gt 0 ] || return 1
    echo "${open[*]}"
}

# Attend jusqu'à $1 secondes que tous les ports du lab soient fermés
lab_wait_closed() {
    local i
    for ((i = 0; i < $1 * 2; i++)); do
        lab_open_ports > /dev/null || return 0
        sleep 0.5
    done
    ! lab_open_ports > /dev/null
}

# Supprime les fichiers PID dont le port est fermé. Jamais un PID dont le port répond encore : le processus tourne
# alors ailleurs et le fichier reste le seul indice.
lab_clean_pid_files() {
    port_open 127.0.0.1 "$LAB_HTTP_PORT" || rm -f "$PHP_PID"
    port_open 127.0.0.1 "$LAB_DB_PORT" || rm -f "$MARIADB_PID"
}

# Commandes à lancer dans un terminal de la machine hôte pour trouver et arrêter les processus du lab
lab_host_commands() {
    local ports
    ports="$(lab_ports | tr ' ' '|')"
    echo "     ss -ltnp | grep -E ':($ports) '    # pour voir les processus"
    # Commande prête à copier : tue tous les PID qui écoutent sur les ports du lab (serveur web PHP et ses workers,
    # MariaDB, faux serveur), par un kill simple (MariaDB s'arrête proprement)
    printf '     kill $(ss -ltnp | grep -E '"'"':(%s) '"'"' | grep -o "pid=[0-9]*" | cut -d= -f2 | sort -u)\n' "$ports"
    echo "     dev/lab/down.sh    # puis, pour nettoyer"
}

# Arrête ce qui peut l'être depuis cet environnement : serveur web (PID visible), MariaDB (par le socket, partagé
# entre environnements, sinon par son PID) et faux serveur Qonto. Ne supprime aucun fichier PID : voir lab_clean_pid_files.
stop_lab_local() {
    if pid_alive "$PHP_PID"; then
        echo "🛑 Arrêt du serveur web"
        kill "$(cat "$PHP_PID")" 2> /dev/null || true
    fi
    if [ -S "$DB_SOCKET" ] || pid_alive "$MARIADB_PID"; then
        mariadb_env
        if "$MARIADB_DIR/bin/mariadb-admin" --no-defaults --socket="$DB_SOCKET" --user="$(id -un)" shutdown 2> /dev/null; then
            echo "🛑 Arrêt de MariaDB"
        elif pid_alive "$MARIADB_PID"; then
            echo "🛑 Arrêt de MariaDB (kill)"
            kill "$(cat "$MARIADB_PID")" 2> /dev/null || true
        fi
    fi
    stop_mock
}

# Les archives MariaDB sont liées à libcrypt.so.1, absent des distributions récentes (Fedora, Arch...) qui n'ont
# que libcrypt.so.2. mariadbd n'utilise que crypt@XCRYPT_2.0, que libcrypt.so.2 fournit : un lien
# libcrypt.so.1 -> libcrypt.so.2 dans un dossier privé suffit, sans rien installer sur le système.
# Le lien est recréé à chaque lancement : le chemin de la bibliothèque diffère entre l'hôte et un bac à sable Flatpak.
mariadb_env() {
    if ! ldd "$MARIADB_DIR/bin/mariadbd" 2>/dev/null | grep -q 'libcrypt\.so\.1 => not found'; then
        return 0
    fi
    local libcrypt2="" dir
    for dir in /usr/lib64 /usr/lib/x86_64-linux-gnu /lib/x86_64-linux-gnu /usr/lib /lib64; do
        if [ -e "$dir/libcrypt.so.2" ]; then
            libcrypt2="$dir/libcrypt.so.2"
            break
        fi
    done
    if [ -z "$libcrypt2" ]; then
        echo "❌ Erreur : ni libcrypt.so.1 ni libcrypt.so.2 n'ont été trouvés, MariaDB ne peut pas démarrer."
        exit 1
    fi
    mkdir -p "$RUN_DIR/lib-compat"
    ln -sfn "$libcrypt2" "$RUN_DIR/lib-compat/libcrypt.so.1"
    export LD_LIBRARY_PATH="$RUN_DIR/lib-compat${LD_LIBRARY_PATH:+:$LD_LIBRARY_PATH}"
}

# Client MariaDB connecté en administrateur par le socket (authentification unix_socket, sans mot de passe)
db_admin() {
    "$MARIADB_DIR/bin/mariadb" --no-defaults --socket="$DB_SOCKET" --user="$(id -un)" "$@"
}

# Vrai si MariaDB répond par le socket du lab (le socket est partagé entre environnements, contrairement aux PID)
db_ping() {
    "$MARIADB_DIR/bin/mariadb-admin" --no-defaults --socket="$DB_SOCKET" --user="$(id -un)" ping > /dev/null 2>&1
}
