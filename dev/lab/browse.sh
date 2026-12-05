#!/bin/bash
# Ouvre une page du lab dans un navigateur headless (Chromium de dev/tools/, piloté par Playwright), connecté en
# administrateur, en fait une capture d'écran et relève ce qui s'est mal passé : erreurs et avertissements de la
# console JavaScript, exceptions, requêtes en échec ou en erreur HTTP, nouvelles lignes de dev/lab/var/log/php-error.log.
# Des actions (clic, saisie, attente, JavaScript, captures intermédiaires) peuvent être enchaînées, dans l'ordre donné.
#
# Usage :
#   dev/lab/browse.sh PAGE [options] [actions]
#   PAGE : chemin dans le lab (custom/qontosync/reconciliation.php?id=1) ou URL complète
#
# Options :
#   -o, --out FICHIER    capture finale (défaut : dev/lab/var/screenshots/<page>.png)
#   --full               capture de toute la hauteur de la page, pas seulement de la fenêtre
#   --size LxH           taille de la fenêtre (défaut 1440x900)
#   --element SÉL        capture finale limitée à l'élément désigné par le sélecteur
#   --dark               préférence de thème sombre (prefers-color-scheme: dark)
#   --no-shot            pas de capture finale
#   --no-login           ne pas se connecter (page de connexion, pages publiques)
#   --text [SÉL]         affiche le texte visible de la page (ou de l'élément) à la fin
#   --html [SÉL]         affiche le HTML de la page (ou de l'élément) à la fin
#   --timeout SECONDES   délai maximal de chaque étape (défaut 30)
#
# Actions, exécutées dans l'ordre, chacune répétable (SÉL : sélecteur Playwright, CSS ou text=..., etc.) :
#   --click SÉL          clique sur l'élément
#   --fill SÉL=VALEUR    remplit un champ
#   --select SÉL=VALEUR  choisit une option d'une liste (valeur ou libellé)
#   --press TOUCHE       appuie sur une touche (Enter, Escape...)
#   --wait SÉL           attend que l'élément soit visible
#   --wait-ms N          attend N millisecondes
#   --eval JS            évalue une expression JavaScript dans la page et affiche le résultat (JSON)
#   --goto PAGE          ouvre une autre page
#   --shot NOM           capture intermédiaire dans dev/lab/var/screenshots/NOM.png
#
# Après chaque navigation et chaque action, le script attend que le réseau soit calme (requêtes AJAX terminées).
# La session est gardée dans dev/lab/var/browser/ : la connexion n'est refaite que si elle a expiré.
# Code de sortie : 0 si la page s'est affichée (même avec des erreurs relevées), 1 sinon.
#
# Prérequis : dev/setup/fetch-tools.sh browser, et le lab démarré (dev/lab/up.sh) pour les pages du lab.
set -euo pipefail

# shellcheck source=lib/common.sh
source "$(dirname "${BASH_SOURCE[0]}")/lib/common.sh"

case "${1:-}" in
    ""|-h|--help) sed -n '2,38p' "${BASH_SOURCE[0]}"; exit 0 ;;
esac

BROWSER_PYTHON="$DEV_DIR/tools/playwright/bin/python"
CHROME_BIN="$DEV_DIR/tools/chrome-headless-shell/chrome-headless-shell"
if [ ! -x "$BROWSER_PYTHON" ] || [ ! -x "$CHROME_BIN" ]; then
    echo "❌ Erreur : navigateur headless absent. Lancez : dev/setup/fetch-tools.sh browser"
    exit 1
fi
# Page du lab (pas une URL complète) : le lab doit tourner
if [[ ! "$1" =~ ^https?:// ]] && ! port_in_use "$LAB_HTTP_PORT"; then
    echo "❌ Erreur : le lab ne répond pas sur le port $LAB_HTTP_PORT. Lancez : dev/lab/up.sh"
    exit 1
fi
# Chromium prend ses bibliothèques sur le système : un manque donnerait sinon une erreur peu lisible de Playwright
if ldd "$CHROME_BIN" 2>/dev/null | grep -q 'not found'; then
    echo "❌ Erreur : bibliothèques système manquantes pour Chromium :" \
        "$(ldd "$CHROME_BIN" | awk '/not found/ {print $1}' | sort -u | paste -sd ' ')"
    echo "   Lancez dev/setup/fetch-tools.sh browser pour le diagnostic et les paquets à installer."
    exit 1
fi

# Polices Liberation de dev/tools/fonts/, installées par fetch-tools.sh seulement si le système n'en a aucune
if [ -f "$DEV_DIR/tools/fonts/fonts.conf" ]; then
    export FONTCONFIG_FILE="$DEV_DIR/tools/fonts/fonts.conf"
fi

export LAB_HTTP_PORT LAB_ADMIN_LOGIN LAB_ADMIN_PASS
export BROWSE_CHROME="$CHROME_BIN"
export BROWSE_VAR_DIR="$VAR_DIR"
export BROWSE_PHP_ERROR_LOG="$LOG_DIR/php-error.log"
exec "$BROWSER_PYTHON" -I "$LAB_DIR/lib/browse.py" "$@"
