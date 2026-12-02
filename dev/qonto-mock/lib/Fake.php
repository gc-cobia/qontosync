<?php
/*
 * QontoSync faux serveur Qonto : utilitaires du générateur de la fausse base (generate.php).
 * Tout est déterministe : le tirage pseudo-aléatoire part d'une graine fixe et aucune date courante n'est lue, si bien
 * qu'une régénération produit exactement les mêmes fichiers.
 */

namespace QontoMock;

class Fake
{
	/** @var int État du générateur pseudo-aléatoire (xorshift32, indépendant de mt_rand et des versions de PHP) */
	private $state;

	/**
	 * @param int $seed Graine
	 */
	public function __construct(int $seed)
	{
		$this->state = ($seed & 0xFFFFFFFF) ?: 0x9E3779B9;
	}

	/**
	 * Entier pseudo-aléatoire dans [$min, $max].
	 *
	 * @param int $min Minimum
	 * @param int $max Maximum
	 * @return int
	 */
	public function int(int $min, int $max): int
	{
		$x = $this->state;
		$x ^= ($x << 13) & 0xFFFFFFFF;
		$x ^= $x >> 17;
		$x ^= ($x << 5) & 0xFFFFFFFF;
		$this->state = $x & 0xFFFFFFFF;
		return $min + ($this->state % ($max - $min + 1));
	}

	/**
	 * Vrai avec la probabilité donnée (en pourcentage).
	 *
	 * @param int $percent Probabilité
	 * @return bool
	 */
	public function chance(int $percent): bool
	{
		return $this->int(1, 100) <= $percent;
	}

	/**
	 * Élément pseudo-aléatoire d'une liste.
	 *
	 * @template T
	 * @param array<int, T> $list Liste non vide
	 * @return T
	 */
	public function pick(array $list)
	{
		return $list[$this->int(0, count($list) - 1)];
	}

	/**
	 * Chaîne hexadécimale pseudo-aléatoire.
	 *
	 * @param int $length Longueur
	 * @return string
	 */
	public function hex(int $length): string
	{
		$out = '';
		while (strlen($out) < $length) {
			$out .= sprintf('%08x', $this->int(0, 0x7FFFFFFF) | ($this->int(0, 1) << 31));
		}
		return substr($out, 0, $length);
	}

	/**
	 * UUID version 7 (horodaté, comme les identifiants récents de Qonto).
	 *
	 * @param int $timestampMs Horodatage en millisecondes
	 * @return string
	 */
	public function uuid7(int $timestampMs): string
	{
		$time = str_pad(dechex($timestampMs), 12, '0', STR_PAD_LEFT);
		$rand = $this->hex(20);
		$variant = dechex(8 + $this->int(0, 3));
		return substr($time, 0, 8) . '-' . substr($time, 8, 4) . '-7' . substr($rand, 0, 3) . '-' . $variant . substr($rand, 3, 3) . '-' . substr($rand, 6, 12);
	}

	/**
	 * UUID version 4.
	 *
	 * @return string
	 */
	public function uuid4(): string
	{
		$h = $this->hex(32);
		return substr($h, 0, 8) . '-' . substr($h, 8, 4) . '-4' . substr($h, 13, 3) . '-' . dechex(8 + $this->int(0, 3)) . substr($h, 17, 3) . '-' . substr($h, 20, 12);
	}

	/**
	 * Reste d'un grand nombre (chaîne de chiffres) modulo 97.
	 *
	 * @param string $digits Chiffres
	 * @return int
	 */
	private static function mod97(string $digits): int
	{
		$rest = 0;
		foreach (str_split($digits, 7) as $chunk) {
			$rest = (int) (($rest . $chunk) % 97);
		}
		return $rest;
	}

	/**
	 * IBAN français valide (clé RIB et clé IBAN calculées).
	 *
	 * @param string $bank    Code banque (5 chiffres)
	 * @param string $branch  Code guichet (5 chiffres)
	 * @param string $account Numéro de compte (11 chiffres)
	 * @return string
	 */
	public static function ibanFr(string $bank, string $branch, string $account): string
	{
		$ribKey = 97 - (int) ((89 * (int) $bank + 15 * (int) $branch + 3 * (int) $account) % 97);
		$bban = $bank . $branch . $account . sprintf('%02d', $ribKey);
		// Clé IBAN : BBAN + « FR00 » converti en chiffres (F=15, R=27)
		$check = 98 - self::mod97($bban . '152700');
		return 'FR' . sprintf('%02d', $check) . $bban;
	}

	/**
	 * IBAN valide d'un autre pays européen, à partir d'un BBAN donné (chiffres et lettres majuscules).
	 *
	 * @param string $country Code pays (2 lettres)
	 * @param string $bban    BBAN
	 * @return string
	 */
	public static function iban(string $country, string $bban): string
	{
		$numeric = '';
		foreach (str_split($bban . $country . '00') as $c) {
			$numeric .= ctype_alpha($c) ? (string) (ord($c) - 55) : $c;
		}
		return $country . sprintf('%02d', 98 - self::mod97($numeric)) . $bban;
	}

	/**
	 * Vrai si l'IBAN a une clé valide.
	 *
	 * @param string $iban IBAN
	 * @return bool
	 */
	public static function ibanIsValid(string $iban): bool
	{
		$numeric = '';
		foreach (str_split(substr($iban, 4) . substr($iban, 0, 4)) as $c) {
			$numeric .= ctype_alpha($c) ? (string) (ord($c) - 55) : $c;
		}
		return self::mod97($numeric) === 1;
	}

	/**
	 * SIREN valide (clé de Luhn) à partir de ses 8 premiers chiffres.
	 *
	 * @param string $first8 8 chiffres
	 * @return string
	 */
	public static function siren(string $first8): string
	{
		for ($last = 0; $last <= 9; $last++) {
			$candidate = $first8 . $last;
			$sum = 0;
			foreach (str_split(strrev($candidate)) as $i => $d) {
				$v = (int) $d * (($i % 2) ? 2 : 1);
				$sum += ($v > 9) ? $v - 9 : $v;
			}
			if ($sum % 10 === 0) {
				return $candidate;
			}
		}
		throw new \LogicException('SIREN impossible');
	}

	/**
	 * Numéro de TVA intracommunautaire français d'un SIREN.
	 *
	 * @param string $siren SIREN
	 * @return string
	 */
	public static function vatFr(string $siren): string
	{
		return 'FR' . sprintf('%02d', (12 + 3 * ((int) $siren % 97)) % 97) . $siren;
	}

	/**
	 * Date au format de l'API (ISO 8601, UTC, millisecondes).
	 *
	 * @param int $timestamp Horodatage
	 * @param int $ms        Millisecondes
	 * @return string
	 */
	public static function isoDate(int $timestamp, int $ms = 0): string
	{
		return gmdate('Y-m-d\TH:i:s', $timestamp) . sprintf('.%03dZ', $ms);
	}

	/**
	 * PDF minimal valide (une ou plusieurs pages de texte en Helvetica, encodage WinAnsi).
	 *
	 * @param string[][] $pages Lignes de texte de chaque page
	 * @param string     $title Titre du document (métadonnées)
	 * @return string           Contenu du PDF
	 */
	public static function pdf(array $pages, string $title): string
	{
		$enc = static function (string $text): string {
			$text = (string) iconv('UTF-8', 'Windows-1252//TRANSLIT', $text);
			return '(' . strtr($text, ['\\' => '\\\\', '(' => '\\(', ')' => '\\)']) . ')';
		};
		$objects = [];
		$objects[1] = '<< /Type /Catalog /Pages 2 0 R >>';
		$kids = [];
		$next = 4;
		$pageObjects = [];
		foreach ($pages as $lines) {
			$stream = "BT\n/F1 10 Tf\n50 800 Td\n14 TL\n";
			foreach ($lines as $i => $line) {
				$stream .= ($i === 0 ? "/F1 14 Tf\n" : '') . $enc($line) . " Tj T*\n" . ($i === 0 ? "/F1 10 Tf\n" : '');
			}
			$stream .= "ET\n";
			$pageId = $next++;
			$contentId = $next++;
			$kids[] = $pageId . ' 0 R';
			$pageObjects[$pageId] = '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] /Resources << /Font << /F1 3 0 R >> >> /Contents ' . $contentId . ' 0 R >>';
			$pageObjects[$contentId] = '<< /Length ' . strlen($stream) . " >>\nstream\n" . $stream . 'endstream';
		}
		$objects[2] = '<< /Type /Pages /Kids [' . implode(' ', $kids) . '] /Count ' . count($kids) . ' >>';
		$objects[3] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>';
		$objects += $pageObjects;
		$infoId = $next;
		$objects[$infoId] = '<< /Title ' . $enc($title) . ' /Producer (QontoSync faux serveur Qonto) >>';
		ksort($objects);

		$pdf = "%PDF-1.4\n%\xE2\xE3\xCF\xD3\n";
		$offsets = [];
		foreach ($objects as $id => $body) {
			$offsets[$id] = strlen($pdf);
			$pdf .= $id . " 0 obj\n" . $body . "\nendobj\n";
		}
		$xref = strlen($pdf);
		$pdf .= "xref\n0 " . (count($objects) + 1) . "\n0000000000 65535 f \n";
		foreach ($offsets as $offset) {
			$pdf .= sprintf("%010d 00000 n \n", $offset);
		}
		$pdf .= 'trailer << /Size ' . (count($objects) + 1) . ' /Root 1 0 R /Info ' . $infoId . " 0 R >>\nstartxref\n" . $xref . "\n%%EOF\n";
		return $pdf;
	}
}
