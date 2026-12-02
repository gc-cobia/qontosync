<?php
/*
 * QontoSync faux serveur Qonto : requête et réponse HTTP, lecture et écriture sur une connexion.
 */

namespace QontoMock;

class Request
{
	/** @var string Méthode en majuscules */
	public $method = 'GET';
	/** @var string Chemin sans la chaîne de requête */
	public $path = '/';
	/** @var string Chaîne de requête brute (sans « ? ») */
	public $rawQuery = '';
	/** @var array<string, string[]> Paramètres : nom tel qu'envoyé (ex. « status[] ») => valeurs, dans l'ordre */
	public $query = [];
	/** @var array<string, string> En-têtes, noms en minuscules */
	public $headers = [];
	/** @var string Corps */
	public $body = '';
	/** @var string Origine utilisée pour les URL renvoyées (ex. https://thirdparty.qonto.com ou http://127.0.0.1:8092) */
	public $origin = '';
	/** @var bool Requête reçue sur le port direct (routes /__mock/ autorisées) */
	public $direct = true;

	/**
	 * Lire une chaîne de requête à la manière de Rack : les noms répétés gardent toutes leurs valeurs.
	 *
	 * @param string $raw Chaîne de requête
	 * @return array<string, string[]>
	 */
	public static function parseQuery(string $raw): array
	{
		$out = [];
		foreach (explode('&', $raw) as $pair) {
			if ($pair === '') {
				continue;
			}
			$parts = explode('=', $pair, 2);
			$name = urldecode($parts[0]);
			$out[$name][] = isset($parts[1]) ? urldecode($parts[1]) : '';
		}
		return $out;
	}

	/**
	 * Première valeur d'un paramètre.
	 *
	 * @param string      $name    Nom
	 * @param string|null $default Valeur par défaut
	 * @return string|null
	 */
	public function param(string $name, ?string $default = null): ?string
	{
		return $this->query[$name][0] ?? $default;
	}

	/**
	 * Toutes les valeurs d'un paramètre liste, envoyé comme « nom[]=a&nom[]=b », « nom=a&nom=b » ou, comme le fait
	 * http_build_query() de PHP, « nom[0]=a&nom[1]=b ».
	 *
	 * @param string $name Nom sans crochets
	 * @return string[]
	 */
	public function list(string $name): array
	{
		$out = [];
		foreach ($this->query as $key => $values) {
			if ($key === $name || $key === $name . '[]' || (strncmp($key, $name . '[', strlen($name) + 1) === 0 && preg_match('/^\[\d+\]$/', substr($key, strlen($name))))) {
				$out = array_merge($out, $values);
			}
		}
		return $out;
	}

	/**
	 * Corps JSON décodé (null s'il est absent ou invalide).
	 *
	 * @return mixed
	 */
	public function json()
	{
		return ($this->body === '') ? null : json_decode($this->body, true);
	}
}

class Response
{
	/** @var int */
	public $status;
	/** @var array<string, string> */
	public $headers;
	/** @var string */
	public $body;

	/**
	 * @param int                   $status  Code HTTP
	 * @param string                $body    Corps
	 * @param array<string, string> $headers En-têtes
	 */
	public function __construct(int $status, string $body = '', array $headers = [])
	{
		$this->status = $status;
		$this->body = $body;
		$this->headers = $headers;
	}

	/**
	 * Réponse JSON.
	 *
	 * @param int                   $status  Code HTTP
	 * @param mixed                 $data    Données
	 * @param array<string, string> $headers En-têtes supplémentaires
	 * @return self
	 */
	public static function json(int $status, $data, array $headers = []): self
	{
		return new self($status, (string) json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), ['Content-Type' => 'application/json; charset=utf-8'] + $headers);
	}

	/**
	 * Réponse d'erreur au format de l'API : {"errors": [{"code", "detail", "source"?}]}.
	 *
	 * @param int                        $status  Code HTTP
	 * @param string                     $code    Code d'erreur
	 * @param string                     $detail  Message
	 * @param array<string, string>|null $source  Source (pointer ou parameter)
	 * @param array<string, string>      $headers En-têtes supplémentaires
	 * @return self
	 */
	public static function error(int $status, string $code, string $detail, ?array $source = null, array $headers = []): self
	{
		$error = ['code' => $code, 'detail' => $detail];
		if ($source !== null) {
			$error['source'] = $source;
		}
		return self::json($status, ['errors' => [$error]], $headers);
	}

	/** @var array<int, string> */
	const REASONS = [
		100 => 'Continue', 200 => 'OK', 201 => 'Created', 204 => 'No Content', 400 => 'Bad Request', 401 => 'Unauthorized',
		403 => 'Forbidden', 404 => 'Not Found', 405 => 'Method Not Allowed', 408 => 'Request Timeout', 411 => 'Length Required',
		413 => 'Payload Too Large', 422 => 'Unprocessable Entity', 429 => 'Too Many Requests', 500 => 'Internal Server Error',
		502 => 'Bad Gateway', 503 => 'Service Unavailable', 504 => 'Gateway Timeout',
	];

	/**
	 * Réponse sérialisée pour la connexion (fermée après la réponse).
	 *
	 * @return string
	 */
	public function serialize(): string
	{
		$out = 'HTTP/1.1 ' . $this->status . ' ' . (self::REASONS[$this->status] ?? 'Status') . "\r\n";
		$headers = $this->headers + ['Content-Length' => (string) strlen($this->body), 'Connection' => 'close', 'Date' => gmdate('D, d M Y H:i:s') . ' GMT'];
		foreach ($headers as $name => $value) {
			$out .= $name . ': ' . $value . "\r\n";
		}
		return $out . "\r\n" . $this->body;
	}
}

class Http
{
	/** Taille maximale des en-têtes et du corps d'une requête */
	const MAX_HEADERS = 65536;
	const MAX_BODY = 10485760;

	/**
	 * Lire la ligne de requête et les en-têtes sur une connexion.
	 *
	 * @param resource $conn Connexion
	 * @return array{0:string, 1:array<string, string>}|null Ligne de requête et en-têtes, null si la connexion est vide
	 */
	public static function readHead($conn): ?array
	{
		$line = fgets($conn, 8192);
		if ($line === false || trim($line) === '') {
			return null;
		}
		$headers = [];
		$size = strlen($line);
		while (($h = fgets($conn, 8192)) !== false) {
			$size += strlen($h);
			if ($size > self::MAX_HEADERS) {
				return null;
			}
			$h = rtrim($h, "\r\n");
			if ($h === '') {
				break;
			}
			$p = strpos($h, ':');
			if ($p !== false) {
				$headers[strtolower(trim(substr($h, 0, $p)))] = trim(substr($h, $p + 1));
			}
		}
		return [rtrim($line, "\r\n"), $headers];
	}

	/**
	 * Lire une requête complète (corps compris) après la ligne de requête et les en-têtes.
	 *
	 * @param resource             $conn    Connexion
	 * @param string               $line    Ligne de requête
	 * @param array<string,string> $headers En-têtes
	 * @param string               $origin  Origine des URL renvoyées
	 * @param bool                 $direct  Port direct
	 * @return Request|Response              Requête, ou réponse d'erreur si elle est illisible
	 */
	public static function readRequest($conn, string $line, array $headers, string $origin, bool $direct)
	{
		if (!preg_match('#^([A-Z]+) (\S+) HTTP/1\.[01]$#', $line, $m)) {
			return Response::error(400, 'bad_request', 'Malformed request line');
		}
		$req = new Request();
		$req->method = $m[1];
		$target = $m[2];
		if (preg_match('#^https?://[^/]+(/.*)?$#', $target, $mm)) {
			$target = $mm[1] ?? '/';
		}
		$q = strpos($target, '?');
		$req->path = rawurldecode($q === false ? $target : substr($target, 0, $q));
		$req->rawQuery = ($q === false) ? '' : substr($target, $q + 1);
		$req->query = Request::parseQuery($req->rawQuery);
		$req->headers = $headers;
		$req->origin = $origin;
		$req->direct = $direct;

		if (isset($headers['transfer-encoding']) && stripos($headers['transfer-encoding'], 'chunked') !== false) {
			return Response::error(411, 'length_required', 'Chunked request bodies are not supported by the mock');
		}
		$length = (int) ($headers['content-length'] ?? 0);
		if ($length > self::MAX_BODY) {
			return Response::error(413, 'payload_too_large', 'Request body too large');
		}
		if ($length > 0) {
			// curl attend « 100 Continue » avant d'envoyer un corps de plus de 1 Ko
			if (isset($headers['expect']) && strcasecmp($headers['expect'], '100-continue') === 0) {
				fwrite($conn, "HTTP/1.1 100 Continue\r\n\r\n");
			}
			$body = '';
			while (strlen($body) < $length && !feof($conn)) {
				$chunk = fread($conn, $length - strlen($body));
				if ($chunk === false || $chunk === '') {
					break;
				}
				$body .= $chunk;
			}
			$req->body = $body;
		}
		return $req;
	}
}
