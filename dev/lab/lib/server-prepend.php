<?php
/*
 * QontoSync lab : chargé avant chaque requête du serveur intégré de PHP (auto_prepend_file, voir dev/lab/up.sh).
 * Ce serveur ne définit pas QUERY_STRING quand l'URL n'a pas de paramètres, alors qu'Apache et PHP-FPM la
 * définissent toujours : sans cela, main.inc.php de Dolibarr remplit le log d'avertissements à chaque page.
 */
if (!isset($_SERVER['QUERY_STRING'])) {
	$_SERVER['QUERY_STRING'] = '';
}
