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
    (exec 3<>"/dev/tcp/127.0.0.1/$1") 2>/dev/null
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
