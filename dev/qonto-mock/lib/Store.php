<?php
/*
 * QontoSync faux serveur Qonto : accès à la fausse base.
 *   - data/ : base statique commitée (generate.php), jamais modifiée par le serveur ;
 *   - var/state/ : copie de travail des écritures (factures rejetées ou payées), scénarios d'erreur et journal des
 *     requêtes. Remise à zéro au démarrage du serveur et par POST /__mock/reset : chaque test part de la base statique.
 * Chaque requête est traitée dans un processus enfant : l'état partagé passe par des fichiers verrouillés (flock).
 */

namespace QontoMock;

class Store
{
	/** @var string */
	private $dataDir;
	/** @var string */
	private $stateDir;
	/** @var array<string, mixed> Fichiers de data/ déjà lus */
	private $cache = [];

	/**
	 * @param string $dataDir  Dossier de la base statique
	 * @param string $stateDir Dossier de l'état
	 */
	public function __construct(string $dataDir, string $stateDir)
	{
		$this->dataDir = rtrim($dataDir, '/');
		$this->stateDir = rtrim($stateDir, '/');
		if (!is_dir($this->stateDir)) {
			mkdir($this->stateDir, 0700, true);
		}
	}

	/**
	 * Contenu d'un fichier JSON de la base statique (lu une fois par processus).
	 *
	 * @param string $name Nom sans extension (transactions, organization...)
	 * @return mixed
	 */
	public function data(string $name)
	{
		if (!array_key_exists($name, $this->cache)) {
			$file = $this->dataDir . '/' . $name . '.json';
			if (!is_file($file)) {
				throw new \RuntimeException('Fichier de la fausse base absent : ' . $file . ' (lancez dev/php/php dev/qonto-mock/generate.php)');
			}
			$this->cache[$name] = json_decode((string) file_get_contents($file), true);
		}
		return $this->cache[$name];
	}

	/**
	 * Précharger toute la base (avant de créer les processus enfants, qui en héritent).
	 */
	public function preload(): void
	{
		foreach (['credentials', 'organization', 'transactions', 'labels', 'statements', 'attachments', 'supplier_invoices', 'einvoicing_settings'] as $name) {
			$this->data($name);
		}
	}

	/**
	 * Chemin absolu d'un fichier de la base (justificatif, relevé...), null s'il sort de data/.
	 *
	 * @param string $path Chemin relatif à data/
	 * @return string|null
	 */
	public function filePath(string $path): ?string
	{
		$full = realpath($this->dataDir . '/' . $path);
		$root = realpath($this->dataDir);
		return ($full !== false && $root !== false && strncmp($full, $root . '/', strlen($root) + 1) === 0 && is_file($full)) ? $full : null;
	}

	/**
	 * Lire puis réécrire un fichier d'état JSON sous verrou exclusif.
	 *
	 * @param string   $name    Nom du fichier d'état
	 * @param callable $update  Reçoit la valeur courante (tableau), renvoie [nouvelle valeur, résultat]
	 * @return mixed            Résultat renvoyé par $update
	 */
	private function withState(string $name, callable $update)
	{
		$fh = fopen($this->stateDir . '/' . $name . '.json', 'c+');
		if ($fh === false) {
			throw new \RuntimeException('État illisible : ' . $name);
		}
		try {
			flock($fh, LOCK_EX);
			$raw = stream_get_contents($fh);
			$current = ($raw !== false && $raw !== '') ? (array) json_decode($raw, true) : [];
			[$next, $result] = $update($current);
			if ($next !== $current) {
				ftruncate($fh, 0);
				rewind($fh);
				fwrite($fh, (string) json_encode($next, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
				fflush($fh);
			}
			return $result;
		} finally {
			flock($fh, LOCK_UN);
			fclose($fh);
		}
	}

	/**
	 * Factures fournisseurs, écritures de la copie de travail appliquées.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public function supplierInvoices(): array
	{
		$changed = $this->withState('supplier_invoices', static fn(array $s) => [$s, $s]);
		$out = [];
		foreach ($this->data('supplier_invoices') as $si) {
			$out[] = $changed[$si['id']] ?? $si;
		}
		return $out;
	}

	/**
	 * Enregistrer une facture fournisseur modifiée dans la copie de travail.
	 *
	 * @param array<string, mixed> $invoice Facture complète
	 */
	public function saveSupplierInvoice(array $invoice): void
	{
		$this->withState('supplier_invoices', static function (array $s) use ($invoice) {
			$s[$invoice['id']] = $invoice;
			return [$s, null];
		});
	}

	/**
	 * Ajouter un scénario d'erreur.
	 *
	 * @param array<string, mixed> $scenario Scénario
	 * @return array<int, array<string, mixed>> Scénarios actifs
	 */
	public function addScenario(array $scenario): array
	{
		return $this->withState('scenarios', static function (array $s) use ($scenario) {
			$s[] = $scenario;
			return [$s, $s];
		});
	}

	/**
	 * @return array<int, array<string, mixed>> Scénarios actifs
	 */
	public function scenarios(): array
	{
		return $this->withState('scenarios', static fn(array $s) => [$s, $s]);
	}

	/**
	 * Retirer tous les scénarios d'erreur.
	 */
	public function clearScenarios(): void
	{
		$this->withState('scenarios', static fn(array $s) => [[], null]);
	}

	/**
	 * Prendre le premier scénario qui s'applique à une requête (son compteur « times » est décrémenté).
	 *
	 * @param string $method Méthode
	 * @param string $path   Chemin
	 * @param string $mode   production ou sandbox
	 * @return array<string, mixed>|null
	 */
	public function takeScenario(string $method, string $path, string $mode): ?array
	{
		return $this->withState('scenarios', static function (array $s) use ($method, $path, $mode) {
			foreach ($s as $i => $sc) {
				$m = strtoupper((string) ($sc['method'] ?? '*'));
				$p = (string) ($sc['path'] ?? '*');
				$md = (string) ($sc['mode'] ?? '*');
				if (($m === '*' || $m === $method) && ($md === '*' || $md === $mode) && fnmatch($p, $path)) {
					$times = (int) ($sc['times'] ?? 1);
					if ($times <= 1) {
						array_splice($s, $i, 1);
					} else {
						$s[$i]['times'] = $times - 1;
					}
					return [$s, $sc];
				}
			}
			return [$s, null];
		});
	}

	/**
	 * Journaliser une requête (consultable par GET /__mock/requests).
	 *
	 * @param array<string, mixed> $entry Entrée
	 */
	public function logRequest(array $entry): void
	{
		file_put_contents($this->stateDir . '/requests.jsonl', json_encode($entry, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n", FILE_APPEND | LOCK_EX);
	}

	/**
	 * @return array<int, array<string, mixed>> Requêtes journalisées depuis la dernière remise à zéro
	 */
	public function requests(): array
	{
		$file = $this->stateDir . '/requests.jsonl';
		if (!is_file($file)) {
			return [];
		}
		$out = [];
		foreach (file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
			$out[] = json_decode($line, true);
		}
		return $out;
	}

	/**
	 * Remettre la copie de travail à zéro : écritures, scénarios et journal.
	 */
	public function reset(): void
	{
		foreach (['supplier_invoices.json', 'scenarios.json', 'requests.jsonl'] as $file) {
			if (is_file($this->stateDir . '/' . $file)) {
				unlink($this->stateDir . '/' . $file);
			}
		}
	}

	/**
	 * Secret qui signe les URL de téléchargement (tiré une fois, gardé dans l'état).
	 *
	 * @return string
	 */
	public function signingSecret(): string
	{
		$file = $this->stateDir . '/signing-secret';
		if (!is_file($file)) {
			file_put_contents($file, bin2hex(random_bytes(16)), LOCK_EX);
		}
		return trim((string) file_get_contents($file));
	}
}
