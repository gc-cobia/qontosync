<?php
/*
 * QontoSync faux serveur Qonto : lecteur YAML minimal pour les blocs OpenAPI de la documentation locale
 * (dev/docs-qonto/). Aucune extension yaml n'est disponible dans le PHP statique de dev/php/ : ce lecteur couvre le
 * sous-ensemble produit par la documentation Qonto (mappings et séquences en bloc, scalaires simples ou entre
 * guillemets, blocs | et >, collections en ligne), sans ancres ni étiquettes. Une construction inconnue lève une
 * exception plutôt que de donner un résultat faux.
 */

namespace QontoMock;

class YamlException extends \RuntimeException
{
}

class Yaml
{
	/** @var array<int, array{indent:int, text:string, line:int}> Lignes significatives */
	private $lines = [];
	/** @var string[] Lignes brutes (pour les blocs littéraux, qui gardent les lignes vides) */
	private $raw = [];
	/** @var int Position courante dans $lines */
	private $pos = 0;

	/**
	 * Lire un document YAML.
	 *
	 * @param string $text Texte YAML
	 * @return mixed       Valeur PHP (tableaux associatifs pour les mappings)
	 */
	public static function parse(string $text)
	{
		$parser = new self();
		return $parser->parseDocument($text);
	}

	/**
	 * @param string $text Texte YAML
	 * @return mixed
	 */
	private function parseDocument(string $text)
	{
		$this->raw = preg_split('/\r\n|\n|\r/', $text);
		foreach ($this->raw as $n => $line) {
			if (trim($line) === '' || preg_match('/^\s*#/', $line)) {
				continue;
			}
			if (strpos($line, "\t") !== false && preg_match('/^\s*\t/', $line)) {
				throw new YamlException('Tabulation en indentation ligne ' . ($n + 1));
			}
			$this->lines[] = ['indent' => strlen($line) - strlen(ltrim($line, ' ')), 'text' => ltrim($line, ' '), 'line' => $n];
		}
		$this->pos = 0;
		if (!$this->lines) {
			return null;
		}
		$value = $this->parseNode($this->lines[0]['indent']);
		if ($this->pos < count($this->lines)) {
			throw new YamlException('Contenu inattendu ligne ' . ($this->lines[$this->pos]['line'] + 1));
		}
		return $value;
	}

	/**
	 * Lire le nœud (mapping ou séquence) qui commence à la ligne courante, à l'indentation donnée.
	 *
	 * @param int $indent Indentation du nœud
	 * @return mixed
	 */
	private function parseNode(int $indent)
	{
		$cur = $this->lines[$this->pos];
		if ($cur['text'] === '-' || strncmp($cur['text'], '- ', 2) === 0) {
			return $this->parseSequence($indent);
		}
		return $this->parseMapping($indent);
	}

	/**
	 * @param int $indent Indentation des clés
	 * @return array<string, mixed>
	 */
	private function parseMapping(int $indent): array
	{
		$map = [];
		while ($this->pos < count($this->lines)) {
			$cur = $this->lines[$this->pos];
			if ($cur['indent'] < $indent) {
				break;
			}
			if ($cur['indent'] > $indent) {
				throw new YamlException('Indentation inattendue ligne ' . ($cur['line'] + 1));
			}
			if ($cur['text'] === '-' || strncmp($cur['text'], '- ', 2) === 0) {
				break; // Séquence au même niveau : appartient au parent
			}
			[$key, $rest] = $this->splitKey($cur['text'], $cur['line']);
			$this->pos++;
			$map[$key] = $this->parseValue($rest, $indent, $cur['line']);
		}
		return $map;
	}

	/**
	 * @param int $indent Indentation des tirets
	 * @return array<int, mixed>
	 */
	private function parseSequence(int $indent): array
	{
		$seq = [];
		while ($this->pos < count($this->lines)) {
			$cur = $this->lines[$this->pos];
			if ($cur['indent'] !== $indent || !($cur['text'] === '-' || strncmp($cur['text'], '- ', 2) === 0)) {
				if ($cur['indent'] > $indent) {
					throw new YamlException('Indentation inattendue ligne ' . ($cur['line'] + 1));
				}
				break;
			}
			$content = ltrim(substr($cur['text'], 1), ' ');
			if ($content === '') {
				$this->pos++;
				$seq[] = $this->parseChild($indent);
				continue;
			}
			$contentIndent = $indent + (strlen($cur['text']) - strlen($content));
			if ($this->looksLikeKey($content)) {
				// « - clé: valeur » : l'élément est un mapping dont les clés sont alignées sur « clé »
				$this->lines[$this->pos] = ['indent' => $contentIndent, 'text' => $content, 'line' => $cur['line']];
				$seq[] = $this->parseMapping($contentIndent);
				continue;
			}
			$this->pos++;
			$seq[] = $this->parseValue($content, $indent, $cur['line']);
		}
		return $seq;
	}

	/**
	 * Valeur placée après « clé: » ou « - » : scalaire, bloc, collection en ligne ou nœud enfant.
	 *
	 * @param string $rest   Texte après la clé
	 * @param int    $indent Indentation du parent
	 * @param int    $line   Numéro de ligne (messages)
	 * @return mixed
	 */
	private function parseValue(string $rest, int $indent, int $line)
	{
		$rest = $this->stripComment($rest);
		if ($rest === '') {
			return $this->parseChild($indent);
		}
		if (preg_match('/^([|>])([+-]?)$/', $rest, $m)) {
			return $this->parseBlockScalar($m[1], $m[2], $indent, $line);
		}
		if ($rest[0] === '&' || $rest[0] === '*' || $rest[0] === '!') {
			throw new YamlException('Ancres, alias et étiquettes non pris en charge ligne ' . ($line + 1));
		}
		if ($rest[0] === '[' || $rest[0] === '{') {
			$text = $this->collectContinuation($rest, $indent);
			$offset = 0;
			$value = $this->parseFlow($text, $offset, $line);
			if (trim(substr($text, $offset)) !== '') {
				throw new YamlException('Collection en ligne mal fermée ligne ' . ($line + 1));
			}
			return $value;
		}
		if ($rest[0] === '"' || $rest[0] === "'") {
			$text = $rest;
			while (!$this->quotedClosed($text) && $this->pos < count($this->lines)) {
				$text .= ' ' . $this->lines[$this->pos]['text'];
				$this->pos++;
			}
			$offset = 0;
			return $this->parseQuoted($text, $offset, $line);
		}
		// Scalaire simple, éventuellement poursuivi sur les lignes plus indentées
		return $this->plainScalar($this->collectContinuation($rest, $indent));
	}

	/**
	 * Nœud enfant sur les lignes suivantes (ou null s'il n'y en a pas).
	 *
	 * @param int $indent Indentation du parent
	 * @return mixed
	 */
	private function parseChild(int $indent)
	{
		if ($this->pos >= count($this->lines)) {
			return null;
		}
		$next = $this->lines[$this->pos];
		if ($next['indent'] > $indent) {
			return $this->parseNode($next['indent']);
		}
		// « clé:\n- élément » : séquence au même niveau que la clé
		if ($next['indent'] === $indent && ($next['text'] === '-' || strncmp($next['text'], '- ', 2) === 0)) {
			return $this->parseSequence($indent);
		}
		return null;
	}

	/**
	 * Joindre les lignes de continuation d'un scalaire simple ou d'une collection en ligne.
	 *
	 * @param string $text   Début de la valeur
	 * @param int    $indent Indentation du parent
	 * @return string
	 */
	private function collectContinuation(string $text, int $indent): string
	{
		while ($this->pos < count($this->lines) && $this->lines[$this->pos]['indent'] > $indent) {
			$text .= ' ' . $this->stripComment($this->lines[$this->pos]['text']);
			$this->pos++;
		}
		return $text;
	}

	/**
	 * Bloc littéral (|) ou replié (>), avec son indicateur de fin (-, +).
	 *
	 * @param string $style  « | » ou « > »
	 * @param string $chomp  « - », « + » ou vide
	 * @param int    $indent Indentation du parent
	 * @param int    $line   Ligne de l'indicateur
	 * @return string
	 */
	private function parseBlockScalar(string $style, string $chomp, int $indent, int $line): string
	{
		// Le bloc couvre les lignes brutes plus indentées que le parent, lignes vides comprises
		$blockLines = [];
		$blockIndent = null;
		$n = $line + 1;
		$total = count($this->raw);
		$pendingBlank = []; // Lignes d'espaces vues avant la première ligne de contenu
		for (; $n < $total; $n++) {
			$raw = $this->raw[$n];
			if (trim($raw) === '') {
				// Une ligne d'espaces plus longue que l'indentation du bloc est du contenu (des espaces)
				if ($blockIndent === null) {
					$pendingBlank[] = $raw;
				} else {
					$blockLines[] = (strlen($raw) > $blockIndent) ? substr($raw, $blockIndent) : '';
				}
				continue;
			}
			$ind = strlen($raw) - strlen(ltrim($raw, ' '));
			if ($ind <= $indent) {
				break;
			}
			if ($blockIndent === null) {
				$blockIndent = $ind;
				foreach ($pendingBlank as $blank) {
					$blockLines[] = (strlen($blank) > $blockIndent) ? substr($blank, $blockIndent) : '';
				}
			}
			$blockLines[] = substr($raw, min($ind, $blockIndent));
		}
		// Avancer la position au-delà des lignes significatives du bloc
		while ($this->pos < count($this->lines) && $this->lines[$this->pos]['line'] < $n) {
			$this->pos++;
		}
		// Lignes vides de fin
		$trailing = 0;
		while ($blockLines && trim((string) end($blockLines)) === '') {
			array_pop($blockLines);
			$trailing++;
		}
		if ($style === '|') {
			$text = implode("\n", $blockLines);
		} else {
			// Repli (spécification YAML 1.2, 8.1.3) : entre deux lignes de contenu séparées par N lignes vides,
			// - deux lignes normales : une espace si N = 0, sinon N sauts de ligne ;
			// - si l'une est plus indentée (commence par une espace) : son saut de ligne est gardé, plus N sauts.
			$text = '';
			$prev = null;	// Dernière ligne de contenu
			$blanks = 0;	// Lignes vides depuis
			foreach ($blockLines as $l) {
				if ($l === '') {
					$blanks++;
					continue;
				}
				if ($prev === null) {
					$text = str_repeat("\n", $blanks) . $l;
				} elseif ($prev[0] === ' ' || $l[0] === ' ') {
					$text .= "\n" . str_repeat("\n", $blanks) . $l;
				} else {
					$text .= ($blanks === 0 ? ' ' : str_repeat("\n", $blanks)) . $l;
				}
				$prev = $l;
				$blanks = 0;
			}
		}
		if ($chomp === '-') {
			return $text;
		}
		if ($chomp === '+') {
			return $text . "\n" . str_repeat("\n", $trailing);
		}
		return $text === '' ? '' : $text . "\n";
	}

	/**
	 * Séparer « clé: reste ».
	 *
	 * @param string $text Ligne sans indentation
	 * @param int    $line Numéro de ligne (messages)
	 * @return array{0:string, 1:string}
	 */
	private function splitKey(string $text, int $line): array
	{
		if ($text[0] === '"' || $text[0] === "'") {
			$offset = 0;
			$key = $this->parseQuoted($text, $offset, $line);
			$after = substr($text, $offset);
			if (!preg_match('/^\s*:(\s+|$)/', $after, $m)) {
				throw new YamlException('Clé entre guillemets sans « : » ligne ' . ($line + 1));
			}
			return [(string) $key, (string) substr($after, strlen($m[0]))];
		}
		if (!preg_match('/^([^#]*?)\s*:(?:\s+(.*)|)$/', $text, $m)) {
			throw new YamlException('Ligne illisible (ni clé ni élément de séquence) ligne ' . ($line + 1) . ' : ' . $text);
		}
		return [$m[1], $m[2] ?? ''];
	}

	/**
	 * Vrai si le texte commence par « clé: » (élément de séquence qui est un mapping).
	 *
	 * @param string $text Texte après « - »
	 * @return bool
	 */
	private function looksLikeKey(string $text): bool
	{
		if ($text[0] === '"' || $text[0] === "'") {
			return (bool) preg_match('/^("(?:[^"\\\\]|\\\\.)*"|\'(?:[^\']|\'\')*\')\s*:(\s|$)/', $text);
		}
		if ($text[0] === '[' || $text[0] === '{') {
			return false;
		}
		return (bool) preg_match('/^[^\s#][^#]*?:(\s|$)/', $text) && !preg_match('/^[a-z]+:\/\//i', $text);
	}

	/**
	 * Retirer un commentaire « # » précédé d'une espace (hors guillemets).
	 *
	 * @param string $text Texte
	 * @return string
	 */
	private function stripComment(string $text): string
	{
		$text = trim($text);
		if ($text === '' || $text[0] === '"' || $text[0] === "'") {
			return $text;
		}
		$p = strpos($text, ' #');
		return ($p === false) ? $text : rtrim(substr($text, 0, $p));
	}

	/**
	 * @param string $text Texte commençant par un guillemet
	 * @return bool         Vrai si la chaîne entre guillemets est fermée
	 */
	private function quotedClosed(string $text): bool
	{
		$q = $text[0];
		$len = strlen($text);
		for ($i = 1; $i < $len; $i++) {
			if ($q === '"' && $text[$i] === '\\') {
				$i++;
				continue;
			}
			if ($text[$i] === $q) {
				if ($q === "'" && $i + 1 < $len && $text[$i + 1] === "'") {
					$i++;
					continue;
				}
				return true;
			}
		}
		return false;
	}

	/**
	 * Lire une chaîne entre guillemets à partir de $offset (avancé après le guillemet fermant).
	 *
	 * @param string $text   Texte
	 * @param int    $offset Position du guillemet ouvrant
	 * @param int    $line   Numéro de ligne (messages)
	 * @return string
	 */
	private function parseQuoted(string $text, int &$offset, int $line): string
	{
		$q = $text[$offset];
		$len = strlen($text);
		$out = '';
		for ($i = $offset + 1; $i < $len; $i++) {
			$c = $text[$i];
			if ($q === "'") {
				if ($c === "'") {
					if ($i + 1 < $len && $text[$i + 1] === "'") {
						$out .= "'";
						$i++;
						continue;
					}
					$offset = $i + 1;
					return $out;
				}
				$out .= $c;
				continue;
			}
			if ($c === '\\' && $i + 1 < $len) {
				$e = $text[++$i];
				$map = ['n' => "\n", 't' => "\t", 'r' => "\r", '"' => '"', '\\' => '\\', '/' => '/', '0' => "\0", ' ' => ' '];
				if (isset($map[$e])) {
					$out .= $map[$e];
				} elseif ($e === 'u' && preg_match('/^[0-9a-fA-F]{4}/', substr($text, $i + 1, 4))) {
					$out .= mb_chr((int) hexdec(substr($text, $i + 1, 4)), 'UTF-8');
					$i += 4;
				} else {
					$out .= '\\' . $e;
				}
				continue;
			}
			if ($c === '"') {
				$offset = $i + 1;
				return $out;
			}
			$out .= $c;
		}
		throw new YamlException('Chaîne entre guillemets non fermée ligne ' . ($line + 1));
	}

	/**
	 * Collection en ligne : [a, b] ou {k: v}, imbrications comprises.
	 *
	 * @param string $text   Texte
	 * @param int    $offset Position du crochet ou de l'accolade ouvrant (avancée après le fermant)
	 * @param int    $line   Numéro de ligne (messages)
	 * @return array<mixed>
	 */
	private function parseFlow(string $text, int &$offset, int $line): array
	{
		$open = $text[$offset];
		$close = ($open === '[') ? ']' : '}';
		$offset++;
		$result = [];
		$len = strlen($text);
		while (true) {
			while ($offset < $len && $text[$offset] === ' ') {
				$offset++;
			}
			if ($offset >= $len) {
				throw new YamlException('Collection en ligne non fermée ligne ' . ($line + 1));
			}
			if ($text[$offset] === $close) {
				$offset++;
				return $result;
			}
			$key = null;
			if ($open === '{') {
				$key = (string) $this->flowScalar($text, $offset, $line, ':');
				while ($offset < $len && $text[$offset] === ' ') {
					$offset++;
				}
				if ($offset >= $len || $text[$offset] !== ':') {
					throw new YamlException('Mapping en ligne sans « : » ligne ' . ($line + 1));
				}
				$offset++;
				while ($offset < $len && $text[$offset] === ' ') {
					$offset++;
				}
			}
			if ($text[$offset] === '[' || $text[$offset] === '{') {
				$value = $this->parseFlow($text, $offset, $line);
			} else {
				$value = $this->flowScalar($text, $offset, $line, ',' . $close);
			}
			if ($key === null) {
				$result[] = $value;
			} else {
				$result[$key] = $value;
			}
			while ($offset < $len && $text[$offset] === ' ') {
				$offset++;
			}
			if ($offset < $len && $text[$offset] === ',') {
				$offset++;
			}
		}
	}

	/**
	 * Scalaire dans une collection en ligne, arrêté par l'un des caractères donnés.
	 *
	 * @param string $text   Texte
	 * @param int    $offset Position (avancée)
	 * @param int    $line   Numéro de ligne (messages)
	 * @param string $stops  Caractères qui terminent le scalaire
	 * @return mixed
	 */
	private function flowScalar(string $text, int &$offset, int $line, string $stops)
	{
		if ($text[$offset] === '"' || $text[$offset] === "'") {
			return $this->parseQuoted($text, $offset, $line);
		}
		$start = $offset;
		$len = strlen($text);
		while ($offset < $len && strpos($stops, $text[$offset]) === false) {
			$offset++;
		}
		return $this->plainScalar(trim(substr($text, $start, $offset - $start)));
	}

	/**
	 * Type d'un scalaire simple (règles de YAML 1.2, schéma « core »).
	 *
	 * @param string $text Texte
	 * @return mixed
	 */
	private function plainScalar(string $text)
	{
		$t = trim($text);
		if ($t === '' || $t === '~' || $t === 'null' || $t === 'Null' || $t === 'NULL') {
			return null;
		}
		if (in_array($t, ['true', 'True', 'TRUE'], true)) {
			return true;
		}
		if (in_array($t, ['false', 'False', 'FALSE'], true)) {
			return false;
		}
		if (preg_match('/^[-+]?[0-9]+$/', $t)) {
			return (int) $t;
		}
		if (preg_match('/^[-+]?(\.[0-9]+|[0-9]+(\.[0-9]*)?)([eE][-+]?[0-9]+)?$/', $t)) {
			return (float) $t;
		}
		return $t;
	}
}
