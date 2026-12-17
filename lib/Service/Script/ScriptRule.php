<?php

/**
 * Integriq ScriptRule.
 *
 * Runs one script rule over a request: strips credentials, calls the runner within the limits, and takes back only the parts a script may change.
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
 * @spec openspec/specs/rule-pipeline/spec.md#requirement-a-script-sees-the-request-as-data-without-credentials-req-gtp-007
 */

declare(strict_types=1);

namespace OCA\Integriq\Service\Script;

use OCP\IAppConfig;

/**
 * The script rule's contract across the runner boundary (design A-2, A-3).
 */
final class ScriptRule {
	/**
	 * App config key of the instance ceiling for time.
	 */
	public const SETTING_MAX_TIMEOUT = 'script_max_timeout_ms';

	/**
	 * App config key of the instance ceiling for memory.
	 */
	public const SETTING_MAX_MEMORY = 'script_max_memory_mb';

	/**
	 * Default wall clock per run, in milliseconds.
	 */
	public const DEFAULT_TIMEOUT_MS = 1000;

	/**
	 * Default memory per run, in megabytes.
	 */
	public const DEFAULT_MEMORY_MB = 32;

	/**
	 * Largest answer a script may return, as JSON bytes.
	 */
	public const MAX_OUTPUT_BYTES = 1048576;

	/**
	 * Instance ceiling for a rule's time limit, in milliseconds.
	 */
	public const CEILING_TIMEOUT_MS = 5000;

	/**
	 * Instance ceiling for a rule's memory limit, in megabytes.
	 */
	public const CEILING_MEMORY_MB = 64;

	/**
	 * Headers that carry a credential: never sent to a script, never taken back.
	 */
	public const CREDENTIAL_HEADERS = ['authorization', 'cookie', 'set-cookie', 'proxy-authorization', 'x-api-key'];

	/**
	 * Constructor.
	 *
	 * @param ScriptRunnerInterface $runner    The runner ExApp.
	 * @param IAppConfig|null       $appConfig The instance ceilings; defaults without it.
	 */
	public function __construct(
		private readonly ScriptRunnerInterface $runner,
		private readonly ?IAppConfig $appConfig=null,
	) {
	}//end __construct()

	/**
	 * Whether the runner ExApp is there to run a script (REQ-GTP-006).
	 *
	 * @return bool Whether script rules can run on this instance.
	 *
	 * @spec openspec/specs/rule-pipeline/spec.md#requirement-without-the-runner-the-script-rule-is-not-offered-req-gtp-006
	 */
	public function isAvailable(): bool {
		return $this->runner->isAvailable();
	}//end isAvailable()

	/**
	 * The instance ceilings an administrator set, or the defaults (design A-3).
	 *
	 * @return array{timeoutMs: int, memoryMb: int}
	 *
	 * @spec openspec/specs/rule-pipeline/spec.md#requirement-a-script-that-exceeds-a-limit-fails-the-request-req-gtp-005
	 */
	public function ceilings(): array {
		$timeout = (int)($this->appConfig?->getValueInt('integriq', self::SETTING_MAX_TIMEOUT, self::CEILING_TIMEOUT_MS) ?? self::CEILING_TIMEOUT_MS);
		$memory = (int)($this->appConfig?->getValueInt('integriq', self::SETTING_MAX_MEMORY, self::CEILING_MEMORY_MB) ?? self::CEILING_MEMORY_MB);

		if ($timeout <= 0) {
			$timeout = self::CEILING_TIMEOUT_MS;
		}

		if ($memory <= 0) {
			$memory = self::CEILING_MEMORY_MB;
		}

		return [
			'timeoutMs' => $timeout,
			'memoryMb'  => $memory,
		];

	}//end ceilings()

	/**
	 * Refuse limits above the instance ceilings (design A-3).
	 *
	 * @param int $timeoutMs      The rule's time limit.
	 * @param int $memoryMb       The rule's memory limit.
	 * @param int $ceilingTimeout The instance ceiling for time.
	 * @param int $ceilingMemory  The instance ceiling for memory.
	 *
	 * @return string|null The refusal, or null when the limits fit.
	 *
	 * @spec openspec/specs/rule-pipeline/spec.md#requirement-a-script-that-exceeds-a-limit-fails-the-request-req-gtp-005
	 */
	public static function refuseLimits(int $timeoutMs, int $memoryMb, int $ceilingTimeout, int $ceilingMemory): ?string {
		if ($timeoutMs < 1 || $memoryMb < 8) {
			return 'A script needs a time limit of at least 1 ms and a memory limit of at least 8 MB.';
		}

		if ($timeoutMs > $ceilingTimeout) {
			return sprintf('The time limit %d ms is above this instance\'s ceiling of %d ms.', $timeoutMs, $ceilingTimeout);
		}

		if ($memoryMb > $ceilingMemory) {
			return sprintf('The memory limit %d MB is above this instance\'s ceiling of %d MB.', $memoryMb, $ceilingMemory);
		}

		return null;

	}//end refuseLimits()

	/**
	 * Refuse limits above the given instance ceilings, for a caller holding this rule.
	 *
	 * @param int                                  $timeoutMs The rule's time limit.
	 * @param int                                  $memoryMb  The rule's memory limit.
	 * @param array{timeoutMs: int, memoryMb: int} $ceilings  The instance ceilings, as ceilings() returns them.
	 *
	 * @return string|null The refusal, or null when the limits fit.
	 *
	 * @spec openspec/specs/rule-pipeline/spec.md#requirement-a-script-that-exceeds-a-limit-fails-the-request-req-gtp-005
	 */
	public function refusalWithin(int $timeoutMs, int $memoryMb, array $ceilings): ?string {
		return self::refuseLimits(
			timeoutMs: $timeoutMs,
			memoryMb: $memoryMb,
			ceilingTimeout: $ceilings['timeoutMs'],
			ceilingMemory: $ceilings['memoryMb']
		);

	}//end refusalWithin()

	/**
	 * Run the script over the request and return the reshaped request.
	 *
	 * @param string               $source    The script's function body.
	 * @param array<string, mixed> $request   `{timing, method, path, query, headers, body}` (+ `status` after).
	 * @param int                  $timeoutMs The time limit.
	 * @param int                  $memoryMb  The memory limit.
	 *
	 * @return array{request: array<string, mixed>, logs: array<int, string>, durationMs: int, sourceHash: string}
	 *
	 * @throws ScriptRunFailedException When the runner is absent or the script fails or answers too much.
	 *
	 * @spec openspec/specs/rule-pipeline/spec.md#requirement-a-script-rule-runs-in-the-isolated-runner-req-gtp-004
	 */
	public function run(string $source, array $request, int $timeoutMs=self::DEFAULT_TIMEOUT_MS, int $memoryMb=self::DEFAULT_MEMORY_MB): array {
		if ($this->runner->isAvailable() === false) {
			throw new ScriptRunFailedException(
				sprintf('This script rule needs the %s ExApp, which is not installed, not enabled or not answering.', ScriptRunnerInterface::APP_ID)
			);
		}

		$item = $request;
		$item['headers'] = self::withoutCredentials(headers: (array)($request['headers'] ?? []));

		// Egress stays empty: a script has no network (design A-3).
		$answer = $this->runner->run(
			[
				'source' => $source,
				'mode'   => 'perItem',
				// The runner hands each item to the script as `item` unchanged, so send the request itself, not a {json} wrapper.
				'items'  => [$item],
				'limits' => ['timeoutMs' => $timeoutMs, 'memoryMb' => $memoryMb, 'egress' => []],
			]
		);

		$encoded = json_encode($answer['items'] ?? null);
		if ($encoded === false || strlen($encoded) > self::MAX_OUTPUT_BYTES) {
			throw new ScriptRunFailedException('The script returned more than 1 MB.');
		}

		$out = $answer['items'][0] ?? null;
		if (is_array($out) === false) {
			throw new ScriptRunFailedException('The script returned no request.');
		}

		return [
			'request'    => self::takeBack(original: $request, out: $out),
			'logs'       => array_map('strval', array_values((array)($answer['logs'] ?? []))),
			'durationMs' => (int)($answer['durationMs'] ?? 0),
			'sourceHash' => hash('sha256', $source),
		];

	}//end run()

	/**
	 * Lower-case header names and drop the credential headers.
	 *
	 * @param array<string, mixed> $headers The headers.
	 *
	 * @return array<string, mixed> The headers a script may see.
	 */
	private static function withoutCredentials(array $headers): array {
		$clean = [];
		foreach ($headers as $name => $value) {
			$lower = strtolower((string)$name);
			if (in_array($lower, self::CREDENTIAL_HEADERS, true) === false) {
				$clean[$lower] = $value;
			}
		}

		return $clean;

	}//end withoutCredentials()

	/**
	 * Take back only query, headers and body (and status on an after rule).
	 *
	 * @param array<string, mixed> $original The request before the script.
	 * @param array<string, mixed> $out      What the script returned.
	 *
	 * @return array<string, mixed> The original request with the allowed parts replaced.
	 */
	private static function takeBack(array $original, array $out): array {
		$result = $original;
		foreach (['query', 'body'] as $key) {
			if (array_key_exists($key, $out) === true) {
				$result[$key] = $out[$key];
			}
		}

		if (is_array($out['headers'] ?? null) === true) {
			// Credentials of the original stay; a script cannot add or change one.
			$kept = [];
			foreach ((array)($original['headers'] ?? []) as $name => $value) {
				if (in_array(strtolower((string)$name), self::CREDENTIAL_HEADERS, true) === true) {
					$kept[(string)$name] = $value;
				}
			}

			$result['headers'] = self::withoutCredentials(headers: $out['headers']) + $kept;
		}

		if (($original['timing'] ?? null) === 'after' && is_int($out['status'] ?? null) === true) {
			$result['status'] = $out['status'];
		}

		return $result;

	}//end takeBack()
}//end class
