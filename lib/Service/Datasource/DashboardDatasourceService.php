<?php

/**
 * Integriq — dashboard HTTP data-source resolve façade.
 *
 * Governed, read-only "resolve one value from a configured HTTP source"
 * service for dashboard/widget hosts (LaunchPad's `live-data-tile-widget` is
 * the first consumer). Runs the named `source` through the existing
 * {@see \OCA\Integriq\Service\CallServiceInterface} HTTP-call engine (honouring
 * the source's own configured auth from the encrypted secret store),
 * evaluates a JSONPath-lite expression against the decoded response, and
 * caches the resolved value. No new transport code — this is a thin,
 * read-only orchestration layer on top of `source-management` +
 * `http-call-engine` + `authentication-twig`, none of which are modified.
 *
 * @category Service
 * @package  OCA\Integriq\Service\Datasource
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git_id>
 *
 * @link https://www.Integriq.nl
 *
 * @spec openspec/changes/archive/2026-07-23-dashboard-http-datasource/specs/dashboard-http-datasource/spec.md
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Service\Datasource;

use DateTime;
use OCA\Integriq\Service\CallServiceInterface;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindOptions;
use OCA\OpenRegister\Service\ObjectService as OrObjectService;
use OCP\ICache;
use OCP\ICacheFactory;
use Psr\Log\LoggerInterface;

/**
 * Resolves a single scalar value from a configured Integriq `source`.
 *
 * Single shared code path for both the HTTP controller and any in-process
 * caller — `resolve()` is the entire public surface.
 *
 * @SuppressWarnings(PHPMD.CouplingBetweenObjects)
 *
 * @spec openspec/changes/archive/2026-07-23-dashboard-http-datasource/specs/dashboard-http-datasource/spec.md
 */
class DashboardDatasourceService implements DashboardDatasourceServiceInterface {

	/**
	 * Default TTL (seconds) applied when the caller does not request one.
	 *
	 * @var integer
	 */
	private const DEFAULT_TTL_SECONDS = 300;

	/**
	 * Absolute ceiling on the effective TTL, used when neither the caller
	 * nor the source configure a maximum — protects an unconfigured source
	 * from being cached forever by a misbehaving caller-supplied ttl.
	 *
	 * @var integer
	 */
	private const DEFAULT_MAX_TTL_SECONDS = 3600;

	/**
	 * How long a "last known good" value is retained for stale-on-error
	 * fallback, independent of the fresh-value TTL. Long enough that a
	 * flapping upstream still has something sane to serve; short enough that
	 * a permanently-dead source eventually reports null again.
	 *
	 * @var integer
	 */
	private const STALE_RETENTION_SECONDS = 86400;

	/**
	 * Distributed cache used for both the fresh-value entries and the
	 * longer-lived stale-fallback entries.
	 *
	 * @var ICache
	 */
	private readonly ICache $cache;

	/**
	 * Constructor.
	 *
	 * @param OrObjectService $orObjectService Resolves the `source` object, enforcing RBAC read-access.
	 * @param CallServiceInterface $callService Runs the existing HTTP-call engine against the source.
	 * @param JsonPathLiteEvaluator $evaluator Evaluates the `valueExpr` against the decoded response.
	 * @param ICacheFactory $cacheFactory Builds the distributed cache used for resolved values.
	 * @param LoggerInterface $logger Logger for non-fatal upstream/decode failures.
	 * @param integer $rateLimitPerWindow Max resolve calls per source within
	 *                                    `rateLimitWindowSeconds`; excess calls are
	 *                                    served from cache or rejected without
	 *                                    hitting upstream.
	 * @param integer $rateLimitWindowSeconds Rate-limit window, in seconds.
	 */
	public function __construct(
		private readonly OrObjectService $orObjectService,
		private readonly CallServiceInterface $callService,
		private readonly JsonPathLiteEvaluator $evaluator,
		ICacheFactory $cacheFactory,
		private readonly LoggerInterface $logger,
		private readonly int $rateLimitPerWindow = 30,
		private readonly int $rateLimitWindowSeconds = 60,
	) {
		$this->cache = $cacheFactory->createDistributed('integriq.dashboarddatasource');

	}//end __construct()

	/**
	 * Resolve a single value from a named source.
	 *
	 * Read-only: only ever dispatches a GET/read call against the source
	 * (`CallService::call(..., method: 'GET', read: true)`); never mutates
	 * the source, its synchronizations, or any other object. The caller's
	 * `$params` are used exclusively as query parameters on the source's OWN
	 * configured location — any `url`/`host` entry is stripped before use,
	 * so a caller can never redirect egress away from the stored source
	 * (REQ "Egress is constrained to the source, never the caller").
	 *
	 * @param string $sourceId UUID of the `source` object to resolve against.
	 * @param string $valueExpr JSONPath-lite expression (`$.a.b.c`, `$.a[0].b`) evaluated against the response body.
	 * @param array $params Optional query parameters forwarded to the source call. `url`/`host` keys are ignored.
	 * @param int|null $ttl Optional requested cache TTL (seconds); clamped to the source-configured maximum.
	 *
	 * @return array{value: mixed, fetchedAt: string, stale: bool} The resolved value and cache-freshness metadata.
	 *
	 * @throws \OCA\OpenRegister\Exception\NotAuthorizedException When the current user may not read the source.
	 * @throws \OCP\AppFramework\Db\DoesNotExistException When the source does not exist.
	 *
	 * @spec openspec/changes/archive/2026-07-23-dashboard-http-datasource/specs/dashboard-http-datasource/spec.md#requirement-resolve-endpoint-returns-a-single-value-from-a-named-source
	 * @spec openspec/changes/archive/2026-07-23-dashboard-http-datasource/specs/dashboard-http-datasource/spec.md#requirement-egress-is-constrained-to-the-source-never-the-caller
	 * @spec openspec/changes/archive/2026-07-23-dashboard-http-datasource/specs/dashboard-http-datasource/spec.md#requirement-responses-are-cached-with-stale-on-error-fallback
	 * @spec openspec/specs/dashboard-http-datasource/spec.md#requirement-caller-authorization-honours-the-source-s-read-access
	 */
	public function resolve(string $sourceId, string $valueExpr, array $params = [], ?int $ttl = null): array {
		// Egress guard: a caller-supplied url/host is NEVER forwarded to the
		// call engine — only the stored source's own location is ever used.
		unset($params['url'], $params['host']);

		// RBAC-enforced read: throws NotAuthorizedException/DoesNotExistException
		// when the current user may not read this source, or it does not
		// exist — the controller maps both to a clean HTTP status.
		$source = $this->orObjectService->find(
			id: $sourceId,
			options: new ObjectFindOptions(register: 'integriq', schema: 'source'),
			_rbac: true,
			_multitenancy: true
		);

		$query = new DatasourceQuery(sourceId: $sourceId, valueExpr: $valueExpr, params: $params, ttl: $ttl);

		// Cache hit within TTL — ICache/Redis natively expires the fresh
		// entry once its own TTL elapses, so a hit here IS "within TTL" by
		// construction; no upstream fetch is performed.
		$cached = $this->cache->get($query->freshKey());
		if (is_array($cached) === true) {
			return [
				'value' => $cached['value'],
				'fetchedAt' => $cached['fetchedAt'],
				'stale' => false,
			];
		}

		// Per-source rate limit: excess calls within the window are served
		// from the stale-fallback cache (or a null/stale response when none
		// exists) and never reach the upstream.
		if ($this->isRateLimited(sourceId: $sourceId) === true) {
			$this->logger->info('dashboard-http-datasource: rate limit exceeded for source ' . $sourceId . ', serving stale/cached value');
			return $this->staleOrNullResponse(staleKey: $query->staleKey());
		}

		return $this->fetchValue(source: $source, query: $query);

	}//end resolve()

	/**
	 * Fetch the value from the source, cache it fresh and stale, or fall back
	 * to the stale entry when the upstream call fails.
	 *
	 * @param ObjectEntity    $source The source the current user may read.
	 * @param DatasourceQuery $query  The value asked of it.
	 *
	 * @return array{value: mixed, fetchedAt: string, stale: bool} The resolved value and cache-freshness metadata.
	 *
	 * @spec openspec/changes/archive/2026-07-23-dashboard-http-datasource/specs/dashboard-http-datasource/spec.md#requirement-responses-are-cached-with-stale-on-error-fallback
	 */
	private function fetchValue(ObjectEntity $source, DatasourceQuery $query): array {
		$effectiveTtl = $this->effectiveTtl(sourceData: $source->getObject(), requestedTtl: $query->ttl);

		$decoded = $this->fetchBody(source: $source, query: $query);
		if ($decoded === null) {
			return $this->staleOrNullResponse(staleKey: $query->staleKey());
		}

		$value = $this->evaluator->evaluate(data: $decoded, expr: $query->valueExpr);
		$fetchedAt = (new DateTime())->format(DateTime::ATOM);

		$entry = [
			'value' => $value,
			'fetchedAt' => $fetchedAt,
		];

		$this->cache->set($query->freshKey(), $entry, $effectiveTtl);
		$this->cache->set($query->staleKey(), $entry, self::STALE_RETENTION_SECONDS);

		return [
			'value' => $value,
			'fetchedAt' => $fetchedAt,
			'stale' => false,
		];

	}//end fetchValue()

	/**
	 * GET the source's own location with the query parameters and decode the
	 * JSON body.
	 *
	 * @param ObjectEntity    $source The source the current user may read.
	 * @param DatasourceQuery $query  The value asked of it.
	 *
	 * @return array|null The decoded body (empty when it is no JSON object or list), or null when the call threw or answered outside 2xx.
	 *
	 * @spec openspec/changes/archive/2026-07-23-dashboard-http-datasource/specs/dashboard-http-datasource/spec.md#requirement-egress-is-constrained-to-the-source-never-the-caller
	 */
	private function fetchBody(ObjectEntity $source, DatasourceQuery $query): ?array {
		try {
			$callLog = $this->callService->call(
				source: $source,
				endpoint: '',
				method: 'GET',
				config: $query->requestConfig(),
				read: true
			);
		} catch (\Throwable $e) {
			$this->logger->warning('dashboard-http-datasource: upstream call threw for source ' . $query->sourceId . ': ' . $e->getMessage());
			return null;
		}

		$logData = $callLog->getObject();
		$statusCode = (int)($logData['response']['statusCode'] ?? 0);
		if ($statusCode < 200 || $statusCode >= 300) {
			return null;
		}

		$decoded = json_decode((string)($logData['response']['body'] ?? ''), true);
		if (is_array($decoded) === false) {
			return [];
		}

		return $decoded;

	}//end fetchBody()

	/**
	 * Build the stale-on-error / no-cache response shape.
	 *
	 * @param string $staleKey Cache key of the long-lived last-known-good entry.
	 *
	 * @return array{value: mixed, fetchedAt: string, stale: bool}
	 *
	 * @spec openspec/changes/archive/2026-07-23-dashboard-http-datasource/specs/dashboard-http-datasource/spec.md#requirement-responses-are-cached-with-stale-on-error-fallback
	 */
	private function staleOrNullResponse(string $staleKey): array {
		$stale = $this->cache->get($staleKey);
		if (is_array($stale) === true) {
			return [
				'value' => $stale['value'],
				'fetchedAt' => $stale['fetchedAt'],
				'stale' => true,
			];
		}

		return [
			'value' => null,
			'fetchedAt' => (new DateTime())->format(DateTime::ATOM),
			'stale' => true,
		];

	}//end staleOrNullResponse()

	/**
	 * Compute the effective TTL: min(requested, source-configured maximum),
	 * defaulting to {@see DEFAULT_TTL_SECONDS} when the caller did not
	 * request one and {@see DEFAULT_MAX_TTL_SECONDS} when the source has no
	 * configured maximum. No `source` schema change is required — the
	 * optional `dashboardDatasource.maxTtl` key is read defensively and
	 * simply absent on sources that never set it.
	 *
	 * @param array $sourceData The decoded source object.
	 * @param int|null $requestedTtl The caller-requested TTL, if any.
	 *
	 * @return integer The effective TTL in seconds, always >= 1.
	 */
	private function effectiveTtl(array $sourceData, ?int $requestedTtl): int {
		$requested = $requestedTtl ?? self::DEFAULT_TTL_SECONDS;
		$sourceMax = ($sourceData['dashboardDatasource']['maxTtl'] ?? self::DEFAULT_MAX_TTL_SECONDS);

		return max(1, min((int)$requested, (int)$sourceMax));
	}//end effectiveTtl()

	/**
	 * Whether the given source has exceeded its resolve rate limit for the
	 * current window. Uses a fixed calendar-window counter, mirroring
	 * {@see \OCA\Integriq\Service\RateLimit\InboundRateLimitService}.
	 *
	 * @param string $sourceId Source UUID.
	 *
	 * @return boolean True when the window's call budget is exhausted.
	 *
	 * @spec openspec/changes/archive/2026-07-23-dashboard-http-datasource/specs/dashboard-http-datasource/spec.md#requirement-responses-are-cached-with-stale-on-error-fallback
	 */
	private function isRateLimited(string $sourceId): bool {
		$now = time();
		$windowStart = (intdiv($now, $this->rateLimitWindowSeconds) * $this->rateLimitWindowSeconds);
		$key = 'oc_ddc_rl_' . hash('sha256', $sourceId) . '_' . $windowStart;

		$count = ((int)($this->cache->get($key) ?? 0) + 1);
		$this->cache->set($key, $count, $this->rateLimitWindowSeconds);

		return ($count > $this->rateLimitPerWindow);
	}//end isRateLimited()
}//end class
