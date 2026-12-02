<?php
/*
 * QontoSync faux serveur Qonto : certificats du proxy.
 * Une autorité de certification propre au poste (var/certs/ca.pem, jamais commitée) signe un certificat serveur pour les
 * noms d'hôte de l'API Qonto. Le client qui passe par le proxy (Dolibarr du lab, curl) fait confiance à ca.pem seulement :
 * aucun magasin de certificats du système n'est touché.
 */

namespace QontoMock;

class Certs
{
	/** Noms couverts par le certificat serveur */
	const HOSTS = ['thirdparty.qonto.com', 'thirdparty-sandbox.staging.qonto.co'];
	/** Durées de validité (jours) et marge de renouvellement du certificat serveur */
	const CA_DAYS = 3650;
	const LEAF_DAYS = 397;
	const RENEW_BEFORE_DAYS = 30;

	/** @var string */
	private $dir;

	/**
	 * @param string $dir Dossier des certificats (créé au besoin)
	 */
	public function __construct(string $dir)
	{
		$this->dir = rtrim($dir, '/');
	}

	/** @return string Certificat de l'autorité (à donner au client : curl.cainfo, curl --cacert) */
	public function caFile(): string
	{
		return $this->dir . '/ca.pem';
	}

	/** @return string Certificat serveur suivi de sa clé (option ssl local_cert) */
	public function serverFile(): string
	{
		return $this->dir . '/server.pem';
	}

	/**
	 * Créer l'autorité si elle manque, et le certificat serveur s'il manque, expire bientôt, ne couvre pas tous les noms
	 * ou n'a pas été signé par l'autorité en place.
	 *
	 * @return bool Vrai si un certificat a été créé
	 */
	public function ensure(): bool
	{
		if (!extension_loaded('openssl')) {
			throw new \RuntimeException('Extension PHP openssl absente');
		}
		if (!is_dir($this->dir)) {
			mkdir($this->dir, 0700, true);
		}
		$created = false;
		$old = umask(077);
		try {
			$config = $this->writeConfig();
			if (!is_file($this->caFile()) || !is_file($this->dir . '/ca.key')) {
				$this->createCa($config);
				$created = true;
			}
			if (!$this->serverIsValid()) {
				$this->createServer($config);
				$created = true;
			}
		} finally {
			umask($old);
		}
		return $created;
	}

	/**
	 * Configuration OpenSSL minimale (extensions X.509), indépendante de celle du système.
	 *
	 * @return string Chemin du fichier
	 */
	private function writeConfig(): string
	{
		$san = [];
		foreach (self::HOSTS as $i => $host) {
			$san[] = 'DNS.' . ($i + 1) . ' = ' . $host;
		}
		$cnf = "[ req ]\ndistinguished_name = dn\n[ dn ]\n"
			. "[ v3_ca ]\nbasicConstraints = critical, CA:TRUE, pathlen:0\nkeyUsage = critical, keyCertSign, cRLSign\nsubjectKeyIdentifier = hash\n"
			. "[ v3_server ]\nbasicConstraints = critical, CA:FALSE\nkeyUsage = critical, digitalSignature\nextendedKeyUsage = serverAuth\n"
			. "subjectKeyIdentifier = hash\nauthorityKeyIdentifier = keyid:always\nsubjectAltName = @san\n[ san ]\n" . implode("\n", $san) . "\n";
		$file = $this->dir . '/openssl.cnf';
		file_put_contents($file, $cnf);
		return $file;
	}

	/**
	 * @return \OpenSSLAsymmetricKey Clé EC P-256
	 */
	private static function newKey(string $config)
	{
		$key = openssl_pkey_new(['config' => $config, 'private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
		if ($key === false) {
			throw new \RuntimeException('Clé impossible à créer : ' . openssl_error_string());
		}
		return $key;
	}

	/**
	 * @param string $config Configuration OpenSSL
	 */
	private function createCa(string $config): void
	{
		$key = self::newKey($config);
		$dn = ['commonName' => 'QontoSync lab CA (' . gethostname() . ')', 'organizationName' => 'QontoSync dev lab'];
		$opts = ['config' => $config, 'digest_alg' => 'sha256', 'x509_extensions' => 'v3_ca'];
		$csr = openssl_csr_new($dn, $key, $opts);
		$cert = ($csr === false) ? false : openssl_csr_sign($csr, null, $key, self::CA_DAYS, $opts, random_int(1, PHP_INT_MAX));
		if ($cert === false) {
			throw new \RuntimeException('Autorité impossible à créer : ' . openssl_error_string());
		}
		openssl_x509_export($cert, $certPem);
		openssl_pkey_export($key, $keyPem, null, ['config' => $config]);
		file_put_contents($this->dir . '/ca.key', $keyPem);
		file_put_contents($this->caFile(), $certPem);
	}

	/**
	 * @param string $config Configuration OpenSSL
	 */
	private function createServer(string $config): void
	{
		$caCert = (string) file_get_contents($this->caFile());
		$caKey = openssl_pkey_get_private((string) file_get_contents($this->dir . '/ca.key'));
		if ($caKey === false) {
			throw new \RuntimeException('Clé de l\'autorité illisible : ' . $this->dir . '/ca.key');
		}
		$key = self::newKey($config);
		$opts = ['config' => $config, 'digest_alg' => 'sha256', 'x509_extensions' => 'v3_server'];
		$csr = openssl_csr_new(['commonName' => self::HOSTS[0], 'organizationName' => 'QontoSync dev lab'], $key, $opts);
		$cert = ($csr === false) ? false : openssl_csr_sign($csr, $caCert, $caKey, self::LEAF_DAYS, $opts, random_int(1, PHP_INT_MAX));
		if ($cert === false) {
			throw new \RuntimeException('Certificat serveur impossible à créer : ' . openssl_error_string());
		}
		openssl_x509_export($cert, $certPem);
		openssl_pkey_export($key, $keyPem, null, ['config' => $config]);
		file_put_contents($this->serverFile(), $certPem . $keyPem);
	}

	/**
	 * @return bool Vrai si le certificat serveur existe, couvre tous les noms, reste valide assez longtemps et vient de
	 *              l'autorité en place
	 */
	private function serverIsValid(): bool
	{
		if (!is_file($this->serverFile())) {
			return false;
		}
		$pem = (string) file_get_contents($this->serverFile());
		$info = openssl_x509_parse($pem);
		if ($info === false || $info['validTo_time_t'] < time() + 86400 * self::RENEW_BEFORE_DAYS) {
			return false;
		}
		$san = (string) ($info['extensions']['subjectAltName'] ?? '');
		foreach (self::HOSTS as $host) {
			if (strpos($san, 'DNS:' . $host) === false) {
				return false;
			}
		}
		return openssl_x509_verify($pem, (string) file_get_contents($this->caFile())) === 1;
	}
}
