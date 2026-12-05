#!/bin/bash
# Surveillant du lab de test local, lancé en arrière-plan par dev/lab/up.sh (journal : var/log/watch.log).
# Il tourne dans le même environnement que le serveur web et MariaDB qu'up.sh a lancés, donc voit leurs processus,
# ce que down.sh ne peut pas toujours faire (terminal normal et VS Code Flatpak ont des PID séparés, mais le
# même système de fichiers). Toutes les 2 s, il arrête le lab (serveur web, MariaDB, faux serveur) puis s'arrête :
#   - quand le fichier var/run/stop existe (créé par down.sh) ;
#   - quand le serveur web et MariaDB ne répondent plus ;
#   - quand aucune requête web n'est arrivée depuis LAB_IDLE_TIMEOUT secondes (14400 par défaut, 0 pour désactiver) :
#     lib/server-prepend.php met à jour var/run/last-request à chaque requête.
# Un seul surveillant à la fois. Son battement (var/run/watch.beat) prouve aux autres environnements qu'il vit.
set -euo pipefail

# shellcheck source=common.sh
source "$(dirname "${BASH_SOURCE[0]}")/common.sh"

log() {
    echo "$(date '+%F %T') $*"
}

mkdir -p "$RUN_DIR" "$LOG_DIR"
if pid_alive "$WATCH_PID" && [ "$(cat "$WATCH_PID")" != "$$" ]; then
    log "un surveillant tourne déjà (PID $(cat "$WATCH_PID"))"
    exit 0
fi
echo $$ > "$WATCH_PID"
trap 'rm -f "$WATCH_PID" "$WATCH_BEAT"; log "surveillant terminé"' EXIT
trap 'exit 0' TERM INT

START_TIME="$(date +%s)"
php_pid=""
log "surveillant lancé (PID $$, inactivité max : $LAB_IDLE_TIMEOUT s)"

while true; do
    touch "$WATCH_BEAT" 2> /dev/null || true
    # PID du serveur web, retenu au cas où son fichier serait supprimé (par un ancien down.sh, par exemple)
    if [ -s "$PHP_PID" ]; then
        php_pid="$(cat "$PHP_PID")"
    fi
    reason=""
    if [ -e "$STOP_FILE" ]; then
        reason="demande d'arrêt (fichier stop)"
    elif ! port_open 127.0.0.1 "$LAB_HTTP_PORT" && ! port_open 127.0.0.1 "$LAB_DB_PORT"; then
        reason="serveur web et MariaDB déjà arrêtés"
    elif [ "$LAB_IDLE_TIMEOUT" -gt 0 ]; then
        last="$(file_mtime "$LAST_REQUEST_FILE" || echo "$START_TIME")"
        idle=$(($(date +%s) - last))
        if [ "$idle" -ge "$LAB_IDLE_TIMEOUT" ]; then
            reason="inactivité : aucune requête depuis $idle s (LAB_IDLE_TIMEOUT=$LAB_IDLE_TIMEOUT)"
        fi
    fi
    if [ -n "$reason" ]; then
        log "arrêt du lab : $reason"
        if [ -n "$php_pid" ] && [ ! -e "$PHP_PID" ]; then
            echo "$php_pid" > "$PHP_PID"
        fi
        stop_lab_local
        lab_wait_closed 30 || log "ports encore ouverts : $(lab_open_ports)"
        lab_clean_pid_files
        rm -f "$STOP_FILE"
        break
    fi
    sleep 2 &
    wait $! || true
done
