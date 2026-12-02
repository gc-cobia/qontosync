<?php
/**
 * Démarrage de PHPStan pour QontoSync (voir dev/checks/phpstan.neon). Ce fichier n'est jamais exécuté par Dolibarr.
 *
 * Dolibarr définit ces constantes dans filefunc.inc.php à l'intérieur de conditions, que PHPStan ne retient
 * pas en lisant les sources. Les définir ici permet aussi à PHPStan de résoudre les inclusions de la forme
 * require_once DOL_DOCUMENT_ROOT.'/core/lib/...' vers les sources de dev/dolibarr/htdocs.
 * Leurs valeurs réelles dépendent de l'installation : elles sont déclarées dynamiques dans dev/checks/phpstan.neon
 * (dynamicConstantNames) pour que PHPStan ne raisonne pas sur les valeurs fictives ci-dessous.
 */

define('DOL_DOCUMENT_ROOT', dirname(__DIR__).'/dolibarr/htdocs');
define('DOL_URL_ROOT', '/dolibarr');
define('DOL_DATA_ROOT', '/var/lib/dolibarr/documents');
