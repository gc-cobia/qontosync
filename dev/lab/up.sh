#!/bin/bash
# Démarre le lab de test local : Dolibarr + EInvoicing + QontoSync, sans conteneur ni installation système.
#   - base : MariaDB de dev/tools/mariadb/ (dev/setup/fetch-tools.sh mariadb), lancé sous l'utilisateur courant ;
#   - web : serveur intégré de PHP (dev/php/php -S, voir dev/setup/fetch-php.sh) ;
#   - Dolibarr et EInvoicing : copies des miroirs dev/dolibarr/ et dev/einvoicing/ (dev/setup/sync-refs.py) ;
#   - QontoSync : copie de ce dépôt, refaite à chaque lancement (relancer le script après une modification) ;
#   - API Qonto : par défaut le faux serveur de dev/qonto-mock/ (fausse base, identifiants déjà saisis, comptes
#     bancaires créés), que Dolibarr joint par son proxy (MAIN_PROXY_*) sans modification du module.
# Tout l'état est dans dev/lab/var/ (ignoré par git). Chaque étape est sautée si elle est déjà faite :
# relancer le script recopie QontoSync et redémarre seulement ce qui est arrêté.
#
# Usage :
#   dev/lab/up.sh               démarre (et installe au premier lancement), branché sur le faux serveur Qonto
#   dev/lab/up.sh --real-qonto  démarre sans le faux serveur : vraie API Qonto, identifiants à saisir dans QontoSync
#   dev/lab/up.sh --reset       arrête le lab, supprime dev/lab/var/ et réinstalle tout (nouvelle copie de Dolibarr)
#   dev/lab/down.sh             arrête le lab (et le faux serveur Qonto)
#
# Variables d'environnement : LAB_HTTP_PORT (8091), LAB_DB_PORT (33306), LAB_LANG (fr_FR),
# LAB_ADMIN_LOGIN (admin), LAB_ADMIN_PASS (admin), QONTO_MOCK_HTTP_PORT (8092), QONTO_MOCK_PROXY_PORT (8093),
# LAB_IDLE_TIMEOUT (14400 : secondes sans requête web avant l'arrêt automatique du lab, 0 pour désactiver).
# Tous les serveurs n'écoutent que sur 127.0.0.1.
#
# Arrêt depuis n'importe quel environnement : up.sh lance aussi un surveillant (lib/watch.sh) qui arrête le lab
# quand dev/lab/down.sh le lui demande (fichier var/run/stop) ou après LAB_IDLE_TIMEOUT s sans requête. Un lab déjà
# lancé depuis un autre environnement (PID invisibles, ports ouverts) est reconnu et n'est jamais relancé en double.
set -euo pipefail

# shellcheck source=lib/common.sh
source "$(dirname "${BASH_SOURCE[0]}")/lib/common.sh"

RESET=0
QONTO_MODE=mock
while [ $# -gt 0 ]; do
    case "$1" in
        --reset)      RESET=1; shift ;;
        --real-qonto) QONTO_MODE=real; shift ;;
        -h|--help)    sed -n '2,25p' "${BASH_SOURCE[0]}"; exit 0 ;;
        *) echo "❌ Option inconnue : $1"; exit 1 ;;
    esac
done

# 1. Prérequis : tout est fourni par les scripts de dev/setup/
if [ ! -x "$PHP_BIN" ]; then
    echo "❌ Erreur : PHP local absent. Lancez : dev/setup/fetch-php.sh"
    exit 1
fi
if [ ! -x "$MARIADB_DIR/bin/mariadbd" ]; then
    echo "❌ Erreur : MariaDB absent. Lancez : dev/setup/fetch-tools.sh mariadb"
    exit 1
fi
if [ ! -f "$DEV_DIR/dolibarr/htdocs/main.inc.php" ] || [ ! -f "$DEV_DIR/einvoicing/core/modules/modEInvoicing.class.php" ]; then
    echo "❌ Erreur : miroirs Dolibarr / EInvoicing absents. Lancez : python3 dev/setup/sync-refs.py"
    exit 1
fi

if [ "$RESET" -eq 1 ]; then
    "$LAB_DIR/down.sh"
    echo "🗑️  Suppression de $VAR_DIR"
    rm -rf "$VAR_DIR"
fi

mkdir -p "$RUN_DIR" "$LOG_DIR" "$DOLI_DOCUMENTS" "$VAR_DIR/sessions"
mariadb_env

# 2. MariaDB : initialisation au premier lancement, puis démarrage
if [ ! -d "$DB_DATA_DIR/mysql" ]; then
    echo "⚙️  Initialisation de la base MariaDB..."
    # Administrateur authentifié par le socket Unix (unix_socket) : aucun compte sans mot de passe sur le port TCP
    "$MARIADB_DIR/scripts/mariadb-install-db" --no-defaults --basedir="$MARIADB_DIR" --datadir="$DB_DATA_DIR" \
        --user="$(id -un)" --auth-root-authentication-method=socket --auth-root-socket-user="$(id -un)" \
        --skip-test-db --skip-name-resolve > "$LOG_DIR/mariadb-install-db.log" 2>&1 \
        || { echo "❌ Erreur : initialisation de MariaDB échouée, voir $LOG_DIR/mariadb-install-db.log"; exit 1; }
fi

# Un lab lancé depuis un autre environnement (terminal normal ou VS Code Flatpak) a des PID invisibles d'ici, mais ses
# ports répondent : on ne lance alors rien de plus (jamais un second MariaDB sur le même dossier de données)
FOREIGN=0
if pid_alive "$MARIADB_PID"; then
    echo "✅ MariaDB tourne déjà (port $LAB_DB_PORT)"
elif port_open 127.0.0.1 "$LAB_DB_PORT" && db_ping; then
    FOREIGN=1
    echo "✅ MariaDB tourne déjà (port $LAB_DB_PORT), lancé depuis un autre environnement : pas de second MariaDB"
else
    if port_in_use "$LAB_DB_PORT"; then
        echo "❌ Erreur : le port $LAB_DB_PORT est déjà utilisé. Choisissez-en un autre avec LAB_DB_PORT=..."
        exit 1
    fi
    echo "🚀 Démarrage de MariaDB (127.0.0.1:$LAB_DB_PORT)..."
    setsid "$MARIADB_DIR/bin/mariadbd" --no-defaults --basedir="$MARIADB_DIR" --datadir="$DB_DATA_DIR" \
        --port="$LAB_DB_PORT" --bind-address=127.0.0.1 --socket="$DB_SOCKET" --pid-file="$MARIADB_PID" \
        --log-error="$LOG_DIR/mariadb.log" --skip-name-resolve \
        --character-set-server=utf8mb4 --collation-server=utf8mb4_unicode_ci \
        < /dev/null > /dev/null 2>&1 &
    for _ in $(seq 1 60); do
        if db_ping; then
            break
        fi
        sleep 0.5
    done
    if ! pid_alive "$MARIADB_PID"; then
        echo "❌ Erreur : MariaDB n'a pas démarré, voir $LOG_DIR/mariadb.log"
        exit 1
    fi
fi

# Base et compte de Dolibarr. Le mot de passe est tiré au hasard une fois et gardé dans var/ (lu aussi par conf.php).
DB_PASS_FILE="$VAR_DIR/db-password"
if [ ! -s "$DB_PASS_FILE" ]; then
    (umask 077; head -c 18 /dev/urandom | od -An -tx1 | tr -d ' \n' > "$DB_PASS_FILE")
fi
DB_PASS="$(cat "$DB_PASS_FILE")"
db_admin <<SQL
CREATE DATABASE IF NOT EXISTS \`$LAB_DB_NAME\` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE USER IF NOT EXISTS '$LAB_DB_USER'@'127.0.0.1' IDENTIFIED BY '$DB_PASS';
GRANT ALL PRIVILEGES ON \`$LAB_DB_NAME\`.* TO '$LAB_DB_USER'@'127.0.0.1';
SQL

# QontoSync dans custom/qontosync/ : copie du dossier de travail, comme pour Dolibarr et EInvoicing, avec les mêmes
# exclusions que dev/packager.sh. Le lab contient ainsi des fichiers à leur place réelle, comme une vraie
# installation, et rien de ce qu'il écrit n'atteint le dépôt. La copie est refaite à chaque lancement :
# relancer up.sh suffit pour prendre en compte une modification du code.
copy_module() {
    local target="$DOLI_HTDOCS/custom/qontosync"
    rm -rf "$target"
    mkdir -p "$target"
    tar -C "$REPO_DIR" \
        --exclude=./dev --exclude=./.git --exclude=./.agents --exclude=./.claude \
        --exclude=./AGENTS.md --exclude=./.gitignore --exclude='./*.zip' \
        --exclude=.DS_Store --exclude=Thumbs.db \
        -cf - . | tar -x -C "$target"
}

# 3. Arborescence Dolibarr : copie du miroir (l'installation écrit dans conf/ et le miroir est remplacé
#    en bloc par sync-refs.py), EInvoicing copié une fois, QontoSync recopié à chaque lancement
if [ ! -f "$DOLI_HTDOCS/main.inc.php" ]; then
    echo "📦 Copie de Dolibarr et d'EInvoicing depuis les miroirs..."
    mkdir -p "$DOLI_DIR"
    cp -a "$DEV_DIR/dolibarr/htdocs" "$DOLI_DIR/"
    mkdir -p "$DOLI_HTDOCS/custom"
    cp -a "$DEV_DIR/einvoicing" "$DOLI_HTDOCS/custom/einvoicing"
fi
echo "📦 Copie de QontoSync dans custom/qontosync"
copy_module

DOLI_CONF="$DOLI_HTDOCS/conf/conf.php"
if [ ! -s "$DOLI_CONF" ]; then
    echo "📝 Écriture de conf/conf.php"
    (umask 077; cat > "$DOLI_CONF" <<PHP
<?php
// Généré par dev/lab/up.sh pour le lab local (127.0.0.1 uniquement)
\$dolibarr_main_url_root='http://127.0.0.1:$LAB_HTTP_PORT';
\$dolibarr_main_document_root='$DOLI_HTDOCS';
\$dolibarr_main_url_root_alt='/custom';
\$dolibarr_main_document_root_alt='$DOLI_HTDOCS/custom';
\$dolibarr_main_data_root='$DOLI_DOCUMENTS';
\$dolibarr_main_db_host='127.0.0.1';
\$dolibarr_main_db_port='$LAB_DB_PORT';
\$dolibarr_main_db_name='$LAB_DB_NAME';
\$dolibarr_main_db_prefix='llx_';
\$dolibarr_main_db_user='$LAB_DB_USER';
\$dolibarr_main_db_pass='$DB_PASS';
\$dolibarr_main_db_type='mysqli';
\$dolibarr_main_db_character_set='utf8mb4';
\$dolibarr_main_db_collation='utf8mb4_unicode_ci';
\$dolibarr_main_authentication='dolibarr';
\$dolibarr_main_instance_unique_id='$(head -c 16 /dev/urandom | od -An -tx1 | tr -d ' \n')';
\$dolibarr_main_force_https='0';
\$dolibarr_main_prod='0';
\$dolibarr_main_distrib='standard';
PHP
    )
fi

# 4. Installation de Dolibarr en ligne de commande (étapes 2 et 5 de l'installeur), si la base est vide
if [ -z "$(db_admin --skip-column-names -e "SHOW TABLES FROM \`$LAB_DB_NAME\` LIKE 'llx_const'")" ]; then
    echo "⚙️  Installation de Dolibarr (tables, données de référence, compte $LAB_ADMIN_LOGIN)..."
    INSTALL_LOG="$LOG_DIR/dolibarr-install.log"
    (
        cd "$DOLI_HTDOCS/install"
        "$PHP_BIN" step2.php set "$LAB_LANG"
        "$PHP_BIN" step5.php 0 0 "$LAB_LANG" set "$LAB_ADMIN_LOGIN" "$LAB_ADMIN_PASS" "$LAB_ADMIN_PASS" 1
    ) > "$INSTALL_LOG" 2>&1 \
        || { echo "❌ Erreur : installation de Dolibarr échouée, voir $INSTALL_LOG"; exit 1; }
fi

# 5. Faux serveur Qonto (ou rien avec --real-qonto). Le serveur web fait confiance aux certificats du système et à
#    l'autorité du faux serveur, qui signe ses certificats pour les noms d'hôte de l'API Qonto.
if [ "$QONTO_MODE" = mock ]; then
    if ! pid_alive "$MOCK_PID" && port_open 127.0.0.1 "$QONTO_MOCK_HTTP_PORT"; then
        FOREIGN=1
        echo "✅ Faux serveur Qonto déjà lancé (port $QONTO_MOCK_HTTP_PORT), depuis un autre environnement : pas de second serveur"
    else
        MOCK_OUT="$("$MOCK_DIR/serve.sh" start)" || { echo "$MOCK_OUT"; exit 1; }
        echo "${MOCK_OUT%%$'\n'*}"
    fi
else
    stop_mock
fi
build_ca_bundle() {
    local system_bundle="" candidate
    for candidate in /etc/pki/tls/certs/ca-bundle.crt /etc/ssl/certs/ca-certificates.crt /etc/ssl/cert.pem /etc/ssl/ca-bundle.pem; do
        if [ -s "$candidate" ]; then
            system_bundle="$candidate"
            break
        fi
    done
    : > "$CA_BUNDLE.tmp"
    if [ -n "$system_bundle" ]; then
        cat "$system_bundle" >> "$CA_BUNDLE.tmp"
    fi
    # Avec --real-qonto, l'autorité du faux serveur n'est plus reconnue
    if [ "$QONTO_MODE" = mock ] && [ -s "$MOCK_CA" ]; then
        { echo; cat "$MOCK_CA"; } >> "$CA_BUNDLE.tmp"
    fi
    mv "$CA_BUNDLE.tmp" "$CA_BUNDLE"
}
build_ca_bundle

# 6. Configuration de base, activation des modules (sans effet s'ils sont déjà actifs) et accès à l'API Qonto
LAB_QONTO_MODE="$QONTO_MODE" LAB_QONTO_MOCK_DATA="$MOCK_DIR/data" LAB_QONTO_MOCK_PROXY_PORT="$QONTO_MOCK_PROXY_PORT" \
    "$PHP_BIN" "$LAB_DIR/lib/configure.php" "$DOLI_HTDOCS" "$LAB_ADMIN_LOGIN" modBanque modQontosync modEInvoicing \
    2> "$LOG_DIR/configure.log" \
    || { echo "❌ Erreur : configuration de Dolibarr échouée, voir aussi $LOG_DIR/configure.log"; exit 1; }
echo "$QONTO_MODE" > "$QONTO_MODE_FILE"

# 7. Serveur web
if pid_alive "$PHP_PID"; then
    echo "✅ Serveur web déjà lancé"
elif port_open 127.0.0.1 "$LAB_HTTP_PORT"; then
    FOREIGN=1
    echo "✅ Serveur web déjà lancé (port $LAB_HTTP_PORT), depuis un autre environnement : pas de second serveur"
else
    if port_in_use "$LAB_HTTP_PORT"; then
        echo "❌ Erreur : le port $LAB_HTTP_PORT est déjà utilisé. Choisissez-en un autre avec LAB_HTTP_PORT=..."
        exit 1
    fi
    echo "🚀 Démarrage du serveur web (http://127.0.0.1:$LAB_HTTP_PORT)..."
    PHP_CLI_SERVER_WORKERS=4 setsid "$PHP_BIN" \
        -d memory_limit=512M -d max_execution_time=300 \
        -d upload_max_filesize=32M -d post_max_size=32M \
        -d date.timezone=Europe/Paris \
        -d session.save_path="$VAR_DIR/sessions" \
        -d display_errors=0 -d log_errors=1 -d error_log="$LOG_DIR/php-error.log" \
        -d auto_prepend_file="$LAB_DIR/lib/server-prepend.php" \
        -d curl.cainfo="$CA_BUNDLE" -d openssl.cafile="$CA_BUNDLE" \
        -S "127.0.0.1:$LAB_HTTP_PORT" -t "$DOLI_HTDOCS" \
        < /dev/null > "$LOG_DIR/php-server.log" 2>&1 &
    echo $! > "$PHP_PID"
    for _ in $(seq 1 20); do
        port_in_use "$LAB_HTTP_PORT" && break
        sleep 0.25
    done
    if ! pid_alive "$PHP_PID" || ! port_in_use "$LAB_HTTP_PORT"; then
        echo "❌ Erreur : le serveur web n'a pas démarré, voir $LOG_DIR/php-server.log"
        exit 1
    fi
fi

# 8. Surveillant : arrête le lab sur demande de down.sh ou après LAB_IDLE_TIMEOUT s sans requête (lib/watch.sh)
if [ "$FOREIGN" -eq 0 ]; then
    start_watcher
else
    echo
    echo "ℹ️  Le lab (ou une partie) tourne déjà depuis un autre environnement (terminal normal ou VS Code Flatpak) : ses"
    echo "   processus ne sont pas visibles d'ici, rien n'a été relancé et aucun surveillant n'a été ajouté."
    if watcher_alive; then
        echo "   dev/lab/down.sh peut l'arrêter : le surveillant de cet environnement répond."
    else
        echo "   Sans surveillant, pour l'arrêter, dans un terminal de la machine hôte :"
        lab_host_commands
    fi
fi

echo
echo "🎉 Lab prêt : http://127.0.0.1:$LAB_HTTP_PORT  (identifiants : $LAB_ADMIN_LOGIN / $LAB_ADMIN_PASS)"
echo "   Base : 127.0.0.1:$LAB_DB_PORT, $LAB_DB_NAME / $LAB_DB_USER (mot de passe dans $DB_PASS_FILE)"
if [ "$QONTO_MODE" = mock ]; then
    echo "   API Qonto : faux serveur (dev/qonto-mock/, pilotage http://127.0.0.1:$QONTO_MOCK_HTTP_PORT/__mock/...)"
else
    echo "   API Qonto : réelle (identifiants à saisir dans la configuration de QontoSync)"
fi
echo "   Logs : $LOG_DIR    Arrêt : dev/lab/down.sh"
