<?php

/**
 * Integriq PDOK Connector
 *
 * Server-side connector for the Dutch PDOK Locatieserver v3.1 — proxies suggest,
 * lookup, free-text, and reverse-geocode calls; normalises the response into the
 * canonical OR PostalAddress schema; caches in APCu; writes lookup/reverse
 * results through to the OR `addresses` register; handles 429 backoff and a
 * 5-failure circuit breaker; emits structured observability log entries.
 *
 * Implements the `[openconnector]` subset of the Hydra umbrella
 * `shared-pdok-via-openconnector`.
 *
 * @category Connector
 * @package  OCA\Integriq\Connectors
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2024 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2024 Conduction B.V. <info@conduction.nl>
 *
 * @version GIT: <git-id>
 *
 * @link https://www.Integriq.nl
 */

declare(strict_types=1);

namespace OCA\Integriq\Connectors;

use OCA\Integriq\Service\Helper\RegisterSave;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Service\ObjectService;
use OCP\Http\Client\IClientService;
use OCP\Http\Client\IResponse;
use OCP\ICache;
use OCP\ICacheFactory;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Server-side connector for the PDOK Locatieserver v3.1.
 *
 * @SuppressWarnings(PHPMD.CouplingBetweenObjects)
 * @SuppressWarnings(PHPMD.ExcessiveClassComplexity)
 *
 * @SuppressWarnings(PHPMD.TooManyMethods) -- the lookup, cache, circuit and upstream steps are each named
 */
class PdokConnector implements PdokConnectorInterface {
	/**
	 * Base URL for the PDOK Locatieserver v3.1.
	 */
	private const BASE_URL = 'https://api.pdok.nl/bzk/locatieserver/search/v3_1';

	/**
	 * APCu cache key prefix for response caching.
	 */
	private const CACHE_PREFIX = 'pdok_connector';

	/**
	 * APCu cache key for circuit-breaker state.
	 */
	private const CIRCUIT_KEY = 'pdok_connector::circuit';

	/**
	 * TTL in seconds for the suggest/free endpoints (volatile query results).
	 */
	private const TTL_QUERY = 300;

	/**
	 * TTL in seconds for the lookup/reverse endpoints (stable resolved results).
	 */
	private const TTL_RESOLVED = 3600;

	/**
	 * Maximum retry attempts on 429.
	 */
	private const MAX_RETRIES = 3;

	/**
	 * Base delay in milliseconds for exponential backoff.
	 */
	private const BACKOFF_BASE_MS = 200;

	/**
	 * Cap on backoff delay in milliseconds.
	 */
	private const BACKOFF_CAP_MS = 5000;

	/**
	 * Consecutive failures that open the breaker.
	 */
	private const BREAKER_THRESHOLD = 5;

	/**
	 * Seconds the breaker stays open before allowing a half-open probe.
	 */
	private const BREAKER_OPEN_SECONDS = 30;

	/**
	 * OpenRegister register that holds the stored addresses.
	 */
	private const OR_REGISTER = 'integriq';

	/**
	 * OpenRegister schema of the stored addresses.
	 */
	private const OR_SCHEMA = 'addresses';

	/**
	 * Seconds a stored `fetchedAt` may lie in the future before it counts as stale.
	 */
	private const CLOCK_SKEW_SECONDS = 300;

	/**
	 * Cache for APCu-backed responses + breaker state.
	 *
	 * Nullable: if no cache backend is configured the connector still
	 * functions, just without caching or persistent breaker state.
	 *
	 * @var ICache|null
	 */
	private ?ICache $cache;

	/**
	 * Constructor.
	 *
	 * @param IClientService $clientService HTTP client factory.
	 * @param ICacheFactory $cacheFactory Cache factory (may not be available).
	 * @param LoggerInterface $logger Structured logger.
	 * @param ContainerInterface $container Container for graceful OR resolution.
	 */
	public function __construct(
		private readonly IClientService $clientService,
		ICacheFactory $cacheFactory,
		private readonly LoggerInterface $logger,
		private readonly ContainerInterface $container,
	) {
		try {
			$this->cache = $cacheFactory->createDistributed(self::CACHE_PREFIX);
		} catch (Throwable $e) {
			$this->logger->warning('PdokConnector: cache factory unavailable, proceeding uncached', ['exception' => $e->getMessage()]);
			$this->cache = null;
		}

	}//end __construct()

	/**
	 * Suggest addresses for an autocomplete query.
	 *
	 * @param string $query Search query (must be non-empty).
	 *
	 * @return array Normalised suggestion documents.
	 *
	 * @spec openspec/specs/pdok-adapter/spec.md#requirement-pdok-connector-class
	 */
	public function suggest(string $query): array {
		if (trim($query) === '') {
			return ['docs' => [], 'numFound' => 0];
		}

		return $this->fetch(query: new PdokQuery(endpoint: 'suggest', params: ['q' => $query, 'rows' => 10], ttl: self::TTL_QUERY, writeThrough: false));
	}//end suggest()

	/**
	 * Look up a single PDOK document by id.
	 *
	 * @param string $id PDOK identifier (e.g., `adr-0363200000218908`).
	 *
	 * @return array Normalised lookup document.
	 *
	 * @spec openspec/specs/pdok-adapter/spec.md#requirement-pdok-connector-class
	 */
	public function lookup(string $id): array {
		if (trim($id) === '') {
			return ['docs' => [], 'numFound' => 0];
		}

		return $this->fetch(query: new PdokQuery(endpoint: 'lookup', params: ['id' => $id], ttl: self::TTL_RESOLVED, writeThrough: true));
	}//end lookup()

	/**
	 * Free-text search.
	 *
	 * @param string $query Search query.
	 * @param int $rows Page size (default 10).
	 * @param int $start Page offset (default 0).
	 *
	 * @return array Normalised free-search documents.
	 *
	 * @spec openspec/specs/pdok-adapter/spec.md#requirement-pdok-connector-class
	 */
	public function free(string $query, int $rows = 10, int $start = 0): array {
		if (trim($query) === '') {
			return ['docs' => [], 'numFound' => 0];
		}

		$params = ['q' => $query, 'rows' => $rows, 'start' => $start];

		return $this->fetch(query: new PdokQuery(endpoint: 'free', params: $params, ttl: self::TTL_QUERY, writeThrough: false));
	}//end free()

	/**
	 * Reverse-geocode coordinates.
	 *
	 * @param float $lat Latitude (WGS84).
	 * @param float $lng Longitude (WGS84).
	 *
	 * @return array Normalised reverse-geocode document.
	 *
	 * @spec openspec/specs/pdok-adapter/spec.md#requirement-pdok-connector-class
	 */
	public function reverse(float $lat, float $lng): array {
		$params = ['type' => 'adres', 'lat' => $lat, 'lon' => $lng, 'rows' => 1];

		return $this->fetch(query: new PdokQuery(endpoint: 'reverse', params: $params, ttl: self::TTL_RESOLVED, writeThrough: true));
	}//end reverse()

	/**
	 * Answer one PDOK call: from the cache, from the addresses register
	 * (lookup and reverse only), or from upstream unless the circuit is open.
	 *
	 * @param PdokQuery $query The call.
	 *
	 * @return array Normalised envelope; `stale: true` when upstream could not answer.
	 *
	 * @spec openspec/specs/pdok-adapter/spec.md
	 */
	private function fetch(PdokQuery $query): array {
		$cacheKey = $this->cacheKey(endpoint: $query->endpoint, params: $query->params);
		$cached = $this->cacheGet(key: $cacheKey);
		if ($cached !== null) {
			return $cached;
		}

		// Check OR for an existing record before calling upstream (lookup/reverse only).
		if ($query->writeThrough === true) {
			$orHit = $this->orLookup(endpoint: $query->endpoint, params: $query->params);
			if ($orHit !== null) {
				$this->logCall(context: $this->callContext(query: $query, outcome: ['cache_hit' => true, 'or_hit' => true]));
				$this->cacheSet(key: $cacheKey, value: $orHit, ttl: $query->ttl);
				return $orHit;
			}
		}

		// Circuit breaker — short-circuit when open and no fallback is available.
		if ($this->circuitState() === 'open') {
			$this->logCall(context: $this->callContext(query: $query, outcome: ['circuit_state' => 'open']));
			return $this->staleAnswer(query: $query);
		}

		return $this->fetchUpstream(query: $query, cacheKey: $cacheKey);
	}//end fetch()

	/**
	 * Call upstream, cache and write through its answer, and log the call.
	 *
	 * @param PdokQuery $query    The call.
	 * @param string    $cacheKey The cache key the answer is stored under.
	 *
	 * @return array Normalised envelope; `stale: true` when upstream failed.
	 *
	 * @spec openspec/specs/pdok-adapter/spec.md
	 */
	private function fetchUpstream(PdokQuery $query, string $cacheKey): array {
		$started = microtime(true);
		try {
			$raw = $this->callPdok(endpoint: $query->endpoint, params: $query->params);
		} catch (PdokUpstreamException $e) {
			$this->logCall(
				context: $this->callContext(
					query: $query,
					outcome: ['upstream_latency_ms' => (int)((microtime(true) - $started) * 1000), 'http_status' => $e->getStatusCode()]
				)
			);
			return $this->staleAnswer(query: $query);
		}

		$normalised = $this->normaliseResponse(raw: $raw);

		$this->cacheSet(key: $cacheKey, value: $normalised, ttl: $query->ttl);

		if ($query->writeThrough === true) {
			foreach ($normalised['docs'] as $doc) {
				$this->writeThrough(doc: $doc);
			}
		}

		$this->logCall(
			context: $this->callContext(
				query: $query,
				outcome: ['upstream_latency_ms' => (int)((microtime(true) - $started) * 1000), 'http_status' => 200, 'write_through' => $query->writeThrough]
			)
		);

		return $normalised;
	}//end fetchUpstream()

	/**
	 * The observability context of one call: the defaults of a call that did
	 * not hit a cache or the register, overlaid with what happened.
	 *
	 * @param PdokQuery $query   The call.
	 * @param array     $outcome The context keys that differ from the defaults.
	 *
	 * @return array The log context, in its fixed key order.
	 *
	 * @spec openspec/specs/pdok-adapter/spec.md
	 */
	private function callContext(PdokQuery $query, array $outcome): array {
		$defaults = [
			'endpoint' => $query->endpoint,
			'cache_hit' => false,
			'or_hit' => false,
			'upstream_latency_ms' => null,
			'http_status' => null,
			'circuit_state' => null,
			'write_through' => false,
		];
		$context = array_replace($defaults, $outcome);
		if ($context['circuit_state'] === null) {
			$context['circuit_state'] = $this->circuitState();
		}

		return $context;
	}//end callContext()

	/**
	 * Issue the HTTP GET to PDOK with retry on 429 and circuit-breaker bookkeeping.
	 *
	 * @param string $endpoint One of suggest|lookup|free|reverse.
	 * @param array $params Query string parameters.
	 *
	 * @return array Raw decoded PDOK response (the `response` envelope is unwrapped).
	 *
	 * @throws PdokUpstreamException On 5xx, timeout, or 429 exhaustion.
	 */
	private function callPdok(string $endpoint, array $params): array {
		$client = $this->clientService->newClient();
		$url = self::BASE_URL . '/' . $endpoint;

		$attempt = 0;
		while ($attempt < self::MAX_RETRIES) {
			try {
				$response = $client->get($url, ['query' => $params, 'timeout' => 10]);
				$status = $response->getStatusCode();
				if ($status >= 200 && $status < 300) {
					$this->circuitOnSuccess();
					return $this->decodePdokBody(response: $response);
				}

				if ($status === 429) {
					$attempt++;
					$this->sleepBackoff(attempt: $attempt);
					continue;
				}

				$this->circuitOnFailure();
				throw new PdokUpstreamException("PDOK upstream returned HTTP $status", $status);
			} catch (PdokUpstreamException $e) {
				throw $e;
			} catch (Throwable $e) {
				$this->circuitOnFailure();
				throw new PdokUpstreamException(
					'PDOK upstream call failed: ' . $e->getMessage(),
					503
				);
			}//end try
		}//end while

		// 429 retries exhausted.
		$this->circuitOnFailure();
		throw new PdokUpstreamException('PDOK rate limit retries exhausted', 503);
	}//end callPdok()

	/**
	 * Decode the JSON body from a PDOK HTTP response.
	 *
	 * @param IResponse $response The Guzzle/NC HTTP response.
	 *
	 * @return array Decoded JSON envelope.
	 *
	 * @throws PdokUpstreamException When the body cannot be decoded.
	 */
	private function decodePdokBody(IResponse $response): array {
		$body = (string)$response->getBody();
		$json = json_decode($body, true);
		if (is_array($json) === false) {
			throw new PdokUpstreamException('PDOK response body is not valid JSON', 502);
		}

		return $json;
	}//end decodePdokBody()

	/**
	 * Normalise an entire PDOK response into `{docs[], numFound}`.
	 *
	 * @param array $raw The raw PDOK envelope.
	 *
	 * @return array Normalised payload.
	 */
	private function normaliseResponse(array $raw): array {
		$envelope = ($raw['response'] ?? $raw);
		$docs = ($envelope['docs'] ?? []);
		$numFound = (int)($envelope['numFound'] ?? count($docs));

		$normalised = [];
		foreach ($docs as $doc) {
			$normalised[] = $this->normalize(pdokDoc: $doc);
		}

		return ['docs' => $normalised, 'numFound' => $numFound];
	}//end normaliseResponse()

	/**
	 * Map a single PDOK document to the canonical PostalAddress shape.
	 *
	 * Missing fields map to `null` (never absent). `centroide_ll` WKT
	 * `"POINT(lng lat)"` becomes a GeoJSON Point `[lng, lat]` per RFC 7946.
	 *
	 * @param array $pdokDoc Raw PDOK document.
	 *
	 * @return array Canonical PostalAddress object.
	 */
	public function normalize(array $pdokDoc): array {
		$rawHouseNumber = ($pdokDoc['huisnummer'] ?? null);
		$houseLetter = ($pdokDoc['huisletter'] ?? null);
		$houseNumber = null;
		if ($rawHouseNumber !== null) {
			$houseNumber = (string)$rawHouseNumber;
			if ($houseLetter !== null && $houseLetter !== '') {
				$houseNumber .= (string)$houseLetter;
			}
		}

		return [
			'pdokId' => ($pdokDoc['id'] ?? null),
			'displayName' => ($pdokDoc['weergavenaam'] ?? null),
			'streetAddress' => ($pdokDoc['straatnaam'] ?? null),
			'houseNumber' => $houseNumber,
			'houseNumberAddition' => ($pdokDoc['huisnummertoevoeging'] ?? null),
			'postalCode' => ($pdokDoc['postcode'] ?? null),
			'addressLocality' => ($pdokDoc['woonplaatsnaam'] ?? null),
			'addressRegion' => ($pdokDoc['provincienaam'] ?? null),
			'addressCountry' => 'NL',
			'bagAddressId' => ($pdokDoc['nummeraanduiding_id'] ?? null),
			'bagBuildingId' => ($pdokDoc['pandid'] ?? null),
			'location' => $this->parseWkt(wkt: ($pdokDoc['centroide_ll'] ?? null)),
			'source' => 'pdok',
			'fetchedAt' => gmdate('Y-m-d\TH:i:s\Z'),
		];

	}//end normalize()

	/**
	 * Parse a WKT POINT into a GeoJSON Point geometry.
	 *
	 * @param string|null $wkt The WKT input like `POINT(4.882 52.371)`.
	 *
	 * @return array|null `{type: 'Point', coordinates: [lng, lat]}` or null.
	 */
	private function parseWkt(?string $wkt): ?array {
		if ($wkt === null) {
			return null;
		}

		if (preg_match('/POINT\\(([-\\d.]+)\\s+([-\\d.]+)\\)/i', $wkt, $matches) !== 1) {
			return null;
		}

		return ['type' => 'Point', 'coordinates' => [ (float)$matches[1], (float)$matches[2], ]];

	}//end parseWkt()

	/**
	 * Compute the APCu cache key for a normalised query.
	 *
	 * @param string $endpoint The PDOK endpoint name.
	 * @param array $params Query parameters (will be ksort-normalised).
	 *
	 * @return string Deterministic cache key.
	 */
	private function cacheKey(string $endpoint, array $params): string {
		ksort($params);
		$hash = hash('sha256', (string)json_encode($params));
		return self::CACHE_PREFIX . '::' . $endpoint . '::' . $hash;
	}//end cacheKey()

	/**
	 * Fetch a previously-cached normalised response.
	 *
	 * @param string $key The cache key.
	 *
	 * @return array|null The cached payload, or null when missing/unavailable.
	 */
	private function cacheGet(string $key): ?array {
		if ($this->cache === null) {
			return null;
		}

		$value = $this->cache->get($key);
		if (is_array($value) === true) {
			return $value;
		}

		return null;
	}//end cacheGet()

	/**
	 * Store a normalised response in the cache.
	 *
	 * @param string $key The cache key.
	 * @param array $value The payload to cache.
	 * @param int $ttl TTL in seconds.
	 *
	 * @return void
	 */
	private function cacheSet(string $key, array $value, int $ttl): void {
		if ($this->cache === null) {
			return;
		}

		$this->cache->set($key, $value, $ttl);

	}//end cacheSet()

	/**
	 * Look up an existing OR addresses record by its PDOK id.
	 *
	 * Only `lookup` has a stored answer. OpenRegister cannot select addresses near a
	 * point, so a stored reverse lookup used to answer whatever address came first.
	 *
	 * @param string $endpoint PDOK endpoint name.
	 * @param array $params Query parameters.
	 *
	 * @return array|null Cached normalised payload from OR, or null on miss.
	 */
	private function orLookup(string $endpoint, array $params): ?array {
		return $this->freshStored(docs: $this->storedDocs(endpoint: $endpoint, params: $params), pdokId: (string)($params['id'] ?? ''));
	}//end orLookup()

	/**
	 * The stored addresses a call names, whatever their age; none when the register cannot answer.
	 *
	 * @param string $endpoint PDOK endpoint name.
	 * @param array  $params   Query parameters.
	 *
	 * @return array The rows the register returned.
	 */
	private function storedDocs(string $endpoint, array $params): array {
		$objectService = $this->getOpenRegisterObjectService();
		$query = $this->storedQuery(endpoint: $endpoint, params: $params);
		if ($objectService === null || $query === null) {
			return [];
		}

		try {
			return $objectService->getMapper(register: 'integriq', schema: 'addresses')->findAll($query);
		} catch (Throwable $e) {
			$this->storedLookupFailed(endpoint: $endpoint, exception: $e);
			return [];
		}
	}//end storedDocs()

	/**
	 * The answer when PDOK cannot give one: the stored address of that id, flagged stale, else an empty stale envelope.
	 *
	 * @param PdokQuery $query The call.
	 *
	 * @return array Normalised envelope with `stale: true`.
	 *
	 * @spec openspec/specs/pdok-adapter/spec.md#requirement-graceful-degradation
	 */
	private function staleAnswer(PdokQuery $query): array {
		$first = $this->storedDoc(row: ($this->storedDocs(endpoint: $query->endpoint, params: $query->params)[0] ?? null));
		if ($first === null || ($first['pdokId'] ?? null) !== (string)($query->params['id'] ?? '')) {
			return ['docs' => [], 'numFound' => 0, 'stale' => true];
		}

		return ['docs' => [$first], 'numFound' => 1, 'stale' => true];
	}//end staleAnswer()

	/**
	 * The stored-address query for an endpoint: only a lookup by PDOK id has one.
	 *
	 * @param string $endpoint The PDOK endpoint.
	 * @param array  $params   The call parameters.
	 *
	 * @return array|null The query, or null when the endpoint has no stored lookup or lacks its parameters.
	 */
	private function storedQuery(string $endpoint, array $params): ?array {
		return match ($endpoint) {
			'lookup' => $this->idQuery(params: $params),
			default => null,
		};
	}//end storedQuery()

	/**
	 * The stored-address query for a lookup by PDOK id.
	 *
	 * @param array $params The call parameters.
	 *
	 * @return array|null The query, or null without an id.
	 */
	private function idQuery(array $params): ?array {
		if (isset($params['id']) === false) {
			return null;
		}

		return [
			'limit' => 1,
			// `filters`, plural: ObjectService::findAll() ignores any other key, and
			// then answered the first stored address for every id asked.
			'filters' => ['pdokId' => $params['id']],
		];
	}//end idQuery()

	/**
	 * Log a stored-address query that failed; the call falls through to PDOK.
	 *
	 * @param string    $endpoint  The PDOK endpoint.
	 * @param Throwable $exception Why the query failed.
	 *
	 * @return void
	 */
	private function storedLookupFailed(string $endpoint, Throwable $exception): void {
		$this->logger->warning(
			'PdokConnector: OR lookup failed',
			['endpoint' => $endpoint, 'exception' => $exception->getMessage()]
		);
	}//end storedLookupFailed()

	/**
	 * The first stored address as an answer, when it is the one asked and still fresh.
	 *
	 * The register's mapper returns ObjectEntity rows; their data is read
	 * through getObject(). A row that is neither an entity nor an array is
	 * treated as no stored address, so the call falls through to PDOK.
	 *
	 * @param array  $docs   The stored addresses found.
	 * @param string $pdokId The PDOK id asked; a row with another id is not the answer.
	 *
	 * @return array|null `{docs: [first], numFound: 1}`, or null when none was found, it is another address or it is stale.
	 *
	 * @spec openspec/specs/pdok-adapter/spec.md#requirement-write-through-to-or-addresses-register
	 */
	private function freshStored(array $docs, string $pdokId): ?array {
		$first = $this->storedDoc(row: ($docs[0] ?? null));
		if ($first === null || ($first['pdokId'] ?? null) !== $pdokId) {
			return null;
		}

		if ($this->isFresh(fetchedAt: ($first['fetchedAt'] ?? null)) === false) {
			return null;
		}

		return ['docs' => [$first], 'numFound' => 1];
	}//end freshStored()

	/**
	 * The data of one stored address row as an array.
	 *
	 * @param mixed $row An ObjectEntity from the register, or an already decoded array.
	 *
	 * @return array|null The address data, or null when the row holds none.
	 *
	 * @spec openspec/specs/pdok-adapter/spec.md#requirement-write-through-to-or-addresses-register
	 */
	private function storedDoc(mixed $row): ?array {
		if ($row instanceof ObjectEntity === true) {
			$row = $row->getObject();
		}

		if (is_array($row) === false || $row === []) {
			return null;
		}

		return $row;
	}//end storedDoc()

	/**
	 * Whether a stored address was fetched within the resolved TTL.
	 *
	 * A `fetchedAt` that cannot be read, or that lies further in the future
	 * than the allowed clock skew, counts as stale, so a row with a planted
	 * date is fetched again instead of being served for ever.
	 *
	 * @param mixed $fetchedAt The stored `fetchedAt` value.
	 *
	 * @return bool True when the row may be served.
	 *
	 * @spec openspec/specs/pdok-adapter/spec.md#requirement-write-through-to-or-addresses-register
	 */
	private function isFresh(mixed $fetchedAt): bool {
		if (is_string($fetchedAt) === false) {
			return false;
		}

		$fetched = strtotime($fetchedAt);
		if ($fetched === false) {
			return false;
		}

		$age = (time() - $fetched);
		return $age >= -self::CLOCK_SKEW_SECONDS && $age <= self::TTL_RESOLVED;
	}//end isFresh()

	/**
	 * Persist a normalised PDOK document into OR's `addresses` register.
	 *
	 * The save runs in the system context: the schema grants create and
	 * update to admins only, so a signed-in user cannot write an address
	 * through the object API, while the connector still can. `fetchedAt` is
	 * set to the connector's own clock.
	 *
	 * @param array $doc Normalised PostalAddress.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/pdok-adapter/spec.md#requirement-write-through-to-or-addresses-register
	 */
	public function writeThrough(array $doc): void {
		$objectService = $this->getOpenRegisterObjectService();
		if ($objectService === null || ($doc['pdokId'] ?? null) === null) {
			return;
		}

		try {
			$objectService->saveObject(
				object: array_replace($doc, ['fetchedAt' => gmdate('Y-m-d\TH:i:s\Z')]),
				options: RegisterSave::options(
					register: self::OR_REGISTER,
					schema: self::OR_SCHEMA,
					uuid: $this->storedUuid(objectService: $objectService, pdokId: (string)$doc['pdokId'])
				),
				_rbac: false,
				_multitenancy: true
			);
		} catch (Throwable $e) {
			$this->logger->warning(
				'PdokConnector: OR write-through failed',
				['pdokId' => $doc['pdokId'], 'exception' => $e->getMessage()]
			);
		}

	}//end writeThrough()

	/**
	 * Find the uuid of the stored address for a pdokId, so a save updates it.
	 *
	 * @param ObjectService $objectService OpenRegister's object service.
	 * @param string        $pdokId        The PDOK document id.
	 *
	 * @return string|null The stored object's uuid, or null when none is stored.
	 *
	 * @spec openspec/specs/pdok-adapter/spec.md#requirement-write-through-to-or-addresses-register
	 */
	private function storedUuid(ObjectService $objectService, string $pdokId): ?string {
		$rows = $objectService->findAll(
			config: ['limit' => 1, 'filters' => ['register' => self::OR_REGISTER, 'schema' => self::OR_SCHEMA, 'pdokId' => $pdokId]],
			_rbac: true,
			_multitenancy: true,
		);

		$row = ($rows[0] ?? null);
		if ($row instanceof ObjectEntity === false || $row->getUuid() === '') {
			return null;
		}

		return $row->getUuid();
	}//end storedUuid()

	/**
	 * Read the current breaker state from the cache.
	 *
	 * @return string `closed`, `open`, or `half-open`.
	 */
	private function circuitState(): string {
		if ($this->cache === null) {
			return 'closed';
		}

		$state = $this->cache->get(self::CIRCUIT_KEY);
		if (is_array($state) === false) {
			return 'closed';
		}

		if (($state['state'] ?? 'closed') === 'open') {
			$openedAt = (int)($state['opened_at'] ?? 0);
			if (time() - $openedAt >= self::BREAKER_OPEN_SECONDS) {
				return 'half-open';
			}

			return 'open';
		}

		return (string)($state['state'] ?? 'closed');
	}//end circuitState()

	/**
	 * Record a successful upstream call: close breaker, reset failure count.
	 *
	 * @return void
	 */
	private function circuitOnSuccess(): void {
		if ($this->cache === null) {
			return;
		}

		$this->cache->set(
			self::CIRCUIT_KEY,
			['state' => 'closed', 'failures' => 0, 'opened_at' => 0]
		);

	}//end circuitOnSuccess()

	/**
	 * Record a failed upstream call; open the breaker after threshold.
	 *
	 * @return void
	 */
	private function circuitOnFailure(): void {
		if ($this->cache === null) {
			return;
		}

		$state = $this->cache->get(self::CIRCUIT_KEY);
		if (is_array($state) === false) {
			$state = ['state' => 'closed', 'failures' => 0, 'opened_at' => 0];
		}

		$failures = ((int)($state['failures'] ?? 0) + 1);
		if ($failures >= self::BREAKER_THRESHOLD) {
			$this->cache->set(
				self::CIRCUIT_KEY,
				['state' => 'open', 'failures' => $failures, 'opened_at' => time()]
			);
			return;
		}

		$this->cache->set(
			self::CIRCUIT_KEY,
			['state' => 'closed', 'failures' => $failures, 'opened_at' => 0]
		);

	}//end circuitOnFailure()

	/**
	 * Sleep for the configured backoff before the next 429 retry.
	 *
	 * Delay = `2^attempt * 200ms` with ±10% jitter, capped at 5000ms.
	 *
	 * @param int $attempt The 1-based retry attempt number.
	 *
	 * @return void
	 */
	private function sleepBackoff(int $attempt): void {
		$base = (self::BACKOFF_BASE_MS * (2 ** $attempt));
		$jitter = (int)($base * 0.1);
		$delay = ($base + random_int(-$jitter, $jitter));
		if ($delay > self::BACKOFF_CAP_MS) {
			$delay = self::BACKOFF_CAP_MS;
		}

		usleep($delay * 1000);

	}//end sleepBackoff()

	/**
	 * Resolve OR's ObjectService if installed; null otherwise.
	 *
	 * @return ObjectService|null
	 */
	private function getOpenRegisterObjectService(): ?ObjectService {
		try {
			return $this->container->get(ObjectService::class);
		} catch (Throwable $e) {
			return null;
		}

	}//end getOpenRegisterObjectService()

	/**
	 * Emit a single structured observability log entry per upstream call.
	 *
	 * @param array $context The call context from callContext(): endpoint,
	 *                       cache_hit, or_hit, upstream_latency_ms,
	 *                       http_status, circuit_state and write_through.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/pdok-adapter/spec.md
	 */
	private function logCall(array $context): void {
		$httpStatus = $context['http_status'];
		if ($context['circuit_state'] === 'open' || ($httpStatus !== null && $httpStatus >= 500)) {
			$this->logger->error('PdokConnector upstream call', $context);
			return;
		}

		if ($httpStatus === 429) {
			$this->logger->warning('PdokConnector upstream call', $context);
			return;
		}

		$this->logger->debug('PdokConnector upstream call', $context);
	}//end logCall()
}//end class
