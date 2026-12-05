#!/bin/bash
# Arrête le lab de test local (serveur web PHP, MariaDB et faux serveur Qonto) démarré par dev/lab/up.sh.
# Les données restent dans dev/lab/var/ : dev/lab/up.sh relance le lab tel quel.
#
# Marche depuis n'importe quel environnement (terminal normal ou VS Code Flatpak, dont les PID sont séparés) :
#   - il demande l'arrêt au surveillant (lib/watch.sh) par le fichier var/run/stop ;
#   - il arrête lui-même ce qu'il voit : processus par PID, MariaDB par son socket (partagé) ;
#   - il n'annonce « Lab arrêté » que si les ports sont réellement fermés, sinon il explique quoi faire (code 1).
set -euo pipefail

# shellcheck source=lib/common.sh
source "$(dirname "${BASH_SOURCE[0]}")/lib/common.sh"

# Demande d'arrêt au surveillant
if [ -d "$RUN_DIR" ]; then
    touch "$STOP_FILE"
fi
stop_lab_local

if ! lab_wait_closed 30; then
    watcher_alive || rm -f "$STOP_FILE"
    echo "⚠️  Le lab répond encore sur le(s) port(s) $(lab_open_ports) : il tourne sans doute dans un autre environnement"
    echo "   (terminal normal ou VS Code Flatpak) sans surveillant, et ses processus ne sont pas visibles d'ici."
    echo "   Dans un terminal de la machine hôte :"
    lab_host_commands
    exit 1
fi

lab_clean_pid_files
# Laisse le surveillant finir (il supprime le fichier stop), pour qu'un up.sh immédiat en lance un nouveau
for _ in $(seq 1 20); do
    watcher_alive || break
    sleep 0.5
done
watcher_alive || rm -f "$STOP_FILE"

echo "✅ Lab arrêté"
