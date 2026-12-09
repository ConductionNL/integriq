<?php

/**
 * Integriq EndpointCacheService.
 *
 * Service for caching endpoint data to improve matching performance.
 *
 * This service caches endpoint data in memory to avoid database queries
 * on every request when matching paths to endpoints.
 *
 * @category Service
 * @package  OCA\Integriq\Service
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2024 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git_id>
 *
 * @link https://www.Integriq.nl
 *
 * @spec openspec/specs/endpoint-runtime/spec.md
 *
 * SPDX-FileCopyrightText: 2025 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

namespace OCA\Integriq\Service;

use OCA\OpenRegister\Db\ObjectEntity;
use OCP\IAppConfig;
use OCP\ICacheFactory;
use Psr\Log\LoggerInterface;

/**
 * Service for caching endpoint data to improve matching performance.
 *
 * @SuppressWarnings(PHPMD.ShortVariable)
 * @SuppressWarnings(PHPMD.CyclomaticComplexity)
 * @SuppressWarnings(PHPMD.BooleanArgumentFlag)
 * @SuppressWarnings(PHPMD.MissingImport)
 * @SuppressWarnings(PHPMD.UnusedFormalParameter)
 * @SuppressWarnings(PHPMD.UnusedPrivateMethod)
 */
class EndpointCacheService implements EndpointCacheServiceInterface {

	/**
	 * Cache key for endpoint data.
	 */
	private const CACHE_KEY = 'integriq_endpoints_cache';

	/**
	 * Cache TTL in seconds — read from admin-config `integriq.endpoint_cache.ttl_seconds`.
	 *
	 * @var integer
	 */
	private int $cacheTtl;

	/**
	 * In-memory cache for request lifetime.
	 *
	 * @var array|null
	 */
	private ?array $memoryCache = null;

	/**
	 * Whether the in-memory cache is considered stale (set to true after a write).
	 *
	 * @var boolean
	 */
	private bool $cacheDirty = false;

	/**
	 * Constructor for EndpointCacheService.
	 *
	 * @param ICacheFactory $cacheFactory Factory for creating cache instances.
	 * @param \OCA\OpenRegister\Service\ObjectService $orObjectService OR object service for endpoint lookups.
	 * @param LoggerInterface $logger Logger for error handling.
	 * @param IAppConfig $appConfig App config to read admin-tunable TTL.
	 *
	 * @spec openspec/changes/archive/2026-06-14-openconnector-adopt-or-abstractions/tasks.md#task-7
	 */
	public function __construct(
		private readonly ICacheFactory $cacheFactory,
		private readonly \OCA\OpenRegister\Service\ObjectService $orObjectService,
		private readonly LoggerInterface $logger,
		IAppConfig $appConfig,
	) {
		$this->cacheTtl = (int)$appConfig->getValueString(
			app: 'integriq',
			key: 'endpoint_cache.ttl_seconds',
			default: '3600'
		);

	}//end __construct()

	/**
	 * Find the best matching endpoint for a path and method using cached data with smart fallback.
	 *
	 * @param string $path The path to match against endpoint regex patterns.
	 * @param string $method The HTTP method to filter by (GET, POST, etc).
	 * @param boolean $isRetry Internal flag to prevent infinite recursion.
	 *
	 * @return ObjectEntity|null Returns the best matching endpoint or null if none found.
	 *
	 * @throws \Exception When multiple endpoints match (ambiguous routing).
	 *
	 * @spec openspec/specs/endpoint-runtime/spec.md
	 */
	public function findByPathRegex(string $path, string $method, bool $isRetry = false): ?ObjectEntity {
		$matches = $this->matchingEndpoints(path: $path, method: $method);

		// Smart fallback: if no matches found and we haven't retried yet, refresh cache once and try again.
		if (empty($matches) === true && $isRetry === false) {
			$this->logger->info("No endpoint matches found for {$method} {$path}, refreshing cache and retrying");
			$this->refreshCache();
			return $this->findByPathRegex(path: $path, method: $method, isRetry: true);
		}

		// Multiple matches are an ambiguous routing situation.
		if (count($matches) > 1) {
			throw $this->ambiguousRouting(matches: $matches, route: "{$path} {$method}");
		}

		if (empty($matches) === true) {
			return null;
		}

		return $this->matchedEntity(matchedEndpoint: reset($matches));
	}//end findByPathRegex()

	/**
	 * The cached endpoints whose regex matches the path and whose method is the method.
	 *
	 * @param string $path   The request path.
	 * @param string $method The HTTP method.
	 *
	 * @return array The matching cached endpoints, keys kept.
	 */
	private function matchingEndpoints(string $path, string $method): array {
		return array_filter(
			$this->getAllEndpoints(),
			function ($endpoint) use ($path, $method) {
				$endpointData = $this->withRouting(endpointData: $this->endpointData(endpoint: $endpoint));
				$pattern = ($endpointData['endpointRegex'] ?? null);
				$endpointMethod = ($endpointData['method'] ?? null);

				// Skip if no regex pattern is set.
				if (empty($pattern) === true) {
					return false;
				}

				return (preg_match($pattern, $path) === 1 && $endpointMethod === $method);
			}
		);
	}//end matchingEndpoints()

	/**
	 * A cached endpoint's object data: the entity's object, the cached array, or nothing.
	 *
	 * Works with arrays directly - much faster than object reconstruction.
	 *
	 * @param mixed $endpoint An ObjectEntity or its cached array.
	 *
	 * @return array The endpoint data.
	 */
	private function endpointData(mixed $endpoint): array {
		if ($endpoint instanceof ObjectEntity) {
			return $endpoint->getObject();
		}

		if (is_array($endpoint) === true) {
			return $endpoint;
		}

		return [];
	}//end endpointData()

	/**
	 * The refusal for a path and method that more than one endpoint matches.
	 *
	 * @param array  $matches The matching endpoints.
	 * @param string $route   The path and method, as `{path} {method}`.
	 *
	 * @return \Exception The ambiguity, naming every match (`unnamed` for one without a name).
	 */
	private function ambiguousRouting(array $matches, string $route): \Exception {
		$endpointNames = array_map(
			fn ($endpoint) => ($this->endpointData(endpoint: $endpoint)['name'] ?? 'unnamed'),
			$matches
		);

		return new \Exception(
			"Multiple endpoints found for path and method: {$route}. Matching endpoints: " . implode(', ', $endpointNames)
		);
	}//end ambiguousRouting()

	/**
	 * The matched endpoint as an entity carrying its derived routing.
	 *
	 * @param mixed $matchedEndpoint The ObjectEntity, or its cached array.
	 *
	 * @return ObjectEntity|null The endpoint, or null when it is neither.
	 */
	private function matchedEntity(mixed $matchedEndpoint): ?ObjectEntity {
		if ($matchedEndpoint instanceof ObjectEntity) {
			// In memory only: the request sees the derived segments; the row is not written.
			$matchedEndpoint->setObject($this->withRouting(endpointData: (array)$matchedEndpoint->getObject()));
			return $matchedEndpoint;
		}

		// Reconstruct ObjectEntity from distributed cache (stored as jsonSerialize() output with @self).
		// NOTE: hydrateObject() is not used because it calls setObject(object: $x) with a named
		// parameter, which PHP's __call() receives as ['object'=>$x], making $args[0] undefined
		// and leaving $this->object empty.  We reconstruct manually instead.
		if (is_array($matchedEndpoint) === true) {
			$entity = new ObjectEntity();
			$payload = $matchedEndpoint;
			unset($payload['@self']);
			// SetObject via positional call to avoid named-arg / __call bug.
			$entity->setObject($this->withRouting(endpointData: $payload));
			$this->restoreMetadata(entity: $entity, cached: $matchedEndpoint);
			return $entity;
		}

		return null;
	}//end matchedEntity()

	/**
	 * Put the metadata of a cached endpoint back on its entity.
	 *
	 * The cache holds jsonSerialize() output, whose identity sits under
	 * `@self`. Without it a cached endpoint has no uuid and no organisation:
	 * every key built from its uuid (the endpoint rate limit, an MCP tool
	 * limit) is shared by all endpoints, and the organisation boundary
	 * between an endpoint and its source passes for any source.
	 *
	 * @param ObjectEntity        $entity The reconstructed endpoint.
	 * @param array<string,mixed> $cached The cached row.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-11-25-gateway-mcp-proxy/specs/endpoint-runtime/spec.md#requirement-a-tool-can-have-its-own-rate-limit-req-mcpx-003
	 */
	private function restoreMetadata(ObjectEntity $entity, array $cached): void {
		$self = $cached['@self'] ?? [];
		if (is_array($self) === false) {
			$self = [];
		}

		$uuid = ($self['id'] ?? $self['uuid'] ?? $cached['uuid'] ?? $cached['id'] ?? null);
		if (is_string($uuid) === true && $uuid !== '') {
			$entity->setUuid($uuid);
		}

		foreach (['organisation' => 'setOrganisation', 'register' => 'setRegister', 'schema' => 'setSchema', 'owner' => 'setOwner'] as $field => $setter) {
			$value = ($self[$field] ?? null);
			if (is_scalar($value) === true && (string)$value !== '') {
				$entity->$setter((string)$value);
			}
		}
	}//end restoreMetadata()

	/**
	 * Get all endpoints from cache or database as ObjectEntity arrays (for performance).
	 *
	 * @return array Array of ObjectEntity instances (for faster filtering).
	 *
	 * @spec openspec/specs/endpoint-runtime/spec.md
	 */
	public function getAllEndpoints(): array {
		// Return from memory cache if available and cache is not dirty (request lifetime).
		if ($this->memoryCache !== null && $this->cacheDirty === false) {
			return $this->memoryCache;
		}

		try {
			$cache = $this->cacheFactory->createDistributed('openconnector');

			// Check if cache is dirty (endpoints were modified).
			if ($this->cacheDirty === true) {
				$this->logger->info('Endpoint cache is dirty, forcing refresh');
				$this->refreshCache();
				return ($this->memoryCache ?? []);
			}

			// Try to get from persistent cache.
			$cachedData = $cache->get(self::CACHE_KEY);

			if ($cachedData !== null && is_array($cachedData) === true) {
				$this->memoryCache = $cachedData;
				return $cachedData;
			}

			// Cache miss - load from database.
			$this->refreshCache();

			return ($this->memoryCache ?? []);
		} catch (\Exception $e) {
			$this->logger->warning('Endpoint cache error, falling back to database: ' . $e->getMessage());

			// Fallback to direct OR query.
			return $this->fetchEndpointsFromOr();
		}//end try

	}//end getAllEndpoints()

	/**
	 * Fetch all endpoints from OpenRegister ObjectService.
	 *
	 * @return array Array of ObjectEntity instances.
	 *
	 * @spec openspec/specs/endpoint-runtime/spec.md
	 */
	private function fetchEndpointsFromOr(): array {
		$matches = $this->orObjectService->findAll(
			config: ['filters' => ['register' => 'integriq', 'schema' => 'endpoint']],
			_rbac: false,
			// Unscoped: warms the routing cache with every endpoint, run as the system.
			_multitenancy: false
		);
		$endpoints = ($matches['results'] ?? $matches);
		if (is_array($endpoints) === true) {
			return $endpoints;
		}

		return [];
	}//end fetchEndpointsFromOr()

	/**
	 * Refresh the endpoint cache from OpenRegister.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/endpoint-runtime/spec.md
	 */
	public function refreshCache(): void {
		try {
			// Load fresh data from OR.
			$endpoints = $this->fetchEndpointsFromOr();

			// Store in memory cache (request lifetime).
			$this->memoryCache = $endpoints;
			$this->cacheDirty = false;

			// Persist serialisable data (arrays) in distributed cache.
			$serialisable = array_map(
				static function ($ep) {
					if ($ep instanceof ObjectEntity) {
						return $ep->jsonSerialize();
					} elseif (is_array($ep) === true) {
						return $ep;
					}

					return [];
				},
				$endpoints
			);

			$cache = $this->cacheFactory->createDistributed('openconnector');
			$cache->set(self::CACHE_KEY, $serialisable, $this->cacheTtl);

			$this->logger->info('Endpoint cache refreshed with ' . count($endpoints) . ' endpoints');
		} catch (\Exception $e) {
			$this->logger->error('Failed to refresh endpoint cache: ' . $e->getMessage());
			throw $e;
		}//end try

	}//end refreshCache()

	/**
	 * Clear the endpoint cache.
	 *
	 * This should be called when endpoints are created, updated, or deleted.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/endpoint-runtime/spec.md
	 */
	public function clearCache(): void {
		try {
			// Clear memory cache.
			$this->memoryCache = null;

			// Clear persistent cache.
			$cache = $this->cacheFactory->createDistributed('openconnector');
			$cache->remove(self::CACHE_KEY);

			$this->logger->info('Endpoint cache cleared');
		} catch (\Exception $e) {
			$this->logger->warning('Failed to clear endpoint cache: ' . $e->getMessage());
		}

	}//end clearCache()

	/**
	 * The routing fields an endpoint path implies: `endpointRegex` and `endpointArray`.
	 *
	 * What the EndpointMapper wrote on every insert and update before the
	 * OpenRegister cutover (7df241bc9). EndpointRoutingListener stores them on
	 * save; findByPathRegex() derives them for a row saved without them.
	 *
	 * @param string $endpoint The endpoint path, e.g. `personen/{{id}}`.
	 *
	 * @return array{endpointRegex: string, endpointArray: list<string>}
	 *
	 * @spec openspec/specs/endpoint-runtime/spec.md
	 */
	public function routingFor(string $endpoint): array {
		return [
			'endpointRegex' => $this->createEndpointRegex(endpoint: $endpoint),
			'endpointArray' => explode('/', $endpoint),
		];
	}//end routingFor()

	/**
	 * An endpoint's data with the routing fields filled when they are empty.
	 *
	 * A stored regex is used as it is; only an empty one is derived, so an
	 * administrator's own pattern keeps working.
	 *
	 * @param array $endpointData The endpoint object.
	 *
	 * @return array The endpoint object with `endpointRegex` and `endpointArray`.
	 *
	 * @spec openspec/specs/endpoint-runtime/spec.md
	 */
	private function withRouting(array $endpointData): array {
		$endpoint = (string)($endpointData['endpoint'] ?? '');
		if ($endpoint === '') {
			return $endpointData;
		}

		$routing = $this->routingFor(endpoint: $endpoint);
		if (empty($endpointData['endpointRegex']) === true) {
			$endpointData['endpointRegex'] = $routing['endpointRegex'];
		}

		if (empty($endpointData['endpointArray']) === true) {
			$endpointData['endpointArray'] = $routing['endpointArray'];
		}

		return $endpointData;
	}//end withRouting()

	/**
	 * Create endpoint regex pattern from endpoint path.
	 *
	 * This mirrors the logic from EndpointMapper::createEndpointRegex()
	 * but is kept here to maintain cache service independence.
	 *
	 * @param string $endpoint The endpoint path pattern.
	 *
	 * @return string The regex pattern for matching.
	 *
	 * @spec openspec/specs/endpoint-runtime/spec.md
	 */
	private function createEndpointRegex(string $endpoint): string {
		$regex = '#^' . preg_replace(
			['#\/{{([^}}]+)}}\/#', '#\/{{([^}}]+)}}$#'],
			['/([^/]+)/', '(/([^/]+))?'],
			$endpoint
		) . '#';

		// Replace only the LAST occurrence of "(/([^/]+))?#" with "(?:/([^/]+))?$#".
		$regex = preg_replace_callback(
			'/\(\/\(\[\^\/\]\+\)\)\?#/',
			function ($matches) {
				return '(?:/([^/]+))?$#';
			},
			$regex,
			// Limit to only one replacement.
			1
		);

		if (str_ends_with($regex, '?#') === false && str_ends_with($regex, '$#') === false) {
			$regex = (substr($regex, 0, -1) . '$#');
		}

		return $regex;
	}//end createEndpointRegex()

	/**
	 * Get cache statistics for monitoring.
	 *
	 * @return array Cache statistics.
	 *
	 * @spec openspec/specs/endpoint-runtime/spec.md
	 */
	public function getCacheStats(): array {
		try {
			$cache = $this->cacheFactory->createDistributed('openconnector');
			$cachedData = $cache->get(self::CACHE_KEY);

			if ($cachedData !== null && is_array($cachedData) === true) {
				$endpointCount = count($cachedData);
			} else {
				$endpointCount = 0;
			}

			return [
				'cached' => ($cachedData !== null),
				'memory_cached' => ($this->memoryCache !== null),
				'endpoint_count' => $endpointCount,
				'cache_key' => self::CACHE_KEY,
				'cache_ttl' => $this->cacheTtl,
				'cache_dirty' => $this->cacheDirty,
			];
		} catch (\Exception $e) {
			return [
				'error' => $e->getMessage(),
				'cached' => false,
				'memory_cached' => ($this->memoryCache !== null),
				'cache_dirty' => $this->cacheDirty,
			];
		}//end try

	}//end getCacheStats()
}//end class
