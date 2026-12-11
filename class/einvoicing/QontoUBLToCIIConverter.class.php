<?php
/*
 * QontoSync dolibarr module
 * @file       class/einvoicing/QontoUBLToCIIConverter.class.php
 * @author     Gaëtan COURTOIS
 * @license    GPLv3
 */

if (!defined('DOL_DOCUMENT_ROOT')) {
	http_response_code(403);
	exit('Access Forbidden');
}

if (!class_exists('QontoUBLProtocol')) dol_include_once('/qontosync/class/einvoicing/QontoUBLProtocol.class.php', 'QontoUBLProtocol');

/**
 * Class QontoUBLToCIIConverter
 *
 * Converts a UBL 2.1 invoice or credit note (what Qonto holds for some supplier invoices) into a CII XML
 * (EN 16931 profile), the syntax every EInvoicing page is able to read. The UBL is parsed by QontoUBLProtocol,
 * the CII is written by the horstoeko/zugferd library shipped with the EInvoicing module.
 */
class QontoUBLToCIIConverter
{
	/** @var DoliDB */
	protected $db;

	/** @var string Last error message */
	public $error = '';

	/**
	 * Constructor.
	 *
	 * @param DoliDB $db Database handler
	 */
	public function __construct($db)
	{
		$this->db = $db;
	}

	/**
	 * Convert a UBL invoice into a CII XML (EN 16931).
	 *
	 * @param	string		$ublXml		UBL 2.1 Invoice or CreditNote
	 * @return	string|null				CII XML, null on error ($this->error is set)
	 */
	public function convert(string $ublXml): ?string
	{
		$this->error = '';

		$autoload = dol_buildpath('/einvoicing/vendor/autoload.php', 0);
		if (!class_exists('\horstoeko\zugferd\ZugferdDocumentBuilder') && $autoload && file_exists($autoload)) {
			require_once $autoload;
		}
		if (!class_exists('\horstoeko\zugferd\ZugferdDocumentBuilder')) {
			$this->error = 'ZugferdDocumentBuilder (EInvoicing vendor) not available';
			return null;
		}

		// The decimal settings of the library are static, shared with EInvoicing which generates its own invoices
		// with the defaults: they are restored once the CII is written.
		$settings = '\horstoeko\zugferd\ZugferdSettings';
		$savedQuantityDecimals = $settings::getQuantityDecimals();
		$savedSpecialMaps = $settings::getSpecialDecimalPlacesMaps();

		try {
			$protocol = new QontoUBLProtocol($this->db);
			$header = $protocol->parseInvoiceHeader($ublXml);
			$lines = $protocol->parseInvoiceLines($ublXml);
			if (empty($header['documentno']) || empty($lines)) {
				$this->error = 'UBL without invoice number or lines';
				return null;
			}

			// EN 16931 limits amounts to 2 decimals, but not unit prices and quantities: the library rounds them to
			// 2 decimals by default (0.0125 would become 0.01). Keep the precision of the UBL.
			$settings::setUnitAmountDecimals(self::decimalsOf($lines, array('netpriceamount', 'grosspriceamount')));
			$settings::setQuantityDecimals(self::decimalsOf($lines, array('billedquantity', 'netpricebasisquantity', 'grosspricebasisquantity')));

			$builder = \horstoeko\zugferd\ZugferdDocumentBuilder::createNew(\horstoeko\zugferd\ZugferdProfiles::PROFILE_EN16931);
			$this->buildHeader($builder, $header);
			$position = 0;
			foreach ($lines as $line) {
				$position++;
				$this->buildLine($builder, $line, $position);
			}
			$this->buildTotals($builder, $header);

			return $builder->getContent();
		} catch (\Throwable $e) {
			$this->error = $e->getMessage();
			return null;
		} finally {
			$settings::setQuantityDecimals($savedQuantityDecimals);
			$settings::setSpecialDecimalPlacesMaps($savedSpecialMaps);
		}
	}

	/**
	 * Number of decimals needed to write some values of the lines without rounding them.
	 *
	 * @param	array<int,array<string,mixed>>	$lines	Lines parsed from the UBL
	 * @param	string[]						$keys	Keys of the values to look at
	 * @param	int								$min	Minimum number of decimals
	 * @param	int								$max	Maximum number of decimals (beyond, float noise)
	 * @return	int
	 */
	private static function decimalsOf(array $lines, array $keys, int $min = 2, int $max = 6): int
	{
		$decimals = $min;
		foreach ($lines as $line) {
			foreach ($keys as $key) {
				if (!isset($line[$key]) || !is_numeric($line[$key])) {
					continue;
				}
				$text = rtrim(sprintf('%.'.$max.'F', abs((float) $line[$key])), '0');
				$pos = strpos($text, '.');
				if ($pos !== false) {
					$decimals = max($decimals, strlen($text) - $pos - 1);
				}
			}
		}

		return min($decimals, $max);
	}

	/**
	 * Build a DateTime from a Y-m-d string.
	 *
	 * @param	mixed	$date	Date
	 * @return	\DateTime|null
	 */
	private static function toDate($date): ?\DateTime
	{
		$date = trim((string) $date);
		if ($date === '') {
			return null;
		}
		$dt = \DateTime::createFromFormat('!Y-m-d', dol_substr($date, 0, 10));
		return $dt ?: null;
	}

	/**
	 * Non empty trimmed string or null.
	 *
	 * @param	mixed	$v	Value
	 * @return	string|null
	 */
	private static function str($v): ?string
	{
		$v = trim((string) $v);
		return $v === '' ? null : $v;
	}

	/**
	 * Document information, parties, references, payment and VAT breakdown.
	 *
	 * @param	\horstoeko\zugferd\ZugferdDocumentBuilder	$b	Builder
	 * @param	array<string,mixed>							$h	Parsed header
	 * @return	void
	 */
	private function buildHeader($b, array $h): void
	{
		$issue = self::toDate($h['documentdate'] ?? '') ?: new \DateTime('today');
		$type = self::str($h['documenttypecode'] ?? '') ?: '380';
		$b->setDocumentInformation((string) $h['documentno'], $type, $issue, self::str($h['invoiceCurrency'] ?? '') ?: 'EUR');

		if (self::str($h['businessProcessId'] ?? '') !== null) {
			$b->setDocumentBusinessProcess((string) $h['businessProcessId']);
		}
		if (self::str($h['buyerReference'] ?? '') !== null) {
			$b->setDocumentBuyerReference((string) $h['buyerReference']);
		}
		foreach ((array) ($h['documentNotes'] ?? array()) as $note) {
			if (self::str($note['content'] ?? '') !== null) {
				$b->addDocumentNote((string) $note['content'], null, self::str($note['subjectCode'] ?? ''));
			}
		}

		// Parties
		foreach (array('seller' => 'Seller', 'buyer' => 'Buyer') as $p => $P) {
			$b->{'setDocument' . $P}((string) ($h[$p . 'name'] ?? ''), self::str($h[$p . 'ids'] ?? ''));
			foreach ((array) ($h[$p . 'GlobalIds'] ?? array()) as $scheme => $value) {
				$b->{'addDocument' . $P . 'GlobalId'}((string) $value, (string) $scheme);
			}
			if (self::str($h[$p . 'vatnumber'] ?? '') !== null) {
				$b->{'addDocument' . $P . 'VATRegistrationNumber'}((string) $h[$p . 'vatnumber']);
			}
			if (self::str($h[$p . 'LegalOrgId'] ?? '') !== null) {
				$b->{'setDocument' . $P . 'LegalOrganisation'}((string) $h[$p . 'LegalOrgId'], self::str($h[$p . 'LegalOrgScheme'] ?? ''), self::str($h[$p . 'TradingName'] ?? ''));
			}
			$b->{'setDocument' . $P . 'Address'}(
				self::str($h[$p . 'lineone'] ?? ''), self::str($h[$p . 'linetwo'] ?? ''), self::str($h[$p . 'linethree'] ?? ''),
				self::str($h[$p . 'postcode'] ?? ''), self::str($h[$p . 'city'] ?? ''), self::str($h[$p . 'country'] ?? ''),
				self::str($h[$p . 'subdivision'] ?? '')
			);
			if (self::str($h[$p . 'contactpersonname'] ?? '') !== null || self::str($h[$p . 'contactemailaddr'] ?? '') !== null || self::str($h[$p . 'contactphoneno'] ?? '') !== null) {
				$b->{'setDocument' . $P . 'Contact'}(
					self::str($h[$p . 'contactpersonname'] ?? ''), null, self::str($h[$p . 'contactphoneno'] ?? ''), null, self::str($h[$p . 'contactemailaddr'] ?? '')
				);
			}
		}
		if (self::str($h['sellerCommunicationUri'] ?? '') !== null) {
			$b->setDocumentSellerCommunication(self::str($h['sellerCommunicationUriScheme'] ?? ''), (string) $h['sellerCommunicationUri']);
		}
		foreach ((array) ($h['sellerTaxRegistations'] ?? array()) as $regType => $regId) {
			if ($regType !== 'VA') {		// VA is already written as the VAT number
				$b->addDocumentSellerTaxRegistration((string) $regType, (string) $regId);
			}
		}

		// References and dates
		if (self::str($h['orderReference'] ?? '') !== null) {
			$b->setDocumentBuyerOrderReferencedDocument((string) $h['orderReference']);
		}
		if (self::str($h['contractReference'] ?? '') !== null) {
			$b->setDocumentContractReferencedDocument((string) $h['contractReference']);
		}
		foreach ((array) ($h['invoiceRefDocs'] ?? array()) as $ref) {
			if (self::str($ref['IssuerAssignedID'] ?? '') !== null) {
				$b->addDocumentInvoiceReferencedDocument((string) $ref['IssuerAssignedID'], null, self::toDate($ref['issueDate'] ?? ''));
			}
		}
		if (self::toDate($h['documentDeliveryDate'] ?? '')) {
			$b->setDocumentSupplyChainEvent(self::toDate($h['documentDeliveryDate']));
		}
		if (self::toDate($h['invoicingPeriodStart'] ?? '') || self::toDate($h['invoicingPeriodEnd'] ?? '')) {
			$b->setDocumentBillingPeriod(self::toDate($h['invoicingPeriodStart'] ?? ''), self::toDate($h['invoicingPeriodEnd'] ?? ''), null);
		}

		// Payment (BG-16): the code of the UBL is kept (30 credit transfer, 58 SEPA credit transfer, 49 direct debit...),
		// with the account of the payee when there is one. 58 only when the UBL gives an account and no code.
		$iban = self::str($h['iban'] ?? '');
		$paymentMeansCode = self::str($h['paymentMeansCode'] ?? '') ?? ($iban !== null ? '58' : null);
		if ($paymentMeansCode !== null) {
			$b->addDocumentPaymentMean(
				$paymentMeansCode, self::str($h['paymentMeansText'] ?? ''), null, null, null, null,
				$iban, self::str($h['accountName'] ?? ''), null, self::str($h['bic'] ?? '')
			);
		}
		if (self::str($h['paymentTermsText'] ?? '') !== null || self::toDate($h['paymentDueDate'] ?? '')) {
			$b->addDocumentPaymentTerm(self::str($h['paymentTermsText'] ?? ''), self::toDate($h['paymentDueDate'] ?? ''));
		}

		// Document allowances and charges (BG-20 / BG-21)
		foreach ((array) ($h['headerAllowancesCharges'] ?? array()) as $ac) {
			$b->addDocumentAllowanceCharge(
				(float) ($ac['actualAmount'] ?? 0), ($ac['indicator'] ?? '') === 'true', (string) ($ac['categoryCode'] ?: 'S'), 'VAT',
				$ac['rateApplicablePercent'] ?? null, null, $ac['calculationPercent'] ?? null, $ac['basisAmount'] ?? null,
				null, null, self::str($ac['reasonCode'] ?? ''), self::str($ac['reason'] ?? '')
			);
		}

		// VAT breakdown (BG-23)
		foreach ((array) ($h['taxBreakdown'] ?? array()) as $tax) {
			$b->addDocumentTax(
				(string) ($tax['categoryCode'] ?: 'S'), (string) ($tax['typeCode'] ?: 'VAT'),
				(float) ($tax['basisAmount'] ?? 0), (float) ($tax['calculatedAmount'] ?? 0), $tax['rateApplicablePercent'] ?? null,
				self::str($tax['ExemptionReason'] ?? ''), self::str($tax['ExemptionReasonCode'] ?? '')
			);
		}
	}

	/**
	 * One invoice line.
	 *
	 * @param	\horstoeko\zugferd\ZugferdDocumentBuilder	$b	Builder
	 * @param	array<string,mixed>							$l			Parsed line
	 * @param	int											$position	Rank of the line in the document, from 1
	 * @return	void
	 */
	private function buildLine($b, array $l, int $position): void
	{
		$unit = self::str($l['billedquantityunitcode'] ?? '') ?: 'C62';
		$baseQty = $l['netpricebasisquantity'] ?? null;
		$baseUnit = self::str($l['netpricebasisquantityunitcode'] ?? '');

		// The library drops a line without identifier, and every value written to it afterwards with no error:
		// a line the UBL leaves without cbc:ID is numbered after its rank instead.
		$b->addNewPosition(self::str($l['lineid'] ?? '') ?? (string) $position);
		if (self::str($l['lineNote'] ?? '') !== null) {
			$b->setDocumentPositionNote((string) $l['lineNote']);
		}
		$b->setDocumentPositionProductDetails(
			(string) (self::str($l['prodname'] ?? '') ?? '-'), self::str($l['proddesc'] ?? ''), self::str($l['prodsellerid'] ?? ''),
			self::str($l['prodbuyerid'] ?? ''), self::str($l['prodglobalidtype'] ?? ''), self::str($l['prodglobalid'] ?? '')
		);
		if (self::str($l['prodClassificationCode'] ?? '') !== null) {
			$b->addDocumentPositionProductClassification((string) $l['prodClassificationCode'], null, self::str($l['prodClassificationScheme'] ?? ''));
		}
		if (self::str($l['prodOriginCountry'] ?? '') !== null) {
			$b->setDocumentPositionProductOriginTradeCountry((string) $l['prodOriginCountry']);
		}

		// Gross price (BT-148) is only meaningful with its discount
		if (($l['grosspriceamount'] ?? null) !== null && !empty($l['lineGrossPriceAllowances'])) {
			$b->setDocumentPositionGrossPrice((float) $l['grosspriceamount'], $baseQty, $baseUnit);
			foreach ($l['lineGrossPriceAllowances'] as $ac) {
				$b->addDocumentPositionGrossPriceAllowanceCharge((float) ($ac['actualAmount'] ?? 0), ($ac['indicator'] ?? '') === 'true', $ac['calculationPercent'] ?? null, $ac['basisAmount'] ?? null, self::str($ac['reason'] ?? ''));
			}
		}
		$b->setDocumentPositionNetPrice((float) ($l['netpriceamount'] ?? 0), $baseQty, $baseUnit);
		$b->setDocumentPositionQuantity((float) ($l['billedquantity'] ?? 0), $unit);

		foreach ((array) ($l['lineAllowances'] ?? array()) as $ac) {
			$b->addDocumentPositionAllowanceCharge((float) ($ac['actualAmount'] ?? 0), ($ac['indicator'] ?? '') === 'true', $ac['calculationPercent'] ?? null, $ac['basisAmount'] ?? null, self::str($ac['reasonCode'] ?? ''), self::str($ac['reason'] ?? ''));
		}
		if (self::toDate($l['linePeriodStart'] ?? '') || self::toDate($l['linePeriodEnd'] ?? '')) {
			$b->setDocumentPositionBillingPeriod(self::toDate($l['linePeriodStart'] ?? ''), self::toDate($l['linePeriodEnd'] ?? ''));
		}

		$b->addDocumentPositionTax(
			(string) (self::str($l['categoryCode'] ?? '') ?? 'S'), (string) (self::str($l['typeCode'] ?? '') ?? 'VAT'), $l['rateApplicablePercent'] ?? null,
			null, self::str($l['ExemptionReason'] ?? ''), self::str($l['ExemptionReasonCode'] ?? '')
		);
		$b->setDocumentPositionLineSummation((float) ($l['lineTotalAmount'] ?? 0));
	}

	/**
	 * Document totals (BG-22).
	 *
	 * @param	\horstoeko\zugferd\ZugferdDocumentBuilder	$b	Builder
	 * @param	array<string,mixed>							$h	Parsed header
	 * @return	void
	 */
	private function buildTotals($b, array $h): void
	{
		$b->setDocumentSummation(
			(float) ($h['grandTotalAmount'] ?? 0), (float) ($h['duePayableAmount'] ?? 0), $h['lineTotalAmount'] ?? null,
			$h['chargeTotalAmount'] ?? null, $h['allowanceTotalAmount'] ?? null, $h['taxBasisTotalAmount'] ?? null,
			$h['taxTotalAmount'] ?? null, $h['roundingAmount'] ?? null, $h['totalPrepaidAmount'] ?? null
		);
	}
}
