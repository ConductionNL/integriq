<?php

/**
 * Integriq SourceTestService.
 *
 * The one test call against a source. `SourcesController::test` used to hold
 * this body inline. The connection health job needs the same call, so it
 * lives here and both use it: a probe and a "Test connection" click can then
 * never disagree about what testing a source means.
 *
 * @category Service
 * @package  OCA\Integriq\Service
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
 * @spec openspec/specs/connection-registry/spec.md#requirement-the-health-job-probes-linked-sources-every-hour-req-conn-005
 */

declare(strict_types=1);

namespace OCA\Integriq\Service;

use OCA\Integriq\Service\Adapter\DataInfra\RemoteFiles\NextcloudFolderFiles;
use OCA\OpenRegister\Db\ObjectEntity;
use Psr\Log\LoggerInterface;

/**
 * Runs a test call against a source without writing a call log.
 *
 * @spec openspec/specs/connection-registry/spec.md#requirement-the-health-job-probes-linked-sources-every-hour-req-conn-005
 */
class SourceTestService implements SourceTestServiceInterface {

	/**
	 * The call returned a response.
	 *
	 * @var string
	 */
	public const OUTCOME_RESPONSE = 'response';

	/**
	 * Constructor.
	 *
	 * @param CallServiceInterface $callService The HTTP call engine.
	 * @param LoggerInterface $logger Logs a failed call.
	 * @param NextcloudFolderFiles|null $folderFiles Tests a folder in Nextcloud Files, which has no HTTP call.
	 *
	 * @spec openspec/specs/data-infra-connectors/spec.md#requirement-a-folder-in-nextcloud-files-is-a-watched-source-req-sftp-003
	 */
	public function __construct(
		private readonly CallServiceInterface $callService,
		private readonly LoggerInterface $logger,
		private readonly ?NextcloudFolderFiles $folderFiles = null,
	) {
	}//end __construct()

	/**
	 * Fire a test call with `persistLog: false`.
	 *
	 * An interactive test and a scheduled probe return the live response but
	 * must not write a CallLog: persisting one runs a full OpenRegister save and
	 * mutates the source's rate-limit state. Any engine failure is caught, so a
	 * caller always gets a readable outcome instead of an exception.
	 *
	 * Without an endpoint the call probes the source: it reads
	 * `configuration.probeEndpoint` (the root when there is none), and a 2xx/3xx
	 * answer without the field in `configuration.probeExpect.bodyHas` is
	 * OUTCOME_REFUSED. An explicit endpoint is called as given.
	 *
	 * @param ObjectEntity $source The source object.
	 * @param string $endpoint The endpoint path, empty to probe the source.
	 * @param string $method The HTTP method.
	 * @param array<string,mixed> $config Guzzle options: headers, query, body.
	 *
	 * @return array{outcome:string,result:?array,statusCode:?int,statusMessage:string,error:string}
	 *
	 * @spec openspec/specs/connection-registry/spec.md#requirement-the-health-job-probes-linked-sources-every-hour-req-conn-005
	 * @spec openspec/specs/data-infra-connectors/spec.md#requirement-a-folder-in-nextcloud-files-is-a-watched-source-req-sftp-003
	 */
	public function run(ObjectEntity $source, string $endpoint = '', string $method = 'GET', array $config = []): array {
		$object = $source->getObject();
		if ($this->folderFiles !== null && is_array($object) === true && $this->folderFiles->handles(source: $object) === true) {
			return $this->folderOutcome(test: $this->folderFiles->test(source: $object));
		}

		if ($endpoint === '') {
			return $this->probe(source: $source, method: $method, config: $config);
		}

		return $this->call(source: $source, endpoint: $endpoint, method: $method, config: $config);
	}//end run()

	/**
	 * Call the source's probe endpoint and refuse an answer without the body field it expects.
	 *
	 * @param ObjectEntity $source The source object.
	 * @param string $method The HTTP method.
	 * @param array<string,mixed> $config Guzzle options: headers, query, body.
	 *
	 * @return array{outcome:string,result:?array,statusCode:?int,statusMessage:string,error:string}
	 *
	 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-the-jira-probe-passes-only-on-a-real-account-req-jts-002
	 */
	private function probe(ObjectEntity $source, string $method, array $config): array {
		$object = $source->getObject();
		$expectation = new ProbeExpectation();
		$test = $this->call(source: $source, endpoint: $expectation->endpoint(source: $object), method: $method, config: $config);

		$missing = $expectation->missingField(source: $object, test: $test);
		if ($missing === null) {
			return $test;
		}

		$test['outcome'] = self::OUTCOME_REFUSED;
		$test['error'] = 'The source answered with HTTP ' . $test['statusCode'] . ' without `' . $missing . '`: the credential was not accepted.';
		return $test;
	}//end probe()

	/**
	 * Fire one test call and read its outcome.
	 *
	 * @param ObjectEntity $source The source object.
	 * @param string $endpoint The endpoint path, empty for the source root.
	 * @param string $method The HTTP method.
	 * @param array<string,mixed> $config Guzzle options: headers, query, body.
	 *
	 * @return array{outcome:string,result:?array,statusCode:?int,statusMessage:string,error:string}
	 */
	private function call(ObjectEntity $source, string $endpoint, string $method, array $config): array {
		try {
			$callLog = $this->callService->call(
				source: $source,
				endpoint: $endpoint,
				method: $method,
				config: $config,
				persistLog: false
			);
		} catch (\Throwable $e) {
			$this->logger->error(
				'Source test failed: ' . $e->getMessage(),
				['app' => 'integriq', 'sourceId' => $source->getUuid(), 'exception' => $e]
			);
			return $this->outcome(outcome: self::OUTCOME_FAILED, result: null, error: $e->getMessage());
		}

		$result = $callLog->getObject();
		if (is_array($result) === false || isset($result['response']) === false) {
			// An early-exit CallLog (disabled source, exhausted rate limit)
			// carries its code and message at the top level, not in `response`.
			if (is_array($result) === false) {
				$result = null;
			}

			return $this->outcome(outcome: self::OUTCOME_NO_RESPONSE, result: $result, error: '');
		}

		return $this->outcome(outcome: self::OUTCOME_RESPONSE, result: $result, error: '');
	}//end call()

	/**
	 * The outcome of testing a folder in Nextcloud Files.
	 *
	 * A folder that opens answers like a 200 response with the test's message;
	 * one that does not is a failed test whose error names the path.
	 *
	 * @param array{ok: bool, message: string} $test The folder's test.
	 *
	 * @return array{outcome:string,result:?array,statusCode:?int,statusMessage:string,error:string}
	 *
	 * @spec openspec/specs/data-infra-connectors/spec.md#requirement-a-folder-in-nextcloud-files-is-a-watched-source-req-sftp-003
	 */
	private function folderOutcome(array $test): array {
		if ($test['ok'] === false) {
			return $this->outcome(outcome: self::OUTCOME_FAILED, result: null, error: $test['message']);
		}

		return $this->outcome(
			outcome: self::OUTCOME_RESPONSE,
			result: ['response' => ['statusCode' => 200, 'statusMessage' => $test['message']]],
			error: ''
		);
	}//end folderOutcome()

	/**
	 * Build the outcome array.
	 *
	 * @param string $outcome One of the OUTCOME_* constants.
	 * @param array<string,mixed>|null $result The call log data, when there is one.
	 * @param string $error The exception message for a failed call.
	 *
	 * @return array{outcome:string,result:?array,statusCode:?int,statusMessage:string,error:string}
	 */
	private function outcome(string $outcome, ?array $result, string $error): array {
		$statusCode = $result['response']['statusCode'] ?? $result['statusCode'] ?? null;
		$statusMessage = $result['response']['statusMessage'] ?? $result['statusMessage'] ?? '';

		$code = null;
		if (is_numeric($statusCode) === true) {
			$code = (int)$statusCode;
		}

		return [
			'outcome' => $outcome,
			'result' => $result,
			'statusCode' => $code,
			'statusMessage' => (string)$statusMessage,
			'error' => $error,
		];
	}//end outcome()
}//end class
