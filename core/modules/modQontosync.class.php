<?php
/*
 * QontoSync dolibarr module 
 * @file       core/modules/modQontosync.class.php
 * @author     Gaëtan COURTOIS
 * @license    GPLv3
 */

if (!defined('DOL_DOCUMENT_ROOT')) {
    http_response_code(403);
    exit('Access Forbidden');
}

include_once DOL_DOCUMENT_ROOT.'/core/modules/DolibarrModules.class.php';

/**
 * Description and activation class for module Qontosync
 */
class modQontosync extends DolibarrModules
{
	/**
	 * Constructor. Define names, constants, directories, boxes, permissions
	 *
	 * @param DoliDB $db Database handler
	 */
	public function __construct($db)
	{
		global $langs, $conf;

		$this->db = $db;
		$this->numero = 424019;
		$this->rights_class = 'qontosync';
		$this->family = 'financial';
		$this->module_position = '50';
		$this->name = preg_replace('/^mod/i', '', get_class($this));
		$this->description = "Manual bank reconciliation module between Qonto API and Dolibarr, and Qonto provider for the EInvoicing module (supplier e-invoices reception).";
		$this->version = '1.5';
		$this->const_name = 'MAIN_MODULE_'.strtoupper($this->name);
		$this->picto = 'qonto.svg@qontosync';

		// Data directories to create when module is enabled
		$this->dirs = array();

		// Config pages
		$this->config_page_url = array("setup.php@qontosync");

		// Dependencies
		// Only 'modBanque' is strictly required. Invoices and VAT are dynamically checked in the code.
		$this->depends = array('modBanque');
		$this->requiredby = array();
		$this->langfiles = array("qontosync@qontosync");

		// Prerequisites
		$this->phpmin = array(8, 2);
		$this->need_dolibarr_version = array(24, -3);
		$this->max_dolibarr_version = array(25, -3);
		// Changed to 1 because the module relies on JS (Select2, Modal boxes, UI interactions)
		$this->need_javascript_ajax = 1;

		// Define some features supported by module (triggers, login, substitutions, menus, css, etc...)
		$this->module_parts = array(
			'triggers' => 1,
			'login' => 0,
			'substitutions' => 0,
			'menus' => 0,
			'tpl' => 0,
			'barcode' => 0,
			'models' => 0,
			'printing' => 0,
			'theme' => 0,
			'css' => array(),
			'js' => array(),
			'hooks' => array('einvoicingproviders'),
			'moduleforexternal' => 0,
			'websitetemplates' => 0,
			'captcha' => 0
			);

		// Constants
		$this->const = array(
			/**
			 * API Settings
			 */
		    // API configuration
			array('QONTOSYNC_API_KEY', 'chaine', '', 'Qonto API Key', 0),
			array('QONTOSYNC_SLUG', 'chaine', '', 'Qonto Login/Slug', 0),
			// Sandbox
			array('QONTOSYNC_SANDBOX', 'chaine', '0', 'Qonto Sandbox Mode', 0),
			array('QONTOSYNC_SANDBOX_TOKEN', 'chaine', '', 'Qonto Sandbox Token', 0),

			/**
			 * Reconciliation Settings
			 */
			// Payment mode
			array('QONTOSYNC_PM_TRANSFER', 'chaine', '', 'Payment Mode for Transfer', 0),
			array('QONTOSYNC_PM_CARD', 'chaine', '', 'Payment Mode for Card', 0),
			array('QONTOSYNC_PM_DD', 'chaine', '', 'Payment Mode for Direct Debit', 0),
			array('QONTOSYNC_PM_CHECK', 'chaine', '', 'Payment Mode for Check', 0),
			// Tolerance for bank matching (date +/7 days by default)
			array('QONTOSYNC_TOLERANCE_DAYS', 'chaine', '7', 'Tolerance in days for bank matching', 0),
			// Max history for unpaid documents (24 months by default)
			array('QONTOSYNC_MAX_MONTHS', 'chaine', '24', 'Max months of history to fetch for unpaid documents', 0),
			// Format for bank statement reference (num_releve)
			array('QONTOSYNC_STATEMENT_FORMAT', 'chaine', '{Y}-{m}', 'Format for bank statement reference', 0),
			// Hide linked transactions
			array('QONTOSYNC_HIDE_LINKED', 'chaine', '0', 'Hide already linked transactions by default', 0),
			// Badge color
			array('QONTOSYNC_BADGE_COLOR', 'chaine', '#1e40af', 'Badge color for linked transactions', 0),
			array('QONTOSYNC_BADGE_COLOR_DARK', 'chaine', '#1e3a8a', 'Badge color for linked transactions (dark mode)', 0),
		);

        // Permissions
		$this->rights = array();
		$this->rights_class = 'qontosync';
		
		$r = 0;

		// Reconciliation page & functions
		$r++;
		$this->rights[$r][0] = ($this->numero * 100) + 1;
		$this->rights[$r][1] = 'PermissionQontoSyncReconciliationRead';
		$this->rights[$r][2] = 'r';
		$this->rights[$r][3] = 0;
		$this->rights[$r][4] = 'reconciliation';
		$this->rights[$r][5] = 'read';

		$r++;
		$this->rights[$r][0] = ($this->numero * 100) + 2;
		$this->rights[$r][1] = 'PermissionQontoSyncReconciliationLink';
		$this->rights[$r][2] = 'w';
		$this->rights[$r][3] = 0;
		$this->rights[$r][4] = 'reconciliation';
		$this->rights[$r][5] = 'link';

		$r++;
		$this->rights[$r][0] = ($this->numero * 100) + 3;
		$this->rights[$r][1] = 'PermissionQontoSyncReconciliationUnlink';
		$this->rights[$r][2] = 'd';
		$this->rights[$r][3] = 0;
		$this->rights[$r][4] = 'reconciliation';
		$this->rights[$r][5] = 'unlink';

		$r++;
		$this->rights[$r][0] = ($this->numero * 100) + 4;
		$this->rights[$r][1] = 'PermissionQontoSyncReconciliationCreateVarious';
		$this->rights[$r][2] = 'w';
		$this->rights[$r][3] = 0;
		$this->rights[$r][4] = 'reconciliation';
		$this->rights[$r][5] = 'create_various';

		// Statements page & functions
		$r++;
		$this->rights[$r][0] = ($this->numero * 100) + 5;
		$this->rights[$r][1] = 'PermissionQontoSyncStatementsRead';
		$this->rights[$r][2] = 'r';
		$this->rights[$r][3] = 0;
		$this->rights[$r][4] = 'statements';
		$this->rights[$r][5] = 'read';

		$r++;
		$this->rights[$r][0] = ($this->numero * 100) + 6;
		$this->rights[$r][1] = 'PermissionQontoSyncStatementsImport';
		$this->rights[$r][2] = 'w';
		$this->rights[$r][3] = 0;
		$this->rights[$r][4] = 'statements';
		$this->rights[$r][5] = 'import';

		// Main menu entries
		$this->menu = array();
		$r = 0;
      
        $this->menu[$r] = array(
            'fk_menu'   => 'fk_mainmenu=bank',              
            'type'      => 'left',                          
            'mainmenu'  => 'bank',
            'leftmenu'  => 'qontosync_main',
            'url'       => '/qontosync/index.php',
            'langs'     => 'qontosync@qontosync',           
            'position'  => 2000,                            
            'enabled'   => "isModEnabled('qontosync')",     
            'perms'     => '$user->hasRight(\'qontosync\', \'reconciliation\', \'read\') || $user->hasRight(\'qontosync\', \'statements\', \'read\')',
            'target'    => '',
            'user'      => 2,                               
            'titre'     => 'QontoSync',
            'prefix'    => img_picto('', 'object_qonto.svg@qontosync', 'style="width: 16px; margin-right: 5px; vertical-align: text-bottom;"')
        );
        $r++;
        
        $this->menu[$r] = array(
            'fk_menu'   => 'fk_mainmenu=bank,fk_leftmenu=qontosync_main', 
            'type'      => 'left',
            'mainmenu'  => 'bank',
            'leftmenu'  => 'qontosync_reconciliation',
            'url'       => '/qontosync/reconciliation.php',
            'langs'     => 'banks',
            'position'  => 2001,
            'enabled'   => "isModEnabled('qontosync')",
            'perms'     => '$user->hasRight(\'qontosync\', \'reconciliation\', \'read\')',
            'target'    => '',
            'user'      => 2,
            'titre'     => 'Conciliation'
        );
        $r++;
        
        $this->menu[$r] = array(
            'fk_menu'   => 'fk_mainmenu=bank,fk_leftmenu=qontosync_main', 
            'type'      => 'left',
            'mainmenu'  => 'bank',
            'leftmenu'  => 'qontosync_statements',
            'url'       => '/qontosync/statements.php',
            'langs'     => 'banks',
            'position'  => 2002,
            'enabled'   => "isModEnabled('qontosync')",
            'perms'     => '$user->hasRight(\'qontosync\', \'statements\', \'read\')',
            'target'    => '',
            'user'      => 2,
            'titre'     => 'AccountStatements' 
        );
        $r++;

	}

	/**
	 * Function called when module is enabled.
	 *
	 * @param string $options Options when enabling module
	 * @return int 1 if OK, 0 if KO
	 */
	public function init($options = '')
	{
		global $conf, $langs;

		// Create extrafields
		include_once DOL_DOCUMENT_ROOT.'/core/class/extrafields.class.php';
		$extrafields = new ExtraFields($this->db);

		// Extrafield bank
		$result = $extrafields->addExtraField('qonto_id', 'Qonto Transaction ID', 'varchar', 100, 255, 'bank', 1, 0, '', '', 1, '', '5', 'Qonto Transaction ID to avoid duplicates', '', 0, 'qontosync', "isModEnabled('qontosync')");

		// The supplier e-invoices import moved to the EInvoicing module (Qonto is one of its providers)
		$this->migrateLegacyEInvoicingSettings();

		// Rights of the removed "supplier invoices" page (424019 07 to 09)
		$legacyRights = array(($this->numero * 100) + 7, ($this->numero * 100) + 8, ($this->numero * 100) + 9);
		$sql = array(
			"DELETE FROM ".$this->db->prefix()."user_rights WHERE fk_id IN (".implode(',', array_map('intval', $legacyRights)).")",
			"DELETE FROM ".$this->db->prefix()."usergroup_rights WHERE fk_id IN (".implode(',', array_map('intval', $legacyRights)).")",
		);
		return $this->_init($sql, $options);
	}

	/**
	 * One-shot migration of the supplier e-invoicing settings QontoSync had before becoming an EInvoicing provider.
	 *
	 * Each QONTOSYNC_EI_SUPP_* setting is copied to the matching EINVOICING_* constant of the current entity, but
	 * only if that constant is not defined yet (an existing EInvoicing setup is never overwritten). Then every
	 * QONTOSYNC_EI_* constant of the entity is deleted.
	 *
	 * @return void
	 */
	protected function migrateLegacyEInvoicingSettings()
	{
		global $conf;

		if (!function_exists('dolibarr_set_const')) {
			require_once DOL_DOCUMENT_ROOT.'/core/lib/admin.lib.php';
		}

		$map = array(
			'QONTOSYNC_EI_SUPP_AUTO_THIRDPARTY'      => 'EINVOICING_THIRDPARTIES_AUTO_GENERATION',
			'QONTOSYNC_EI_SUPP_COMPLETE_THIRDPARTY'  => 'EINVOICING_THIRDPARTIES_COMPLETE_INFO',
			'QONTOSYNC_EI_SUPP_AUTO_PRODUCT'         => 'EINVOICING_PRODUCTS_AUTO_GENERATION',
			'QONTOSYNC_EI_SUPP_FREE_LINES'           => 'EINVOICING_IMPORT_AS_FREE_LINES',
			'QONTOSYNC_EI_SUPP_CATCHALL_PRODUCT'     => 'EINVOICING_DEFAULT_PRODUCT_CATCHALL',
			'QONTOSYNC_EI_SUPP_CATCHALL_PRODUCT_ID'  => 'EINVOICING_DEFAULT_PRODUCT_CATCHALL_ID',
		);

		foreach ($map as $legacyName => $newName) {
			if (isset($conf->global->$legacyName) && !isset($conf->global->$newName)) {
				dolibarr_set_const($this->db, $newName, (string) $conf->global->$legacyName, 'chaine', 0, '', $conf->entity);
			}
		}

		$sql = "DELETE FROM ".$this->db->prefix()."const";
		$sql .= " WHERE name LIKE 'QONTOSYNC\_EI\_%'";
		$sql .= " AND entity = ".((int) $conf->entity);
		if (!$this->db->query($sql)) {
			dol_syslog(__METHOD__.": Failed to delete the legacy QONTOSYNC_EI_* constants: ".$this->db->lasterror(), LOG_WARNING);
		}
	}

	/**
	 * Function called when module is disabled.
	 *
	 * @param string $options Options when enabling module
	 * @return int 1 if OK, 0 if KO
	 */
	public function remove($options = '')
	{
		global $conf;

		$sql = array(
			"DELETE FROM ".$this->db->prefix()."rights_def WHERE module = '".$this->db->escape($this->rights_class)."' AND entity = ".((int) $conf->entity)
		);
		return $this->_remove($sql, $options);
	}
}