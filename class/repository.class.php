<?php
/*
 * QontoSync dolibarr module 
 * @file       class/repository.class.php
 * @author     Gaëtan COURTOIS
 * @license    GPLv3
 */

namespace QontoSync;

if (!defined('DOL_DOCUMENT_ROOT')) {
    http_response_code(403);
    exit('Access Forbidden');
}

if (!trait_exists(AccountTrait::class)) dol_include_once('/qontosync/class/bankaccount/account.trait.php');

/**
 * SECURITY WARNING - SQL INJECTIONS
 * As this module relies on standard Dolibarr $db abstraction (no prepared statements),
 * ANY dynamic variable injected in SQL strings MUST strictly follow these rules:
 * - Numerical IDs MUST be casted to integer: (int)$id
 * - Strings MUST be escaped: $this->db->escape($string)
 * - Arrays/Lists MUST be validated before implode()
 */

class Repository
{
   	use AccountTrait;

    /** @var \DoliDB */
    private $db;

    /**
     * Constructor
     *
     * @param \DoliDB|null $db Database handler
     */
	public function __construct(\DoliDB $db, $accountOrId = null)
	{
		$this->db = $db;
		if ($accountOrId !== null) $this->initAccount($accountOrId);
	}

	/**
	 * Retrieve unpaid documents (Customers/Suppliers invoices/credit notes, VAT, social contributions, salaries, expense reports)
	 * Array will not return the total amount but the remain amount to pay
	 *
	 * @param string $type Document type ('all', 'cinv', 'sinv', 'vat', 'social', 'salary', 'expense')
	 * @return array Multidimensional array with unpaid documents, by type (keys 'c_invoices', 's_invoices', 'vat', 'social', 'salary', 'expense')
	 */
	public function getUnpaidDocuments($type = 'all'): array
	{
        global $conf;

		$documents = [
            'c_invoices' => [],
            's_invoices' => [],
            'vat'        => [],
            'social'     => [],
            'salary'     => [],
            'expense'    => []
        ];
		
		// Dynamic boundary recovery
		$max_months = getDolGlobalInt('QONTOSYNC_MAX_MONTHS', 24);
		if ($max_months <= 0) {
		    $max_months = 24; // Safety value (fallback)
		}
		
		// Calculating the deadline (-X months from today)
		$date_limit = $this->db->idate(strtotime("-" . $max_months . " months"));
		
		// 1. Fetch unpaid customers invoices
		if (isModEnabled('facture') && ($type === 'all' || $type === 'cinv')) {
			$sql_c_inv = "SELECT f.rowid, f.ref, f.total_ttc, f.type, f.datef, s.nom as thirdparty_name ";

            // If multicurrency is enabled
            if (isModEnabled('multicurrency')) {
                $sql_c_inv .= ", f.multicurrency_code, f.multicurrency_total_ttc ";
            }

			$sql_c_inv .= "FROM " . $this->db->prefix() . "facture as f ";
			$sql_c_inv .= "LEFT JOIN " . $this->db->prefix() . "societe as s ON f.fk_soc = s.rowid ";
			$sql_c_inv .= "WHERE f.entity IN (" . getEntity('facture') . ") AND f.fk_statut = 1 AND f.paye = 0 ";
			$sql_c_inv .= "AND f.datef >= '" . $date_limit . "'";

			$resql_c_inv = $this->db->query($sql_c_inv);
			if ($resql_c_inv) {
				if (!class_exists('Facture')) require_once DOL_DOCUMENT_ROOT.'/compta/facture/class/facture.class.php';
				$fact = new \Facture($this->db);							
				
				while ($obj_c_inv = $this->db->fetch_object($resql_c_inv)) {

					$fact->id = $obj_c_inv->rowid;
					$fact->ref = $obj_c_inv->ref;
					$fact->total_ttc = $obj_c_inv->total_ttc;
					$fact->type = $obj_c_inv->type;
					$fact->date = $this->db->jdate($obj_c_inv->datef);
					
					$remain = $fact->getRemainToPay();						
					if ($remain != 0) {
                        // If multicurrency is enabled
                        $mc_code = (isModEnabled('multicurrency')) ? $obj_c_inv->multicurrency_code : '';
                        if ($mc_code && $mc_code != $conf->currency) {
                            $fact->multicurrency_total_ttc = $obj_c_inv->multicurrency_total_ttc;
                            $mc_remain = (float) $fact->getRemainToPay(1);
                        } else {
                            $mc_remain = $remain;
                        }

						$documents['c_invoices'][] = (object) array(
                            'rowid'         => $fact->id,
                            'label'         => $fact->ref,
                            'link'          => $fact->getNomUrl(notooltip: 1),
                            'amount'        => $remain,
                            'mc_amount'     => $mc_remain,
                            'mc_code'       => $mc_code,
                            'datev'         => $fact->date,
                            'thirdparty'    => $obj_c_inv->thirdparty_name,
                            'inv_type'      => (int) $obj_c_inv->type
						);
					}
				}
				$this->db->free($resql_c_inv);
			}
		}

		// 2. Fetch unpaid suppliers invoices
		if (isModEnabled('fournisseur') && ($type === 'all' || $type === 'sinv')) {
			$sql_s_inv = "SELECT f.rowid, f.ref, f.ref_supplier, f.total_ttc, f.type, f.datef, s.nom as thirdparty_name ";
            
            // If multicurrency is enabled
            if (isModEnabled('multicurrency')) {
                $sql_s_inv .= ", f.multicurrency_code, f.multicurrency_total_ttc ";
            }

			$sql_s_inv .= "FROM " . $this->db->prefix() . "facture_fourn as f ";
			$sql_s_inv .= "LEFT JOIN " . $this->db->prefix() . "societe as s ON f.fk_soc = s.rowid ";
			$sql_s_inv .= "WHERE f.entity IN (" . getEntity('facture_fourn') . ") AND f.fk_statut = 1 AND f.paye = 0 ";
			$sql_s_inv .= "AND f.datef >= '" . $date_limit . "'";

			$resql_s_inv = $this->db->query($sql_s_inv);
			if ($resql_s_inv) {
				if (!class_exists('FactureFournisseur')) require_once DOL_DOCUMENT_ROOT.'/fourn/class/fournisseur.facture.class.php';
				$fact_fourn = new \FactureFournisseur($this->db);
				
				while ($obj_s_inv = $this->db->fetch_object($resql_s_inv)) {
					$fact_fourn->id = $obj_s_inv->rowid;
					$fact_fourn->ref = $obj_s_inv->ref;
					$fact_fourn->total_ttc = $obj_s_inv->total_ttc;
					$fact_fourn->type = $obj_s_inv->type;
					$fact_fourn->date = $this->db->jdate($obj_s_inv->datef);
					
					$remain = $fact_fourn->getRemainToPay();
					if ($remain != 0) {
                        // If multicurrency is enabled
                        $mc_code = (isModEnabled('multicurrency')) ? $obj_s_inv->multicurrency_code : '';
                        if ($mc_code && $mc_code != $conf->currency) {
                            $fact_fourn->multicurrency_total_ttc = $obj_s_inv->multicurrency_total_ttc;
                            $mc_remain = (float) $fact_fourn->getRemainToPay(1);
                        } else {
                            $mc_remain = $remain;
                        }

						$documents['s_invoices'][] = (object) array(
							'rowid'        => $fact_fourn->id,
							'label'        => $fact_fourn->ref,
							'link'         => $fact_fourn->getNomUrl(notooltip: 1),
							'amount'       => $remain,
                            'mc_amount'     => $mc_remain,
                            'mc_code'       => $mc_code,
							'datev'        => $fact_fourn->date,
							'thirdparty'   => $obj_s_inv->thirdparty_name,
							'ref_supplier' => $obj_s_inv->ref_supplier,
							'inv_type'     => (int) $obj_s_inv->type
						);
					}
				}
				$this->db->free($resql_s_inv);
			}
		}

		// 3. Fetch unpaid VAT declarations
		if (isModEnabled('tax') && ($type === 'all' || $type === 'vat')) {
			$sql_vat = "SELECT rowid, label, amount, datev FROM " . $this->db->prefix() . "tva WHERE entity IN (" . getEntity('tva') . ") AND paye = 0";

			$resql_vat = $this->db->query($sql_vat);
			if ($resql_vat) {
				if (!class_exists('Tva')) require_once DOL_DOCUMENT_ROOT.'/compta/tva/class/tva.class.php';
				$vat = new \Tva($this->db);

				while ($obj_vat = $this->db->fetch_object($resql_vat)) {
					$vat->id = (int) $obj_vat->rowid;
					$remain = self::remainToPay((float) $obj_vat->amount, $vat->getSommePaiement());
					if ($remain == 0) {
						continue;
					}
					$vat_label = $obj_vat->label ? $obj_vat->label : 'VAT';
					$vat->ref = dol_escape_htmltag($vat_label); // Text of the link, not escaped by getNomUrl()
					$documents['vat'][] = (object) array(
						'rowid'    => $obj_vat->rowid,
						'label'    => $vat_label,
						'link'     => $vat->getNomUrl(notooltip: 1),
						'amount'   => $remain,
						'datev'    => $this->db->jdate($obj_vat->datev),
						'inv_type' => 0
					);
				}
				$this->db->free($resql_vat);
			}
		}

        // 4. Fetch unpaid Social/Tax Charges
        if (isModEnabled('tax') && ($type === 'all' || $type === 'social')) {
            $sql_soc = "SELECT rowid, libelle as label, amount, date_ech FROM " . $this->db->prefix() . "chargesociales WHERE entity IN (" . getEntity('tax') . ") AND paye = 0 AND date_ech >= '" . $date_limit . "'";
            $resql_soc = $this->db->query($sql_soc);
            if ($resql_soc) {
                if (!class_exists('ChargeSociales')) require_once DOL_DOCUMENT_ROOT.'/compta/sociales/class/chargesociales.class.php';
                $charge = new \ChargeSociales($this->db);

                while ($obj_soc = $this->db->fetch_object($resql_soc)) {
                    $charge->id = (int) $obj_soc->rowid;
                    $remain = self::remainToPay((float) $obj_soc->amount, $charge->getSommePaiement());
                    if ($remain == 0) {
                        continue;
                    }
                    $charge->ref = dol_escape_htmltag($obj_soc->label); // Text of the link, not escaped by getNomUrl()
                    $documents['social'][] = (object) array(
                        'rowid' => $obj_soc->rowid,
                        'label' => $obj_soc->label,
                        'link' => $charge->getNomUrl(notooltip: 1),
                        'amount' => $remain,
                        'datev' => $this->db->jdate($obj_soc->date_ech),
                        'inv_type' => 0);
                }
                $this->db->free($resql_soc);
            }
        }

        // 5. Fetch unpaid Salaries
        if (isModEnabled('salaries') && ($type === 'all' || $type === 'salary')) {
            // Get datesp (start) and dateep (end)
            $sql_sal = "SELECT s.rowid, s.label, s.amount, s.datesp, s.dateep, u.lastname, u.firstname ";
            $sql_sal .= "FROM " . $this->db->prefix() . "salary as s ";
            $sql_sal .= "LEFT JOIN " . $this->db->prefix() . "user as u ON s.fk_user = u.rowid ";
            $sql_sal .= "WHERE s.entity IN (" . getEntity('salary') . ") AND s.paye = 0 AND s.dateep >= '" . $date_limit . "'";
            
            $resql_sal = $this->db->query($sql_sal);
            if ($resql_sal) {
                if (!class_exists('Salary')) require_once DOL_DOCUMENT_ROOT.'/salaries/class/salary.class.php';
                $salary = new \Salary($this->db);

                while ($obj_sal = $this->db->fetch_object($resql_sal)) {
                    $salary->id = (int) $obj_sal->rowid;
                    $remain = self::remainToPay((float) $obj_sal->amount, $salary->getSommePaiement());
                    if ($remain == 0) {
                        continue;
                    }

                    // date formatting
                    $start = dol_print_date($this->db->jdate($obj_sal->datesp), 'day');
                    $end = dol_print_date($this->db->jdate($obj_sal->dateep), 'day');
                    
                    $fallback_name = trim($obj_sal->firstname . ' ' . $obj_sal->lastname);
                    
                    // Base du libellé (celui saisi en base, ou "Salaire" par défaut)
                    $base_label = !empty($obj_sal->label) ? $obj_sal->label : "Salaire";
                    
                    // Construction d'un libellé toujours clair : "Libellé - Prénom Nom (01/05/2026 - 31/05/2026)"
                    $display_label = $base_label;
                    if (!empty($fallback_name)) {
                        $display_label .= " - " . $fallback_name;
                    }
                    $display_label .= " (" . $start . " - " . $end . ")";
                    
                    $salary->ref = dol_escape_htmltag($display_label); // Text of the link, not escaped by getNomUrl()
                    $documents['salary'][] = (object) array(
                        'rowid' => $obj_sal->rowid, 
                        'label' => $display_label, 
                        'link' => $salary->getNomUrl(notooltip: 1),
                        'amount' => $remain, 
                        'datev' => $this->db->jdate($obj_sal->dateep), 
                        'inv_type' => 0
                    );
                }
                $this->db->free($resql_sal);
            }
        }

        // 6. Fetch unpaid Expense Reports
        if (isModEnabled('expensereport') && ($type === 'all' || $type === 'expense')) {
            $sql_exp = "SELECT rowid, ref as label, total_ttc as amount, date_debut ";
            $sql_exp .= "FROM " . $this->db->prefix() . "expensereport ";
            $sql_exp .= "WHERE entity IN (" . getEntity('expensereport') . ") AND fk_statut = 5 AND date_debut >= '" . $date_limit . "'";
            
            $resql_exp = $this->db->query($sql_exp);
            if ($resql_exp) {
                if (!class_exists('ExpenseReport')) require_once DOL_DOCUMENT_ROOT.'/expensereport/class/expensereport.class.php';
                $expense = new \ExpenseReport($this->db);

                while ($obj_exp = $this->db->fetch_object($resql_exp)) {
                    $expense->id = (int) $obj_exp->rowid;
                    $remain = self::remainToPay((float) $obj_exp->amount, $expense->getSumPayments());
                    if ($remain == 0) {
                        continue;
                    }
                    $expense->ref = $obj_exp->label;
                    $documents['expense'][] = (object) array('rowid' => $obj_exp->rowid, 'label' => $obj_exp->label, 'link' => $expense->getNomUrl(notooltip: 1), 'amount' => $remain, 'datev' => $this->db->jdate($obj_exp->date_debut), 'inv_type' => 0);
                }
                $this->db->free($resql_exp);
            }
        }

		return $documents;
	}

	/**
	 * What is left to pay on a VAT declaration, a social contribution, a salary or an expense report
	 *
	 * @param float            $amount       Amount of the document (negative for a VAT credit)
	 * @param float|int|string $already_paid Total of its payments, as returned by getSommePaiement() or getSumPayments():
	 *                                       the integer -1 is an error (a total of -1 is a string or a float)
	 * @return float                         Remain to pay, with the sign of the document; 0 if it is fully paid or
	 *                                       overpaid, or if its payments could not be read
	 */
	public static function remainToPay(float $amount, $already_paid): float
	{
		if ($already_paid === -1) {
			return 0.0;
		}

		$remain = (float) price2num($amount - (float) $already_paid, 'MT');

		return $remain * $amount > 0 ? $remain : 0.0;
	}

	/**
     * Retrieve unlinked bank lines for a specific bank account
     *
     * @return array Array of unlinked bank lines objects
     */
    public function getUnlinkedBankLines(): array
    {
		if (!$this->isAccountAllowed()) {
			return [];
		}

        $unlinked_bank_lines = [];

        $sql_bank = "SELECT b.rowid, b.amount, b.label, b.datev ";
        $sql_bank .= "FROM " . $this->db->prefix() . "bank as b ";
        $sql_bank .= "LEFT JOIN " . $this->db->prefix() . "bank_extrafields as ef ON ef.fk_object = b.rowid ";
        $sql_bank .= "WHERE b.fk_account = " . (int) $this->account->id . " ";
        $sql_bank .= "AND (ef.qonto_id IS NULL OR ef.qonto_id = '')";
        
        $resql_bank = $this->db->query($sql_bank);
        if ($resql_bank) {
            while ($obj = $this->db->fetch_object($resql_bank)) {
                $unlinked_bank_lines[] = clone $obj;
            }
            $this->db->free($resql_bank);
        }

        return $unlinked_bank_lines;
    }

	/**
     * Fetch linked Qonto IDs from the database for a specific bank account.
     *
     * @param string|null $qonto_id
     * @return array|false Associative array [qonto_id => fk_object, -1 if linked to several bank lines], false on error
     */
    public function getLinkedQontoIds(?string $qonto_id = null): array|false
    {
        if (!$this->isAccountAllowed()) {
            return false;
        }

        $sql = "SELECT ef.qonto_id, ef.fk_object ";
        $sql .= "FROM " . $this->db->prefix() . "bank_extrafields as ef ";
        $sql .= "JOIN " . $this->db->prefix() . "bank as b ON ef.fk_object = b.rowid ";
        $sql .= "WHERE b.fk_account = " . (int) $this->account->id . " ";
        
        if ($qonto_id !== null) {
            $sql .= "AND ef.qonto_id = '" . $this->db->escape($qonto_id) . "'";
        } else {
            $sql .= "AND ef.qonto_id IS NOT NULL AND ef.qonto_id != ''";
        }

        $resql = $this->db->query($sql);
        if (!$resql) {
            dol_syslog(__METHOD__ . ": Unable to read the linked Qonto transactions", LOG_ERR);
            return false;
        }

        $results = [];
        while ($obj = $this->db->fetch_object($resql)) {
            if (!isset($results[$obj->qonto_id])) {
                $results[$obj->qonto_id] = $obj->fk_object;
            } else {
                $results[$obj->qonto_id] = -1; 
            }
        }
        $this->db->free($resql);
        
        return $results;
    }
    
    /**
     * Retrieve details of documents linked to a bank entry
     *
     * @return array Array of linked documents details
     */
    public function getLinkedDetails(int $bank_line_id): array
    {
		if (!$this->isAccountAllowed()) {
			return [];
		}

        $details = [];
        
        // Searches for payments associated with this bank line
        $sql = "SELECT url_id, type FROM " . $this->db->prefix() . "bank_url WHERE fk_bank = " . (int) $bank_line_id;
        $res = $this->db->query($sql);
        
        if ($res) {
            while ($obj = $this->db->fetch_object($res)) {
                // Trace the payment back to the corresponding documents
                if ($obj->type == 'payment') {
                    $sql2 = "SELECT f.rowid, f.ref, pf.amount, 'cinv' as doc_type, pf.fk_paiement as payment_id 
                             FROM " . $this->db->prefix() . "paiement_facture as pf 
                             JOIN " . $this->db->prefix() . "facture as f ON pf.fk_facture = f.rowid 
                             WHERE pf.fk_paiement = " . (int)$obj->url_id;
                             
                    $res2 = $this->db->query($sql2);
                    if ($res2) {
                        if (!class_exists('Facture')) require_once DOL_DOCUMENT_ROOT.'/compta/facture/class/facture.class.php';
                        $fact = new \Facture($this->db);
                        while ($doc = $this->db->fetch_object($res2)) {
                            $fact->id = (int) $doc->rowid;
                            $fact->ref = $doc->ref;
                            $doc->link = $fact->getNomUrl(notooltip: 1);
                            $details[] = clone $doc;
                        }
                        $this->db->free($res2);
                    }
                } elseif ($obj->type == 'payment_supplier') {
                    $sql2 = "SELECT f.rowid, f.ref, f.ref_supplier, pf.amount, 'sinv' as doc_type, pf.fk_paiementfourn as payment_id 
                             FROM " . $this->db->prefix() . "paiementfourn_facturefourn as pf 
                             JOIN " . $this->db->prefix() . "facture_fourn as f ON pf.fk_facturefourn = f.rowid 
                             WHERE pf.fk_paiementfourn = " . (int)$obj->url_id;
                             
                    $res2 = $this->db->query($sql2);
                    if ($res2) {
                        if (!class_exists('FactureFournisseur')) require_once DOL_DOCUMENT_ROOT.'/fourn/class/fournisseur.facture.class.php';
                        $fact_fourn = new \FactureFournisseur($this->db);
                        while ($doc = $this->db->fetch_object($res2)) {
                            $fact_fourn->id = (int) $doc->rowid;
                            $fact_fourn->ref = $doc->ref;
                            $doc->link = $fact_fourn->getNomUrl(notooltip: 1);
                            $details[] = clone $doc;
                        }
                        $this->db->free($res2);
                    }
                } elseif ($obj->type == 'payment_vat') {
                    $sql2 = "SELECT t.rowid, t.label as ref, pv.amount, 'vat' as doc_type, pv.rowid as payment_id 
                             FROM " . $this->db->prefix() . "payment_vat as pv 
                             JOIN " . $this->db->prefix() . "tva as t ON pv.fk_tva = t.rowid 
                             WHERE pv.rowid = " . (int)$obj->url_id;
                             
                    $res2 = $this->db->query($sql2);
                    if ($res2) {
                        if (!class_exists('Tva')) require_once DOL_DOCUMENT_ROOT.'/compta/tva/class/tva.class.php';
                        $vat = new \Tva($this->db);
                        while ($doc = $this->db->fetch_object($res2)) {
                            $vat->id = (int) $doc->rowid;
                            $vat->ref = dol_escape_htmltag($doc->ref); // Text of the link, not escaped by getNomUrl()
                            $doc->link = $vat->getNomUrl(notooltip: 1);
                            $details[] = clone $doc;
                        }
                        $this->db->free($res2);
                    }
                } elseif ($obj->type == 'payment_sc') {
                    $sql2 = "SELECT c.rowid, c.libelle as ref, pc.amount, 'social' as doc_type, pc.rowid as payment_id 
                             FROM " . $this->db->prefix() . "paiementcharge as pc 
                             JOIN " . $this->db->prefix() . "chargesociales as c ON pc.fk_charge = c.rowid 
                             WHERE pc.rowid = " . (int)$obj->url_id;
                             
                    $res2 = $this->db->query($sql2);
                    if ($res2) {
                        if (!class_exists('ChargeSociales')) require_once DOL_DOCUMENT_ROOT.'/compta/sociales/class/chargesociales.class.php';
                        $charge = new \ChargeSociales($this->db);
                        while ($doc = $this->db->fetch_object($res2)) {
                            $charge->id = (int) $doc->rowid;
                            $charge->ref = dol_escape_htmltag($doc->ref); // Text of the link, not escaped by getNomUrl()
                            $doc->link = $charge->getNomUrl(notooltip: 1);
                            $details[] = clone $doc;
                        }
                        $this->db->free($res2);
                    }
                } elseif ($obj->type == 'payment_expensereport') {
                    $sql2 = "SELECT e.rowid, e.ref, pe.amount, 'expense' as doc_type, pe.rowid as payment_id 
                             FROM " . $this->db->prefix() . "payment_expensereport as pe 
                             JOIN " . $this->db->prefix() . "expensereport as e ON pe.fk_expensereport = e.rowid 
                             WHERE pe.rowid = " . (int)$obj->url_id;
                             
                    $res2 = $this->db->query($sql2);
                    if ($res2) {
                        if (!class_exists('ExpenseReport')) require_once DOL_DOCUMENT_ROOT.'/expensereport/class/expensereport.class.php';
                        $expense = new \ExpenseReport($this->db);
                        while ($doc = $this->db->fetch_object($res2)) {
                            $expense->id = (int) $doc->rowid;
                            $expense->ref = $doc->ref;
                            $doc->link = $expense->getNomUrl(notooltip: 1);
                            $details[] = clone $doc;
                        }
                        $this->db->free($res2);
                    }
                } elseif ($obj->type == 'payment_salary') {
                    $sql2 = "SELECT s.rowid, s.label as ref, ps.amount, 'salary' as doc_type, ps.rowid as payment_id 
                             FROM " . $this->db->prefix() . "payment_salary as ps 
                             JOIN " . $this->db->prefix() . "salary as s ON ps.fk_salary = s.rowid 
                             WHERE ps.rowid = " . (int)$obj->url_id;
                             
                    $res2 = $this->db->query($sql2);
                    if ($res2) {
                        if (!class_exists('Salary')) require_once DOL_DOCUMENT_ROOT.'/salaries/class/salary.class.php';
                        $salary = new \Salary($this->db);
                        while ($doc = $this->db->fetch_object($res2)) {
                            $salary->id = (int) $doc->rowid;
                            $salary->ref = dol_escape_htmltag($doc->ref); // Text of the link, not escaped by getNomUrl()
                            $doc->link = $salary->getNomUrl(notooltip: 1);
                            $details[] = clone $doc;
                        }
                        $this->db->free($res2);
                    }
                }
            }
            $this->db->free($res);
        }
        
        // Looking for Miscellaneous Payments (Direct link via fk_bank)
        $sql_var = "SELECT rowid as payment_id, label as ref, amount, 'various' as doc_type 
                    FROM " . $this->db->prefix() . "payment_various 
                    WHERE fk_bank = " . (int) $bank_line_id;
        $res_var = $this->db->query($sql_var);
        
        if ($res_var) {
            if (!class_exists('PaymentVarious')) require_once DOL_DOCUMENT_ROOT.'/compta/bank/class/paymentvarious.class.php';
            $various = new \PaymentVarious($this->db);
            while ($doc = $this->db->fetch_object($res_var)) {
                $various->id = (int) $doc->payment_id;
                $various->ref = dol_escape_htmltag($doc->ref); // Text of the link, not escaped by getNomUrl()
                $doc->link = $various->getNomUrl(notooltip: 1);
                $details[] = clone $doc;
            }
            $this->db->free($res_var);
        }
        
        return $details;
    }

    /**
	 * Retrieve Dolibarr opening and closing balances for each month of a given year
	 *
	 * @param int $year Year to analyze
	 * @return array Array of months (1 to 12) with opening and closing balances
	 */
    public function getMonthlyBalances(int $year): array
    {
        if (empty($year)) {
            dol_syslog(__METHOD__ . ": Error on input parameters", LOG_ERR);
            return array();
        }

		if (!$this->isAccountAllowed()) {
			return [];
		}

        $balances = [];

        for ($m = 1; $m <= 12; $m++) {
            // Defining the month's boundaries
            $filter_start_month = sprintf("%04d-%02d-01", $year, $m);
            $filter_end_month = strtotime(date("Y-m-t 23:59:59", strtotime($filter_start_month)));

             // 1. OPENING balance for the month (Balance as of the day before the 1st of the month)
            $veille_start = strtotime(date("Y-m-d 23:59:59", strtotime("-1 day", strtotime($filter_start_month))));
            $opening = $this->account->solde(1, $veille_start, 'datev');

            // 2. Month-end CLOSING balance (Balance as of the last day of the month)
            $closing = $this->account->solde(1, $filter_end_month, 'datev');

            $balances[$m] = array(
                'opening' => (float) $opening,
                'closing' => (float) $closing
            );
        }

        return $balances;
    }

    /**
     * Retrieve the bank accounts of the allowed entities with the ID of the Qonto bank account they are linked to.
     *
     * @return array<int,object>|false Objects (rowid, ref, label, iban, bic, status, currency_code, address,
     *                                 country_code, state_code, url, owner_name, owner_address, owner_country_code,
     *                                 qonto_account_id) keyed by bank account ID,
     *                                 ordered by label; false on SQL error (the extrafield qonto_account_id is missing
     *                                 until the module is enabled again)
     * @phpstan-impure Reads the database: two calls can give different results
     */
    public function getBankAccountsWithQontoLink()
    {
        $sql = "SELECT ba.rowid, ba.ref, ba.label, ba.iban_prefix as iban, ba.bic, ba.clos as status, ba.currency_code,";
        $sql .= " ba.domiciliation as address, bc.code as country_code, d.code_departement as state_code, ba.url,";
        $sql .= " ba.proprio as owner_name, ba.owner_address, c.code as owner_country_code, ef.qonto_account_id";
        $sql .= " FROM " . $this->db->prefix() . "bank_account as ba";
        $sql .= " LEFT JOIN " . $this->db->prefix() . "bank_account_extrafields as ef ON ef.fk_object = ba.rowid";
        $sql .= " LEFT JOIN " . $this->db->prefix() . "c_country as c ON c.rowid = ba.owner_country_id";
        $sql .= " LEFT JOIN " . $this->db->prefix() . "c_country as bc ON bc.rowid = ba.fk_pays";
        $sql .= " LEFT JOIN " . $this->db->prefix() . "c_departements as d ON d.rowid = ba.state_id";
        $sql .= " WHERE ba.entity IN (" . getEntity('bank_account') . ")";
        $sql .= " ORDER BY ba.label";

        $resql = $this->db->query($sql);
        if (!$resql) {
            dol_syslog(__METHOD__ . ": Unable to read the bank accounts", LOG_ERR);
            return false;
        }

        $accounts = array();
        while ($obj = $this->db->fetch_object($resql)) {
            $obj->qonto_account_id = (string) $obj->qonto_account_id;
            $obj->owner_country_code = (string) $obj->owner_country_code;
            $accounts[(int) $obj->rowid] = $obj;
        }
        $this->db->free($resql);

        return $accounts;
    }

    /**
     * Retrieve the IDs of the bank accounts of the allowed entities that are linked to a Qonto bank account.
     *
     * @return int[]|false Bank account IDs, false on SQL error
     */
    public function getLinkedBankAccountIds()
    {
        $sql = "SELECT ba.rowid";
        $sql .= " FROM " . $this->db->prefix() . "bank_account as ba";
        $sql .= " INNER JOIN " . $this->db->prefix() . "bank_account_extrafields as ef ON ef.fk_object = ba.rowid";
        $sql .= " WHERE ba.entity IN (" . getEntity('bank_account') . ")";
        $sql .= " AND ef.qonto_account_id IS NOT NULL AND ef.qonto_account_id <> ''";

        $resql = $this->db->query($sql);
        if (!$resql) {
            dol_syslog(__METHOD__ . ": Unable to read the linked bank accounts", LOG_ERR);
            return false;
        }

        $ids = array();
        while ($obj = $this->db->fetch_object($resql)) {
            $ids[] = (int) $obj->rowid;
        }
        $this->db->free($resql);

        return $ids;
    }

    /**
     * Clear the link between a Dolibarr bank account and its Qonto bank account (extrafield qonto_account_id set to NULL).
     * The caller must have checked that the bank account belongs to an allowed entity.
     *
     * @param  int  $accountId Dolibarr bank account ID
     * @return bool            True on success (also when the bank account had no link), false on SQL error
     */
    public function clearQontoAccountLink(int $accountId): bool
    {
        $sql = "UPDATE " . $this->db->prefix() . "bank_account_extrafields";
        $sql .= " SET qonto_account_id = NULL";
        $sql .= " WHERE fk_object = " . (int) $accountId;

        if (!$this->db->query($sql)) {
            dol_syslog(__METHOD__ . ": Unable to clear the Qonto link of bank account " . (int) $accountId, LOG_ERR);
            return false;
        }

        return true;
    }

    /**
     * ID of a state (department) of a country, among the ones the State field of a Dolibarr card offers: active
     * state, region and country.
     *
     * @param  string   $stateCode   Code of the state (c_departements.code_departement)
     * @param  string   $countryCode Code of the country (c_country.code)
     * @return int|null              State ID, 0 if there is none, null on SQL error
     */
    public function getStateId(string $stateCode, string $countryCode): ?int
    {
        $sql = "SELECT d.rowid";
        $sql .= " FROM " . $this->db->prefix() . "c_departements as d";
        $sql .= " INNER JOIN " . $this->db->prefix() . "c_regions as r ON r.code_region = d.fk_region";
        $sql .= " INNER JOIN " . $this->db->prefix() . "c_country as c ON c.rowid = r.fk_pays";
        $sql .= " WHERE d.active = 1 AND r.active = 1 AND c.active = 1";
        $sql .= " AND c.code = '" . $this->db->escape($countryCode) . "'";
        $sql .= " AND d.code_departement = '" . $this->db->escape($stateCode) . "'";
        $sql .= $this->db->plimit(1);

        $resql = $this->db->query($sql);
        if (!$resql) {
            dol_syslog(__METHOD__ . ": Unable to read the states", LOG_ERR);
            return null;
        }
        $obj = $this->db->fetch_object($resql);
        $this->db->free($resql);

        return $obj ? (int) $obj->rowid : 0;
    }

    /**
     * Tell whether another bank account of an entity already has a label: the label of a bank account is unique in its
     * entity (index uk_bank_account_label). The database compares the labels, with its own rules (case, accents).
     *
     * @param  string    $label     Label to look for
     * @param  int       $entity    Entity of the bank account that would get the label
     * @param  int       $accountId ID of that bank account, left out of the search
     * @return bool|null            True if another bank account has the label, false if none, null on SQL error
     */
    public function isBankAccountLabelUsed(string $label, int $entity, int $accountId): ?bool
    {
        $sql = "SELECT rowid";
        $sql .= " FROM " . $this->db->prefix() . "bank_account";
        $sql .= " WHERE label = '" . $this->db->escape($label) . "'";
        $sql .= " AND entity = " . (int) $entity;
        $sql .= " AND rowid <> " . (int) $accountId;
        $sql .= $this->db->plimit(1);

        $resql = $this->db->query($sql);
        if (!$resql) {
            dol_syslog(__METHOD__ . ": Unable to read the labels of the bank accounts", LOG_ERR);
            return null;
        }
        $used = $this->db->num_rows($resql) > 0;
        $this->db->free($resql);

        return $used;
    }
}
