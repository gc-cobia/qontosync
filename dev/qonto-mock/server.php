<?php
/*
 * QontoSync faux serveur Qonto (développement seulement) : émule l'API Qonto utilisée par le module, sur la fausse base
 * de dev/qonto-mock/data/ (générée par generate.php).
 *
 * Deux points d'entrée, sur 127.0.0.1 :
 *   - port direct (8092) : HTTP simple, http://127.0.0.1:8092/v2/... (production) et /sandbox/v2/... (sandbox), plus
 *     les routes de pilotage /__mock/... (voir lib/MockApi.php) ;
 *   - port proxy (8093) : proxy HTTPS pour Dolibarr (MAIN_PROXY_*) ou curl --proxy. Les connexions CONNECT vers
 *     thirdparty.qonto.com ou thirdparty-sandbox.staging.qonto.co (nom lu dans le SNI du client) sont servies par le
 *     faux serveur avec le certificat de var/certs/ (le client doit faire confiance à var/certs/ca.pem) ; les autres
 *     sont relayées telles quelles vers leur destination (sauf QONTO_MOCK_TUNNEL=0), sans déchiffrement.
 *
 * Usage : dev/php/php dev/qonto-mock/server.php [--http-port N] [--proxy-port N|0] [--keep-state]
 * (dev/qonto-mock/serve.sh le lance en arrière-plan). Chaque connexion est traitée dans un processus enfant.
 */

namespace QontoMock;

require_once __DIR__ . '/lib/Http.php';
require_once __DIR__ . '/lib/Store.php';
require_once __DIR__ . '/lib/MockApi.php';
require_once __DIR__ . '/lib/Certs.php';

error_reporting(E_ALL);
ini_set('display_errors', 'stderr');
ini_set('memory_limit', '512M');
date_default_timezone_set('UTC');

const LISTEN = '127.0.0.1';
const IO_TIMEOUT = 30;

/**
 * Ligne de journal sur la sortie standard.
 *
 * @param string $message Message
 */
function logLine(string $message): void
{
	fwrite(STDOUT, '[' . date('Y-m-d H:i:s') . '] ' . $message . "\n");
}

/**
 * Envoyer une réponse et fermer la connexion.
 *
 * @param resource $conn Connexion
 * @param Response $res  Réponse
 */
function send($conn, Response $res): void
{
	@fwrite($conn, $res->serialize());
	@fclose($conn);
}

/**
 * Nom d'hôte du SNI d'un ClientHello TLS, lu sans le consommer (MSG_PEEK).
 *
 * @param resource $conn Connexion
 * @return string|null Nom en minuscules, '' si le client n'envoie pas de SNI, null si ce n'est pas du TLS
 */
function peekSni($conn): ?string
{
	$data = '';
	$deadline = microtime(true) + 10;
	while (microtime(true) < $deadline) {
		$r = [$conn];
		$w = $e = null;
		if (!@stream_select($r, $w, $e, 1)) {
			continue;
		}
		$data = (string) stream_socket_recvfrom($conn, 16389, STREAM_PEEK);
		if ($data === '' || ord($data[0]) !== 0x16) {
			return null;
		}
		if (strlen($data) >= 5 && strlen($data) >= 5 + unpack('n', substr($data, 3, 2))[1]) {
			break;
		}
		usleep(20000);
	}
	// Enregistrement (5) + en-tête de handshake (4) + version (2) + aléa (32)
	$p = 5 + 4 + 2 + 32;
	$n = strlen($data);
	if ($n < $p + 1 || ord($data[5]) !== 0x01) {
		return null;
	}
	$p += 1 + ord($data[$p]);                                   // session_id
	if ($p + 2 > $n) {
		return '';
	}
	$p += 2 + unpack('n', substr($data, $p, 2))[1];             // cipher_suites
	if ($p + 1 > $n) {
		return '';
	}
	$p += 1 + ord($data[$p]);                                   // compression_methods
	if ($p + 2 > $n) {
		return '';
	}
	$end = min($n, $p + 2 + unpack('n', substr($data, $p, 2))[1]);
	$p += 2;
	while ($p + 4 <= $end) {
		$type = unpack('n', substr($data, $p, 2))[1];
		$len = unpack('n', substr($data, $p + 2, 2))[1];
		$p += 4;
		if ($type === 0 && $p + 5 <= $end && ord($data[$p + 2]) === 0) {
			$nameLen = unpack('n', substr($data, $p + 3, 2))[1];
			return strtolower(substr($data, $p + 5, $nameLen));
		}
		$p += $len;
	}
	return '';
}

/**
 * Relayer une connexion telle quelle vers sa destination (tunnel CONNECT d'un hôte qui n'est pas Qonto).
 *
 * @param resource $conn   Connexion du client
 * @param string   $target Destination hôte:port
 */
function tunnel($conn, string $target): void
{
	$upstream = @stream_socket_client('tcp://' . $target, $errno, $errstr, 10);
	if ($upstream === false) {
		logLine('tunnel ' . $target . ' impossible : ' . $errstr);
		@fclose($conn);
		return;
	}
	logLine('tunnel ' . $target);
	$peers = [(int) $conn => $upstream, (int) $upstream => $conn];
	$idle = time();
	while (time() - $idle < 300) {
		$r = [$conn, $upstream];
		$w = $e = null;
		$ready = @stream_select($r, $w, $e, 5);
		if ($ready === false) {
			break;
		}
		foreach ($r as $from) {
			$chunk = fread($from, 65536);
			if ($chunk === false || $chunk === '') {
				@fclose($conn);
				@fclose($upstream);
				return;
			}
			fwrite($peers[(int) $from], $chunk);
			$idle = time();
		}
	}
	@fclose($conn);
	@fclose($upstream);
}

/**
 * Traiter une connexion (dans le processus enfant).
 *
 * @param resource $conn   Connexion
 * @param bool     $proxy  Reçue sur le port proxy
 * @param MockApi  $api    API
 * @param Certs    $certs  Certificats
 * @param int      $port   Port d'écoute
 * @param bool     $allowTunnel Relayer les hôtes qui ne sont pas Qonto
 */
function serveConnection($conn, bool $proxy, MockApi $api, Certs $certs, int $port, bool $allowTunnel): void
{
	stream_set_timeout($conn, IO_TIMEOUT);
	$head = Http::readHead($conn);
	if ($head === null) {
		@fclose($conn);
		return;
	}
	[$line, $headers] = $head;
	$label = $proxy ? 'proxy' : 'direct';
	$origin = 'http://' . ($headers['host'] ?? (LISTEN . ':' . $port));

	if ($proxy) {
		$qontoHosts = [MockApi::HOST_PRODUCTION, MockApi::HOST_SANDBOX];
		if (preg_match('#^CONNECT (\S+:\d+) HTTP/1\.[01]$#', $line, $m)) {
			fwrite($conn, "HTTP/1.1 200 Connection Established\r\n\r\n");
			$sni = peekSni($conn);
			if ($sni === null || !in_array($sni, $qontoHosts, true)) {
				if ($allowTunnel) {
					tunnel($conn, $m[1]);
				} else {
					logLine('tunnel refusé vers ' . $m[1] . ' (SNI ' . ($sni ?? 'absent') . ')');
					@fclose($conn);
				}
				return;
			}
			$tls = ['ssl' => [
				'local_cert' => $certs->serverFile(),
				'verify_peer' => false,
				'alpn_protocols' => 'http/1.1',
			]];
			// stream_context_set_options() remplace la forme à deux arguments depuis PHP 8.3
			function_exists('stream_context_set_options') ? stream_context_set_options($conn, $tls) : stream_context_set_option($conn, $tls);
			if (!@stream_socket_enable_crypto($conn, true, STREAM_CRYPTO_METHOD_TLSv1_2_SERVER | STREAM_CRYPTO_METHOD_TLSv1_3_SERVER)) {
				logLine('TLS refusé par le client pour ' . $sni . ' : fait-il confiance à ' . $certs->caFile() . ' ?');
				@fclose($conn);
				return;
			}
			$head = Http::readHead($conn);
			if ($head === null) {
				@fclose($conn);
				return;
			}
			[$line, $headers] = $head;
			$origin = 'https://' . preg_replace('/:443$/', '', $headers['host'] ?? $sni);
			$label = 'proxy ' . $sni;
		} else {
			// Proxy HTTP en clair (cible absolue « GET http://hôte/... ») : seulement pour les hôtes Qonto
			$host = preg_match('#^[A-Z]+ http://([^/:\s]+)#i', $line, $m) ? strtolower($m[1]) : '';
			if (!in_array($host, $qontoHosts, true)) {
				send($conn, Response::error(502, 'bad_gateway', 'The QontoSync mock proxy only serves the Qonto API hosts over plain HTTP'));
				return;
			}
			$origin = 'http://' . $host;
			$label = 'proxy http ' . $host;
		}
	}

	$start = microtime(true);
	$req = Http::readRequest($conn, $line, $headers, $origin, !$proxy);
	try {
		$res = ($req instanceof Request) ? $api->handle($req) : $req;
	} catch (\Throwable $e) {
		logLine('ERREUR ' . get_class($e) . ' : ' . $e->getMessage() . ' (' . basename($e->getFile()) . ':' . $e->getLine() . ')');
		$res = Response::error(500, 'internal_error', 'QontoSync mock error: ' . $e->getMessage());
	}
	send($conn, $res);
	logLine(sprintf('%d %s (%s, %s) %d ms', $res->status, ($req instanceof Request) ? $req->method . ' ' . $req->path . ($req->rawQuery !== '' ? '?' . $req->rawQuery : '') : $line, $label, $res->headers['X-Qonto-Mock-Mode'] ?? '-', (int) round((microtime(true) - $start) * 1000)));
}

/* ---------- Démarrage ---------- */

$opts = getopt('', ['http-port:', 'proxy-port:', 'keep-state', 'help']);
if (isset($opts['help'])) {
	fwrite(STDOUT, "Usage: php server.php [--http-port N] [--proxy-port N|0] [--keep-state]\n");
	exit(0);
}
$httpPort = (int) ($opts['http-port'] ?? getenv('QONTO_MOCK_HTTP_PORT') ?: 8092);
$proxyPort = (int) ($opts['proxy-port'] ?? (getenv('QONTO_MOCK_PROXY_PORT') !== false ? getenv('QONTO_MOCK_PROXY_PORT') : 8093));
$allowTunnel = (getenv('QONTO_MOCK_TUNNEL') !== '0');
$varDir = getenv('QONTO_MOCK_VAR_DIR') ?: __DIR__ . '/var';

$store = new Store(__DIR__ . '/data', $varDir . '/state');
$store->preload();
if (!isset($opts['keep-state'])) {
	$store->reset();
}
$store->signingSecret();
$certs = new Certs($varDir . '/certs');
if ($proxyPort > 0 && $certs->ensure()) {
	logLine('certificats créés dans ' . dirname($certs->caFile()));
}
$api = new MockApi($store);

$servers = [];
foreach ([[$httpPort, false], [$proxyPort, true]] as [$port, $isProxy]) {
	if ($port <= 0) {
		continue;
	}
	$server = @stream_socket_server('tcp://' . LISTEN . ':' . $port, $errno, $errstr);
	if ($server === false) {
		fwrite(STDERR, 'Écoute impossible sur ' . LISTEN . ':' . $port . ' : ' . $errstr . "\n");
		exit(1);
	}
	$servers[(int) $server] = [$server, $isProxy, $port];
}
if (!$servers) {
	fwrite(STDERR, "Aucun port d'écoute\n");
	exit(1);
}

$running = true;
$forking = function_exists('pcntl_fork');
if ($forking) {
	pcntl_async_signals(true);
	pcntl_signal(SIGCHLD, static function () {
		while (pcntl_waitpid(-1, $status, WNOHANG) > 0) {
		}
	});
	foreach ([SIGTERM, SIGINT] as $sig) {
		pcntl_signal($sig, static function () use (&$running) {
			$running = false;
		});
	}
}

$cred = $store->data('credentials');
logLine('faux serveur Qonto prêt : http://' . LISTEN . ':' . $httpPort . ' (direct, sandbox sous /sandbox)'
	. ($proxyPort > 0 ? ', proxy ' . LISTEN . ':' . $proxyPort . ' (CA ' . $certs->caFile() . ')' : '')
	. ', identifiants ' . $cred['slug'] . ' (dev/qonto-mock/data/credentials.json)');

while ($running) {
	$read = array_map(static fn($s) => $s[0], $servers);
	$w = $e = null;
	if (!@stream_select($read, $w, $e, 1)) {
		continue;
	}
	foreach ($read as $server) {
		$conn = @stream_socket_accept($server, 0);
		if ($conn === false) {
			continue;
		}
		[, $isProxy, $port] = $servers[(int) $server];
		$pid = $forking ? pcntl_fork() : -1;
		if ($pid === 0) {
			pcntl_signal(SIGCHLD, SIG_DFL);
			pcntl_signal(SIGTERM, SIG_DFL);
			pcntl_signal(SIGINT, SIG_DFL);
			foreach ($servers as [$s]) {
				fclose($s);
			}
			serveConnection($conn, $isProxy, $api, $certs, $port, $allowTunnel);
			exit(0);
		}
		if ($pid > 0) {
			fclose($conn);
		} else {
			serveConnection($conn, $isProxy, $api, $certs, $port, $allowTunnel);
		}
	}
}
foreach ($servers as [$s]) {
	fclose($s);
}
logLine('faux serveur Qonto arrêté');
