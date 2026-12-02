<?php
/*
 * QontoSync faux serveur Qonto : lecture des spécifications OpenAPI de la documentation locale (dev/docs-qonto/,
 * une page Markdown par point d'API, spécification dans un bloc ````yaml) et validation d'une réponse JSON contre
 * le schéma documenté. Sert au contrôle de conformité (check.php) : le faux serveur ne doit renvoyer que des
 * champs documentés, avec les bons types et valeurs.
 */

namespace QontoMock;

require_once __DIR__ . '/Yaml.php';

class OpenApi
{
	/** @var string Dossier de la documentation (dev/docs-qonto/api-reference/business-api) */
	private $docsDir;
	/** @var array<string, array<string, mixed>> Spécifications déjà lues, par fichier */
	private $specs = [];

	/**
	 * @param string $docsDir Dossier api-reference/business-api de la documentation locale
	 */
	public function __construct(string $docsDir)
	{
		$this->docsDir = rtrim($docsDir, '/');
	}

	/**
	 * Spécification OpenAPI d'une page de la documentation.
	 *
	 * @param string $file Chemin relatif de la page (ex. transactions-statements/transactions/list-transactions.md)
	 * @return array<string, mixed>
	 */
	public function spec(string $file): array
	{
		if (!isset($this->specs[$file])) {
			$path = $this->docsDir . '/' . $file;
			if (!is_file($path)) {
				throw new \RuntimeException('Page de documentation absente : ' . $path . ' (lancez python3 dev/setup/sync-refs.py --only qonto)');
			}
			if (!preg_match('/^````yaml[^\n]*\n(.*?)^````/ms', (string) file_get_contents($path), $m)) {
				throw new \RuntimeException('Pas de bloc OpenAPI dans ' . $file);
			}
			$this->specs[$file] = (array) Yaml::parse($m[1]);
		}
		return $this->specs[$file];
	}

	/**
	 * Schéma de la réponse documentée pour une opération et un code HTTP (null si ce code n'est pas documenté).
	 *
	 * @param string $file   Page de la documentation
	 * @param string $method Méthode HTTP
	 * @param string $path   Chemin OpenAPI (ex. /v2/transactions/{id})
	 * @param int    $status Code HTTP
	 * @return array<string, mixed>|null
	 */
	public function responseSchema(string $file, string $method, string $path, int $status): ?array
	{
		$spec = $this->spec($file);
		$operation = $spec['paths'][$path][strtolower($method)] ?? null;
		if (!is_array($operation)) {
			throw new \RuntimeException('Opération ' . $method . ' ' . $path . ' absente de ' . $file);
		}
		$response = $operation['responses'][(string) $status] ?? null;
		if ($response === null) {
			return null;
		}
		$response = $this->resolve($spec, $response);
		$schema = $response['content']['application/json']['schema'] ?? null;
		return is_array($schema) ? $schema : ['type' => 'null'];
	}

	/**
	 * Schéma nommé de components/schemas.
	 *
	 * @param string $file Page de la documentation
	 * @param string $name Nom du schéma
	 * @return array<string, mixed>
	 */
	public function namedSchema(string $file, string $name): array
	{
		$spec = $this->spec($file);
		if (!isset($spec['components']['schemas'][$name])) {
			throw new \RuntimeException('Schéma ' . $name . ' absent de ' . $file);
		}
		return $spec['components']['schemas'][$name];
	}

	/**
	 * Valider une valeur (JSON décodé en tableaux associatifs) contre un schéma.
	 *
	 * @param string               $file   Page de la documentation (résolution des $ref)
	 * @param array<string, mixed> $schema Schéma
	 * @param mixed                $value  Valeur
	 * @param string               $where  Chemin de la valeur (messages)
	 * @return string[]                    Erreurs, vide si la valeur est conforme
	 */
	public function validate(string $file, array $schema, $value, string $where = '$'): array
	{
		return $this->check($this->spec($file), $schema, $value, $where);
	}

	/**
	 * @param array<string, mixed> $spec   Spécification
	 * @param array<string, mixed> $node   Nœud contenant peut-être un $ref
	 * @return array<string, mixed>
	 */
	private function resolve(array $spec, array $node): array
	{
		$guard = 0;
		while (isset($node['$ref'])) {
			if (++$guard > 20 || strncmp($node['$ref'], '#/', 2) !== 0) {
				throw new \RuntimeException('Référence non résolue : ' . $node['$ref']);
			}
			$target = $spec;
			foreach (explode('/', substr($node['$ref'], 2)) as $part) {
				$part = str_replace(['~1', '~0'], ['/', '~'], $part);
				if (!is_array($target) || !array_key_exists($part, $target)) {
					throw new \RuntimeException('Référence introuvable : ' . $node['$ref']);
				}
				$target = $target[$part];
			}
			// Les mots-clés voisins du $ref (description, nullable...) s'ajoutent à la cible
			$extra = $node;
			unset($extra['$ref']);
			$node = $extra + (array) $target;
		}
		return $node;
	}

	/**
	 * @param array<string, mixed> $spec   Spécification
	 * @param array<string, mixed> $schema Schéma
	 * @param mixed                $value  Valeur
	 * @param string               $where  Chemin
	 * @return string[]
	 */
	private function check(array $spec, array $schema, $value, string $where): array
	{
		$schema = $this->resolve($spec, $schema);
		$errors = [];

		foreach ($schema['allOf'] ?? [] as $sub) {
			$errors = array_merge($errors, $this->checkWithoutStrict($spec, (array) $sub, $value, $where, $schema));
		}
		foreach (['oneOf', 'anyOf'] as $kw) {
			if (!empty($schema[$kw])) {
				$branchErrors = null;
				foreach ($schema[$kw] as $sub) {
					$e = $this->check($spec, (array) $sub, $value, $where);
					if (!$e) {
						$branchErrors = [];
						break;
					}
					if ($branchErrors === null || count($e) < count($branchErrors)) {
						$branchErrors = $e;
					}
				}
				if ($branchErrors) {
					$errors[] = $where . ' : ne correspond à aucune variante de ' . $kw . ' (la plus proche : ' . $branchErrors[0] . ')';
				}
			}
		}

		$types = $schema['type'] ?? null;
		$types = ($types === null) ? [] : (array) $types;
		$nullable = !empty($schema['nullable']) || in_array('null', $types, true)
			|| (isset($schema['enum']) && in_array(null, (array) $schema['enum'], true));
		if ($value === null) {
			if (!$nullable && $types && !in_array('null', $types, true)) {
				$errors[] = $where . ' : null alors que le type est ' . implode('|', $types);
			}
			return $errors;
		}
		if ($types) {
			$ok = false;
			foreach ($types as $type) {
				if ($this->hasType($value, $type)) {
					$ok = true;
					break;
				}
			}
			if (!$ok) {
				$errors[] = $where . ' : type ' . $this->typeOf($value) . ' alors que le type est ' . implode('|', $types);
				return $errors;
			}
		}
		if (isset($schema['enum']) && !in_array($value, (array) $schema['enum'], true)) {
			$errors[] = $where . ' : valeur ' . json_encode($value) . ' hors de l\'énumération ' . json_encode($schema['enum']);
		}
		if (is_string($value) && isset($schema['format'])) {
			$formats = [
				'uuid' => '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i',
				'date-time' => '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(\.\d+)?(Z|[+-]\d{2}:\d{2})$/',
				'date' => '/^\d{4}-\d{2}-\d{2}$/',
			];
			if (isset($formats[$schema['format']]) && !preg_match($formats[$schema['format']], $value)) {
				$errors[] = $where . ' : ' . json_encode($value) . ' n\'est pas au format ' . $schema['format'];
			}
		}
		if (is_string($value) && isset($schema['pattern']) && !@preg_match('/' . str_replace('/', '\/', $schema['pattern']) . '/u', $value)) {
			$errors[] = $where . ' : ' . json_encode($value) . ' ne suit pas le motif ' . $schema['pattern'];
		}

		if (is_array($value) && ($value === [] || !array_is_list($value) || in_array('object', $types, true))) {
			if (in_array('object', $types, true) || isset($schema['properties'])) {
				$errors = array_merge($errors, $this->checkObject($spec, $schema, $value, $where, true));
			}
		}
		if (is_array($value) && array_is_list($value) && isset($schema['items'])) {
			foreach ($value as $i => $item) {
				$errors = array_merge($errors, $this->check($spec, (array) $schema['items'], $item, $where . '[' . $i . ']'));
			}
		}
		return $errors;
	}

	/**
	 * Valider une branche d'allOf : les propriétés des autres branches ne sont pas « inconnues ».
	 *
	 * @param array<string, mixed> $spec   Spécification
	 * @param array<string, mixed> $sub    Branche
	 * @param mixed                $value  Valeur
	 * @param string               $where  Chemin
	 * @param array<string, mixed> $parent Schéma qui porte l'allOf
	 * @return string[]
	 */
	private function checkWithoutStrict(array $spec, array $sub, $value, string $where, array $parent): array
	{
		$sub = $this->resolve($spec, $sub);
		$all = $this->allProperties($spec, $parent);
		$merged = $sub;
		$merged['properties'] = ($sub['properties'] ?? []) + array_fill_keys(array_keys($all), []);
		return $this->check($spec, $merged, $value, $where);
	}

	/**
	 * Propriétés déclarées par un schéma et ses branches allOf.
	 *
	 * @param array<string, mixed> $spec   Spécification
	 * @param array<string, mixed> $schema Schéma
	 * @return array<string, mixed>
	 */
	private function allProperties(array $spec, array $schema): array
	{
		$schema = $this->resolve($spec, $schema);
		$props = $schema['properties'] ?? [];
		foreach ($schema['allOf'] ?? [] as $sub) {
			$props += $this->allProperties($spec, (array) $sub);
		}
		return $props;
	}

	/**
	 * @param array<string, mixed> $spec   Spécification
	 * @param array<string, mixed> $schema Schéma objet
	 * @param array<mixed>         $value  Objet
	 * @param string               $where  Chemin
	 * @param bool                 $strict Signaler les propriétés non documentées
	 * @return string[]
	 */
	private function checkObject(array $spec, array $schema, array $value, string $where, bool $strict): array
	{
		$errors = [];
		$props = $this->allProperties($spec, $schema);
		foreach ((array) ($schema['required'] ?? []) as $req) {
			if (!array_key_exists($req, $value)) {
				$errors[] = $where . ' : propriété obligatoire absente « ' . $req . ' »';
			}
		}
		foreach ($value as $key => $item) {
			if (isset($schema['properties'][$key])) {
				$errors = array_merge($errors, $this->check($spec, (array) $schema['properties'][$key], $item, $where . '.' . $key));
			} elseif (isset($props[$key])) {
				continue; // Validée par la branche allOf qui la déclare
			} elseif (isset($schema['additionalProperties']) && is_array($schema['additionalProperties'])) {
				$errors = array_merge($errors, $this->check($spec, $schema['additionalProperties'], $item, $where . '.' . $key));
			} elseif ($strict && $props && ($schema['additionalProperties'] ?? null) !== true) {
				$errors[] = $where . ' : propriété non documentée « ' . $key . ' »';
			}
		}
		return $errors;
	}

	/**
	 * @param mixed  $value Valeur
	 * @param string $type  Type JSON Schema
	 * @return bool
	 */
	private function hasType($value, string $type): bool
	{
		switch ($type) {
			case 'string':
				return is_string($value);
			case 'integer':
				return is_int($value) || (is_float($value) && floor($value) === $value);
			case 'number':
				return is_int($value) || is_float($value);
			case 'boolean':
				return is_bool($value);
			case 'array':
				return is_array($value) && array_is_list($value);
			case 'object':
				return is_array($value) && ($value === [] || !array_is_list($value));
			case 'null':
				return $value === null;
		}
		return true;
	}

	/**
	 * @param mixed $value Valeur
	 * @return string
	 */
	private function typeOf($value): string
	{
		if (is_array($value)) {
			return array_is_list($value) && $value !== [] ? 'array' : 'object';
		}
		return gettype($value);
	}

	/**
	 * Couverture d'une réponse par rapport à son schéma, au-delà de la validation : pour chaque objet rencontré, quelles
	 * propriétés documentées (obligatoires ou non) sont présentes, et objets ou listes vides du mauvais genre ({} / []).
	 * La valeur doit être décodée en objets (json_decode sans « true ») pour distinguer {} de [].
	 *
	 * @param string               $file     Page de la documentation
	 * @param array<string, mixed> $schema   Schéma
	 * @param mixed                $value    Valeur décodée en objets
	 * @param array<string, int[]> $coverage Cumul : chemin de propriété => [objets parents vus, objets où elle est présente]
	 * @param string[]             $errors   Cumul des erreurs de genre
	 * @param string               $where    Chemin (forme normalisée, listes en [])
	 */
	public function coverage(string $file, array $schema, $value, array &$coverage, array &$errors, string $where = '$'): void
	{
		$spec = $this->spec($file);
		$schema = $this->resolve($spec, $schema);
		// Variante oneOf/anyOf retenue : celle qui valide la valeur (la première, sinon aucune)
		foreach (['oneOf', 'anyOf'] as $kw) {
			if (!empty($schema[$kw])) {
				$plain = json_decode((string) json_encode($value), true);
				foreach ($schema[$kw] as $sub) {
					if (!$this->check($spec, (array) $sub, $plain, $where)) {
						$this->coverage($file, (array) $sub, $value, $coverage, $errors, $where);
						break;
					}
				}
			}
		}
		$types = (array) ($schema['type'] ?? []);
		$props = $this->allProperties($spec, $schema);
		if ($value instanceof \stdClass) {
			if ($types && !in_array('object', $types, true)) {
				$errors[] = $where . ' : objet alors que le type est ' . implode('|', $types);
				return;
			}
			$present = get_object_vars($value);
			foreach ($props as $name => $propSchema) {
				$path = $where . '.' . $name;
				$coverage[$path][0] = ($coverage[$path][0] ?? 0) + 1;
				$coverage[$path][1] = ($coverage[$path][1] ?? 0);
				if (array_key_exists($name, $present)) {
					$coverage[$path][1]++;
					$this->coverage($file, (array) $propSchema, $present[$name], $coverage, $errors, $path);
				}
			}
			if (isset($schema['additionalProperties']) && is_array($schema['additionalProperties'])) {
				foreach ($present as $name => $item) {
					if (!isset($props[$name])) {
						$this->coverage($file, $schema['additionalProperties'], $item, $coverage, $errors, $where . '.*');
					}
				}
			}
		} elseif (is_array($value)) {
			if ($types && !in_array('array', $types, true)) {
				$errors[] = $where . ' : liste' . ($value === [] ? ' vide []' : '') . ' alors que le type est ' . implode('|', $types) . ($value === [] ? ' (attendu {})' : '');
				return;
			}
			if (isset($schema['items'])) {
				foreach ($value as $item) {
					$this->coverage($file, (array) $schema['items'], $item, $coverage, $errors, $where . '[]');
				}
			}
		}
	}

	/**
	 * Décrire un schéma en arbre lisible (propriétés, types, obligatoires, énumérations) : aide à écrire les données.
	 *
	 * @param string               $file   Page de la documentation
	 * @param array<string, mixed> $schema Schéma
	 * @param int                  $depth  Profondeur maximale
	 * @return string
	 */
	public function describe(string $file, array $schema, int $depth = 4): string
	{
		return $this->describeNode($this->spec($file), $schema, '', $depth);
	}

	/**
	 * @param array<string, mixed> $spec   Spécification
	 * @param array<string, mixed> $schema Schéma
	 * @param string               $indent Retrait
	 * @param int                  $depth  Profondeur restante
	 * @return string
	 */
	private function describeNode(array $spec, array $schema, string $indent, int $depth): string
	{
		$schema = $this->resolve($spec, $schema);
		$out = '';
		$props = $this->allProperties($spec, $schema);
		$required = (array) ($schema['required'] ?? []);
		foreach ($schema['allOf'] ?? [] as $sub) {
			$required = array_merge($required, (array) ($this->resolve($spec, (array) $sub)['required'] ?? []));
		}
		foreach ($props as $name => $prop) {
			$prop = $this->resolve($spec, (array) $prop);
			$type = implode('|', (array) ($prop['type'] ?? (isset($prop['oneOf']) ? 'oneOf' : (isset($prop['anyOf']) ? 'anyOf' : '?'))));
			if (!empty($prop['nullable'])) {
				$type .= '|null';
			}
			$line = $indent . $name . (in_array($name, $required, true) ? '*' : '') . ' : ' . $type;
			if (isset($prop['format'])) {
				$line .= ' (' . $prop['format'] . ')';
			}
			if (isset($prop['enum'])) {
				$line .= ' ' . json_encode($prop['enum']);
			}
			if (isset($prop['items'])) {
				$items = $this->resolve($spec, (array) $prop['items']);
				$line .= ' de ' . implode('|', (array) ($items['type'] ?? '?')) . (isset($items['enum']) ? ' ' . json_encode($items['enum']) : '');
			}
			$out .= $line . "\n";
			if ($depth > 1) {
				$child = $prop;
				if (isset($prop['items'])) {
					$child = $this->resolve($spec, (array) $prop['items']);
				}
				foreach (['oneOf', 'anyOf'] as $kw) {
					foreach ($child[$kw] ?? [] as $i => $variant) {
						$out .= $indent . '  [' . $kw . ' ' . $i . ']' . "\n" . $this->describeNode($spec, (array) $variant, $indent . '    ', $depth - 1);
					}
				}
				if (isset($child['properties']) || isset($child['allOf'])) {
					$out .= $this->describeNode($spec, $child, $indent . '  ', $depth - 1);
				}
			}
		}
		return $out;
	}
}
