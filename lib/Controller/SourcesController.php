<?php

/**
 * Integriq sources controller.
 *
 * Controller for source listing pages and source-test/call-log endpoints.
 * Surfaces filtered call logs and runs ad-hoc test calls against a source.
 *
 * @category Controller
 * @package  OCA\Integriq\Controller
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2024 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git_id>
 *
 * @link https://www.Integriq.nl
 *
 * SPDX-FileCopyrightText: 2024 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

namespace OCA\Integriq\Controller;

use DateTimeImmutable;
use InvalidArgumentException;
use OCA\Integriq\Kernel\AppIdentity;
use OCA\Integriq\Service\ActionAuthServiceInterface;
use OCA\Integriq\Service\CallServiceInterface;
use OCA\Integriq\Service\SearchServiceInterface;
use OCA\Integriq\Service\SourceTestServiceInterface;
use OCA\Integriq\Settings\IntegriqAdmin;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindOptions;
use OCA\OpenRegister\Service\ObjectService as OrObjectService;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Http\Attribute\AuthorizedAdminSetting;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IL10N;
use OCP\IRequest;
use OCP\IUserSession;

/**
 * Controller for source-test and call-log endpoints.
 *
 * @SuppressWarnings(PHPMD.ShortVariable)
 * @SuppressWarnings(PHPMD.CyclomaticComplexity)
 * @SuppressWarnings(PHPMD.NPathComplexity)
 * @SuppressWarnings(PHPMD.ExcessiveMethodLength)
 * @SuppressWarnings(PHPMD.CamelCaseVariableName)
 * @SuppressWarnings(PHPMD.UnusedFormalParameter)
 * @SuppressWarnings(PHPMD.UnusedLocalVariable)
 *
 * @spec openspec/specs/http-call-engine/spec.md#requirement-manual-circuit-breaker-trip-and-reset-req-009
 */
class SourcesController extends Controller {
	/**
	 * The call log search parameters this controller reads itself.
	 *
	 * @var string[]
	 */
	private const CALL_LOG_SEARCH_KEYS = ['date_from', 'date_to', 'endpoint', 'status_code', 'slow_requests'];

	/**
	 * A call slower than this many milliseconds is a slow request.
	 *
	 * @var integer
	 */
	private const SLOW_REQUEST_MS = 1000;

	/**
	 * Constructor for the SourcesController.
	 *
	 * @param string $appName The name of the app.
	 * @param IRequest $request The request object.
	 * @param OrObjectService $orObjectService The OR object service.
	 * @param IL10N $l The localization service.
	 * @param IUserSession $userSession The user session.
	 * @param ActionAuthServiceInterface $actionAuth The action authorization service.
	 *
	 * @return void
	 */
	public function __construct(
		$appName,
		IRequest $request,
		private readonly OrObjectService $orObjectService,
		private readonly IL10N $l,
		private readonly IUserSession $userSession,
		private readonly ActionAuthServiceInterface $actionAuth,
	) {
		parent::__construct(appName: $appName, request: $request);
	}//end __construct()

	/**
	 * Retrieves call logs with filtering and pagination support.
	 *
	 * Admin-only: gated at the middleware layer via #[AuthorizedAdminSetting].
	 *
	 * @param SearchServiceInterface $searchService Service used to strip special query parameters.
	 *
	 * @return JSONResponse A JSON response containing the filtered call logs and pagination.
	 *
	 * @spec openspec/specs/logs-and-statistics/spec.md
	 */
	#[AuthorizedAdminSetting(IntegriqAdmin::class)]
	public function logs(SearchServiceInterface $searchService): JSONResponse {
		try {
			$filters = $this->request->getParams();
			$limit   = (int)($filters['_limit'] ?? 20);
			$page    = (int)($filters['_page'] ?? 1);
			$offset  = (($page - 1) * $limit);

			try {
				$searchFilters = $this->callLogSearchFilters(params: $filters);
			} catch (InvalidArgumentException $e) {
				return new JSONResponse(['error' => $e->getMessage()], 400);
			}

			// Underscore keys (_limit, _page, _sort) are dropped with the other special query params.
			$filters = $searchService->unsetSpecialQueryParams(filters: array_diff_key($filters, array_flip(self::CALL_LOG_SEARCH_KEYS)));

			$matches = $this->orObjectService->findAll(
				config: [
					// The call log scope is applied last, so a request parameter cannot widen it.
					'filters' => array_merge($filters, $searchFilters, ['register' => AppIdentity::APP_ID, 'schema' => 'call_log']),
					'limit' => $limit,
					'offset' => $offset,
				]
			);
			$callLogs = ($matches['results'] ?? $matches);
			$total    = ($matches['total'] ?? count($callLogs));

			$pages       = 1;
			$currentPage = 1;
			if ($limit > 0) {
				$pages       = ceil($total / $limit);
				$currentPage = (floor($offset / $limit) + 1);
			}

			return new JSONResponse(
				[
					'results' => $callLogs,
					'page' => $currentPage,
					'pages' => $pages,
					'results_count' => count($callLogs),
					'total' => $total,
				]
			);
		} catch (\Exception $e) {
			return new JSONResponse(['error' => $this->l->t('Failed to retrieve logs: %s', [$e->getMessage()])], 500);
		}//end try
	}//end logs()

	/**
	 * The call log search filters a request sets, as OpenRegister property filters (#2853).
	 *
	 * `date_from` / `date_to` bound `created`, `status_code` is one code or a
	 * `low,high` range on `statusCode`, and `slow_requests` keeps calls that took
	 * longer than a second. An empty value sets nothing. `endpoint` is refused:
	 * a call record holds no endpoint to filter on.
	 *
	 * @param array $params The request parameters.
	 *
	 * @return array<string, mixed> The property filters.
	 *
	 * @throws \InvalidArgumentException When a value cannot be read; the caller answers 400.
	 *
	 * @spec openspec/specs/logs-and-statistics/spec.md#requirement-per-source-call-log-listing-and-outbound-test-call-req-003
	 */
	private function callLogSearchFilters(array $params): array {
		$filters = [];
		$created = [];
		foreach (['date_from' => 'gte', 'date_to' => 'lte'] as $key => $operator) {
			if (empty($params[$key]) === true) {
				continue;
			}

			$created[$operator] = $this->callLogTime(value: (string)$params[$key], endOfDay: $operator === 'lte', key: $key);
		}

		if ($created !== []) {
			$filters['created'] = $created;
		}

		if (empty($params['status_code']) === false) {
			$filters['statusCode'] = $this->callLogStatusCodes(value: (string)$params['status_code']);
		}

		if (empty($params['slow_requests']) === false) {
			$filters['durationMs'] = ['gt' => self::SLOW_REQUEST_MS];
		}

		if (empty($params['endpoint']) === false) {
			throw new InvalidArgumentException($this->l->t('The endpoint filter is not supported on call logs.'));
		}

		return $filters;
	}//end callLogSearchFilters()

	/**
	 * A call log date bound as an ISO 8601 time; a bare date as an upper bound covers that whole day.
	 *
	 * @param string  $value    The request value.
	 * @param boolean $endOfDay Whether a bare date means the end of that day.
	 * @param string  $key      The parameter name, for the error.
	 *
	 * @return string The time.
	 *
	 * @throws \InvalidArgumentException When the value is no date.
	 *
	 * @spec openspec/specs/logs-and-statistics/spec.md#requirement-per-source-call-log-listing-and-outbound-test-call-req-003
	 */
	private function callLogTime(string $value, bool $endOfDay, string $key): string {
		try {
			$time = new DateTimeImmutable($value);
		} catch (\Exception $e) {
			throw new InvalidArgumentException($this->l->t('%1$s is not a date.', [$key]));
		}

		if ($endOfDay === true && preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) === 1) {
			$time = $time->setTime(23, 59, 59);
		}

		return $time->format('c');
	}//end callLogTime()

	/**
	 * A status code filter: one code, or an inclusive `low,high` range.
	 *
	 * @param string $value The request value.
	 *
	 * @return integer|array<string, integer> The code, or its range.
	 *
	 * @throws \InvalidArgumentException When the value is not one or two codes.
	 *
	 * @spec openspec/specs/logs-and-statistics/spec.md#requirement-per-source-call-log-listing-and-outbound-test-call-req-003
	 */
	private function callLogStatusCodes(string $value): int|array {
		$parts = array_map('trim', explode(',', $value));
		foreach ($parts as $part) {
			if (preg_match('/^[1-5]\d{2}$/', $part) !== 1) {
				throw new InvalidArgumentException($this->l->t('status_code takes one code or a low,high range, such as 400,499.'));
			}
		}

		if (count($parts) === 1) {
			return (int)$parts[0];
		}

		if (count($parts) !== 2 || (int)$parts[0] > (int)$parts[1]) {
			throw new InvalidArgumentException($this->l->t('status_code takes one code or a low,high range, such as 400,499.'));
		}

		return ['gte' => (int)$parts[0], 'lte' => (int)$parts[1]];
	}//end callLogStatusCodes()

	/**
	 * Build the call configuration for a source test from the request.
	 *
	 * @param array $requestData The request parameters.
	 *
	 * @return array The call configuration: headers, query, body.
	 */
	private function testCallConfig(array $requestData): array {
		$config = [];

		if (isset($requestData['headers']) === true && is_array($requestData['headers']) === true) {
			$config['headers'] = $requestData['headers'];
		}

		if (isset($requestData['query']) === true && is_array($requestData['query']) === true) {
			$config['query'] = $requestData['query'];
		}

		if (isset($requestData['body']) === true) {
			$config['body'] = $requestData['body'];
		}

		// Set content type based on the type parameter.
		$contentTypes = [
			'json' => 'application/json',
			'xml' => 'application/xml',
			'yaml' => 'application/x-yaml',
		];
		if (is_string($requestData['type'] ?? null) === true && isset($contentTypes[$requestData['type']]) === true) {
			$config['headers']['Content-Type'] = $contentTypes[$requestData['type']];
		}

		return $config;
	}//end testCallConfig()

	/**
	 * Test a source.
	 *
	 * This method fires a test call to the source and returns the response.
	 *
	 * @param SourceTestServiceInterface $sourceTestService Fires the outbound test call (shared with the connection health job).
	 * @param string $id The UUID of the source to test.
	 *
	 * @return JSONResponse A JSON response containing the test results.
	 *
	 * @NoAdminRequired
	 * @NoCSRFRequired
	 *
	 * @spec openspec/specs/logs-and-statistics/spec.md
	 * @spec openspec/specs/connection-registry/spec.md#requirement-the-health-job-probes-linked-sources-every-hour-req-conn-005
	 */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function test(SourceTestServiceInterface $sourceTestService, string $id): JSONResponse {
		$user = $this->userSession->getUser();
		if ($user === null) {
			return new JSONResponse(['error' => $this->l->t('Not authenticated')], \OCP\AppFramework\Http::STATUS_UNAUTHORIZED);
		}

		$this->actionAuth->requireAction(user: $user, action: 'source.test');

		// ObjectService::find() throws DoesNotExistException on a missing
		// UUID — catch it so the response is a clean 404 instead of 500.
		try {
			$source = $this->orObjectService->find(id: $id, options: new ObjectFindOptions(register: 'integriq', schema: 'source'), _rbac: false);
		} catch (DoesNotExistException $e) {
			return new JSONResponse(data: ['error' => $this->l->t('Not Found')], statusCode: 404);
		}

		// Get the request data.
		$requestData = $this->request->getParams();

		$config = $this->testCallConfig(requestData: $requestData);

		// Set method, default to GET if not provided.
		$method = ($requestData['method'] ?? 'GET');

		// An empty endpoint probes the source: its probeEndpoint and probeExpect.
		$endpoint = ($requestData['endpoint'] ?? '');

		// The call itself lives in SourceTestService, shared with the
		// connection health job, so a probe and this button test a source the
		// same way. It fires with persistLog:false and never throws: the
		// Test-connection modal always gets a readable result.
		$test = $sourceTestService->run(source: $source, endpoint: $endpoint, method: $method, config: $config);

		if ($test['outcome'] === SourceTestServiceInterface::OUTCOME_FAILED) {
			return new JSONResponse(
				data: ['error' => $this->l->t('The source test could not be completed: %s', [$test['error']])],
				statusCode: \OCP\AppFramework\Http::STATUS_BAD_GATEWAY
			);
		}

		if ($test['outcome'] === SourceTestServiceInterface::OUTCOME_NO_RESPONSE) {
			return $this->noResponse(test: $test);
		}

		if ($test['outcome'] === SourceTestServiceInterface::OUTCOME_REFUSED) {
			return new JSONResponse(
				data: ['error' => $this->l->t('The source test was refused: %s', [$test['error']])],
				statusCode: \OCP\AppFramework\Http::STATUS_BAD_GATEWAY
			);
		}

		$result = $test['result'];

		return new JSONResponse($result);
	}//end test()

	/**
	 * The answer to a test that ended without a response: the early-exit CallLog's reason when it has one.
	 *
	 * An early exit (a disabled source, an exhausted rate limit, a refused credential) records its code
	 * and message at the top level of the CallLog; the modal shows them instead of a generic line (F8).
	 *
	 * @param array $test The test outcome, with the CallLog under `result` when there is one.
	 *
	 * @return JSONResponse Always 502.
	 */
	private function noResponse(array $test): JSONResponse {
		$early   = (array) ($test['result'] ?? []);
		$message = trim((string) ($early['statusMessage'] ?? ''));
		$error   = $this->l->t('The source test returned no response data.');
		if ($message !== '') {
			$error = $this->l->t('The source test stopped before the call (%1$s): %2$s', [(string) ($early['statusCode'] ?? ''), $message]);
		}

		return new JSONResponse(data: ['error' => $error], statusCode: \OCP\AppFramework\Http::STATUS_BAD_GATEWAY);
	}//end noResponse()

	/**
	 * Manually trips the circuit breaker for a Source (REQ-009).
	 *
	 * Admin-only, CSRF-protected — deliberately NOT `@NoAdminRequired`
	 * (Decision 6, retry-and-circuit-breaker-policies design.md): tripping a
	 * breaker is an operationally sensitive action that can black-hole
	 * traffic to an upstream, so it follows the `dead-letter-replay`
	 * admin-only posture rather than this app's older IDOR-prone convention.
	 *
	 * @param CallServiceInterface $callService The CallService used to trip the breaker.
	 * @param string $id The UUID of the source to trip.
	 *
	 * @return JSONResponse The updated breaker state, or 404 when the source is unknown.
	 *
	 * @no-admin-idor-exempt Admin-only via #[AuthorizedAdminSetting]; not a
	 * #[NoAdminRequired] endpoint. The IDOR gate misattributes the preceding
	 * test() method's @NoAdminRequired across the method boundary.
	 *
	 * @spec openspec/specs/http-call-engine/spec.md#requirement-manual-circuit-breaker-trip-and-reset-req-009
	 */
	#[AuthorizedAdminSetting(IntegriqAdmin::class)]
	public function tripCircuitBreaker(CallServiceInterface $callService, string $id): JSONResponse {
		try {
			$source = $this->orObjectService->find(id: $id, options: new ObjectFindOptions(register: 'integriq', schema: 'source'), _rbac: false);
		} catch (DoesNotExistException $e) {
			return new JSONResponse(data: ['error' => $this->l->t('Not Found')], statusCode: 404);
		}

		$saved = $callService->tripCircuitBreaker(source: $source);
		$data = $saved->getObject();

		return new JSONResponse(
			[
				'uuid' => $saved->getUuid(),
				'circuitBreakerState' => $data['circuitBreakerState'],
				'circuitBreakerOpenedAt' => $data['circuitBreakerOpenedAt'],
			]
		);
	}//end tripCircuitBreaker()

	/**
	 * Manually resets the circuit breaker for a Source (REQ-009).
	 *
	 * Admin-only, CSRF-protected — see {@see tripCircuitBreaker()} for the
	 * rationale.
	 *
	 * @param CallServiceInterface $callService The CallService used to reset the breaker.
	 * @param string $id The UUID of the source to reset.
	 *
	 * @return JSONResponse The updated breaker state, or 404 when the source is unknown.
	 *
	 * @spec openspec/specs/http-call-engine/spec.md#requirement-manual-circuit-breaker-trip-and-reset-req-009
	 */
	#[AuthorizedAdminSetting(IntegriqAdmin::class)]
	public function resetCircuitBreaker(CallServiceInterface $callService, string $id): JSONResponse {
		try {
			$source = $this->orObjectService->find(id: $id, options: new ObjectFindOptions(register: 'integriq', schema: 'source'), _rbac: false);
		} catch (DoesNotExistException $e) {
			return new JSONResponse(data: ['error' => $this->l->t('Not Found')], statusCode: 404);
		}

		$saved = $callService->resetCircuitBreaker(source: $source);
		$data = $saved->getObject();

		return new JSONResponse(
			[
				'uuid' => $saved->getUuid(),
				'circuitBreakerState' => $data['circuitBreakerState'],
				'circuitBreakerFailureCount' => $data['circuitBreakerFailureCount'],
			]
		);
	}//end resetCircuitBreaker()
}//end class
