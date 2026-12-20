<?php

/**
 * Integriq ScriptRunnerClient.
 *
 * Reaches the `flow-code-runner` ExApp through AppAPI, the way OpenRegister's
 * code step does: PublicFunctions resolved lazily, a cached health answer,
 * and one signed request per run. The runner's `POST /run` body is the
 * contract; no OpenRegister class is used.
 *
 * @category Service
 * @package  OCA\Integriq\Service\Script
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * @version GIT: <git_id>
 *
 * @link https://conduction.nl
 *
 * @spec openspec/specs/rule-pipeline/spec.md#requirement-without-the-runner-the-script-rule-is-not-offered-req-gtp-006
 */

declare(strict_types=1);

namespace OCA\Integriq\Service\Script;

use OCP\App\IAppManager;
use OCP\Http\Client\IResponse;
use OCP\ICache;
use OCP\ICacheFactory;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * The AppAPI transport to the runner ExApp.
 */
class ScriptRunnerClient implements ScriptRunnerInterface {
	private const APP_API = 'app_api';
	private const PUBLIC_FUNCTIONS = 'OCA\\AppAPI\\PublicFunctions';
	private const HEALTH_KEY = 'health';
	private const HEALTH_TTL = 60;
	private const RUN_TIMEOUT_MARGIN_SECONDS = 5;

	/**
	 * The health answer cache, or null without a cache backend.
	 *
	 * @var ICache|null
	 */
	private ?ICache $cache = null;

	/**
	 * Constructor.
	 *
	 * @param IAppManager        $appManager   Whether AppAPI is enabled.
	 * @param ContainerInterface $container    Resolves AppAPI's PublicFunctions.
	 * @param ICacheFactory      $cacheFactory For the cached health answer.
	 * @param LoggerInterface    $logger       For runner failures.
	 */
	public function __construct(
		private readonly IAppManager $appManager,
		private readonly ContainerInterface $container,
		ICacheFactory $cacheFactory,
		private readonly LoggerInterface $logger,
	) {
		try {
			$this->cache = $cacheFactory->createDistributed('integriq_script_runner');
		} catch (Throwable $e) {
			$this->cache = null;
		}

	}//end __construct()

	/**
	 * Whether the runner is installed, enabled and answers its health check.
	 *
	 * @return bool Whether script rules can run.
	 *
	 * @spec openspec/specs/rule-pipeline/spec.md#requirement-without-the-runner-the-script-rule-is-not-offered-req-gtp-006
	 */
	public function isAvailable(): bool {
		$cached = $this->cache?->get(self::HEALTH_KEY);
		if ($cached === '1' || $cached === '0') {
			return $cached === '1';
		}

		$response = $this->request(route: '/health', method: 'GET', params: []);
		$healthy = $response !== null && $response->getStatusCode() >= 200 && $response->getStatusCode() < 300;
		$flag = '0';
		if ($healthy === true) {
			$flag = '1';
		}

		$this->cache?->set(self::HEALTH_KEY, $flag, self::HEALTH_TTL);

		return $healthy;

	}//end isAvailable()

	/**
	 * Send one `POST /run` body and return the decoded answer.
	 *
	 * @param array<string, mixed> $request `{source, mode, items, limits}`.
	 *
	 * @return array<string, mixed> `{items, logs, durationMs}`.
	 *
	 * @throws ScriptRunFailedException When the runner is absent, refuses, or the script fails.
	 *
	 * @spec openspec/specs/rule-pipeline/spec.md#requirement-a-script-rule-runs-in-the-isolated-runner-req-gtp-004
	 */
	public function run(array $request): array {
		// AppAPI cuts a request at 3 s; the runner stops the code at its limit, so wait that long plus a margin.
		$timeout = ((int)ceil(((int)($request['limits']['timeoutMs'] ?? 1000)) / 1000) + self::RUN_TIMEOUT_MARGIN_SECONDS);
		$response = $this->request(route: '/run', method: 'POST', params: $request, options: ['timeout' => $timeout]);
		if ($response === null) {
			throw new ScriptRunFailedException(
				sprintf('This script rule needs the %s ExApp, which is not installed, not enabled or not answering.', self::APP_ID)
			);
		}

		$status = $response->getStatusCode();
		$body = $response->getBody();
		$data = null;
		if (is_string($body) === true) {
			$data = json_decode($body, true);
		}

		if (is_array($data) === false) {
			throw new ScriptRunFailedException(sprintf('The script runner answered HTTP %d without a readable body.', $status));
		}

		if (isset($data['error']) === true) {
			throw new ScriptRunFailedException(sprintf('The script failed: %s', (string)$data['error']));
		}

		if ($status < 200 || $status >= 300 || is_array($data['items'] ?? null) === false) {
			throw new ScriptRunFailedException(sprintf('The script runner answered HTTP %d without a list of items.', $status));
		}

		return $data;

	}//end run()

	/**
	 * Send one signed request to the runner, or null when it cannot be reached.
	 *
	 * @param string               $route   The runner route.
	 * @param string               $method  The HTTP method.
	 * @param array<string, mixed> $params  The request parameters.
	 * @param array<string, mixed> $options AppAPI's request options.
	 *
	 * @return IResponse|null The response, or null when AppAPI or the runner is not there.
	 */
	private function request(string $route, string $method, array $params, array $options=[]): ?IResponse {
		if ($this->appManager->isEnabledForUser(self::APP_API) === false || class_exists(self::PUBLIC_FUNCTIONS) === false) {
			return null;
		}

		try {
			$publicFunctions = $this->container->get(self::PUBLIC_FUNCTIONS);
			// An ExApp lives in AppAPI's own table, so ask AppAPI whether it is enabled.
			if ((bool)($publicFunctions->getExApp(self::APP_ID)['enabled'] ?? false) === false) {
				return null;
			}

			$response = $publicFunctions->exAppRequest(self::APP_ID, $route, null, $method, $params, $options);
		} catch (Throwable $e) {
			$this->logger->error('[ScriptRunnerClient] request to ' . self::APP_ID . $route . ' failed: ' . $e->getMessage());
			return null;
		}

		if (($response instanceof IResponse) === false) {
			$this->logger->error('[ScriptRunnerClient] ' . self::APP_ID . $route . ' answered an error');
			return null;
		}

		return $response;

	}//end request()
}//end class
