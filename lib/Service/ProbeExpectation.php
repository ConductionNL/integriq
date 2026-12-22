<?php

/**
 * The field a source's probe answer must carry.
 *
 * @category Service
 * @package  OCA\Integriq\Service
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git_id>
 *
 * @link https://www.Integriq.nl
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Service;

/**
 * Reads `configuration.probeExpect.bodyHas` of a source and checks a probe answer for it.
 *
 * Used by SourceTestService when it probes a source: a 2xx/3xx answer without the
 * named field reads as a refused credential (an expired Jira token answers `/myself` with 404 and
 * every search with an empty page, never 401).
 *
 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-the-jira-probe-passes-only-on-a-real-account-req-jts-002
 */
final class ProbeExpectation {
	/**
	 * The field a successful probe answer must carry and does not, or null.
	 *
	 * Some APIs never answer 401 to a bad credential: an expired Jira token gets 404
	 * from `/rest/api/3/myself` and an empty page from every search. A source names a
	 * top-level field of the JSON body in `configuration.probeExpect.bodyHas`, and a
	 * 2xx/3xx answer without it reads as a refused credential.
	 *
	 * @param array<string,mixed>|null $source The source object.
	 * @param array<string,mixed>      $test   The source test outcome.
	 *
	 * @return string|null The missing field, or null when nothing is expected or it is there.
	 *
	 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-the-jira-probe-passes-only-on-a-real-account-req-jts-002
	 */
	public function missingField(array|null $source, array $test): string|null {
		return $this->missingFieldOf(field: ($source['configuration']['probeExpect']['bodyHas'] ?? null), test: $test);
	}//end missingField()

	/**
	 * The probes a connection test runs, in order.
	 *
	 * `configuration.probeSteps` lists them, each with an `endpoint`, an
	 * optional `method` (GET) and an optional `bodyHas` (or `expect.bodyHas`).
	 * Without steps the one probe is `probeEndpoint` with `probeExpect`. A step
	 * whose endpoint is not a path relative to the source is left out.
	 *
	 * @param array<string,mixed>|null $source The source object.
	 *
	 * @return list<array{endpoint: string, method: string, bodyHas: string|null}>
	 *
	 * @spec openspec/changes/source-sync-generics/specs/source-management/spec.md#requirement-the-connection-test-uses-the-sources-probe-req-src-probe
	 */
	public function steps(array|null $source): array {
		$configured = ($source['configuration']['probeSteps'] ?? null);
		if (is_array($configured) === false || $configured === []) {
			$field = ($source['configuration']['probeExpect']['bodyHas'] ?? null);
			return [['endpoint' => $this->endpoint(source: $source), 'method' => 'GET', 'bodyHas' => self::fieldOrNull(field: $field)]];
		}

		$steps = [];
		foreach ($configured as $step) {
			if (is_array($step) === false) {
				continue;
			}

			$endpoint = self::relativePath(endpoint: ($step['endpoint'] ?? ''));
			if ($endpoint === '') {
				continue;
			}

			$steps[] = [
				'endpoint' => $endpoint,
				'method' => strtoupper(trim((string)($step['method'] ?? 'GET'))),
				'bodyHas' => self::fieldOrNull(field: ($step['bodyHas'] ?? ($step['expect']['bodyHas'] ?? null))),
			];
		}

		return $steps;
	}//end steps()

	/**
	 * The first `{{ source.<path> }}` setting in a probe endpoint that is empty on the source, or null.
	 *
	 * A probe step such as `/orgs/{{ source.configuration.webhook.variables.organisation }}`
	 * renders a blank path segment while the setting is unset, and the API then answers
	 * 404 for a reason that has nothing to do with the credential. Naming the setting
	 * lets the test say what to fill in instead.
	 *
	 * @param string $endpoint The step's endpoint template.
	 * @param mixed  $source   The source object (anything else reads as empty).
	 *
	 * @return string|null The empty setting (`source.<path>`), or null when every one is set.
	 *
	 * @spec openspec/changes/source-sync-generics/specs/source-management/spec.md#requirement-the-connection-test-uses-the-sources-probe-req-src-probe
	 */
	public function emptySetting(string $endpoint, mixed $source): string|null {
		preg_match_all('/\{\{\s*source\.([A-Za-z0-9_.]+)\s*\}\}/', $endpoint, $matches);
		foreach ($matches[1] as $path) {
			if (self::filled(value: self::valueAt(data: $source, path: $path)) === false) {
				return 'source.' . $path;
			}
		}

		return null;
	}//end emptySetting()

	/**
	 * The value at a dotted path in nested arrays, or null when a step of the path is missing.
	 *
	 * @param mixed  $data The data.
	 * @param string $path The dotted path.
	 *
	 * @return mixed
	 */
	private static function valueAt(mixed $data, string $path): mixed {
		foreach (explode('.', $path) as $key) {
			if (is_array($data) === false || array_key_exists($key, $data) === false) {
				return null;
			}

			$data = $data[$key];
		}

		return $data;
	}//end valueAt()

	/**
	 * Whether a setting holds a non-blank scalar value.
	 *
	 * @param mixed $value The value.
	 *
	 * @return bool
	 */
	private static function filled(mixed $value): bool {
		return is_scalar($value) === true && trim((string)$value) !== '';
	}//end filled()

	/**
	 * The field a successful answer must carry and does not, or null.
	 *
	 * @param mixed               $field The expected field, or null for none.
	 * @param array<string,mixed> $test  The source test outcome.
	 *
	 * @return string|null
	 *
	 * @spec openspec/changes/source-sync-generics/specs/source-management/spec.md#requirement-the-connection-test-uses-the-sources-probe-req-src-probe
	 */
	public function missingFieldOf(mixed $field, array $test): string|null {
		if (is_string($field) === false || $field === '' || self::succeeded(test: $test) === false) {
			return null;
		}

		if (self::carries(body: json_decode((string)($test['result']['response']['body'] ?? ''), true), field: $field) === true) {
			return null;
		}

		return $field;
	}//end missingFieldOf()

	/**
	 * The path a probe calls on a source: `configuration.probeEndpoint`, or the source root.
	 *
	 * Some APIs answer nothing useful at their root (Passwork and Tempo answer 404 there),
	 * so a source can name a cheap read to probe instead. Only a path relative to
	 * `location` is taken: a value with a scheme or a host would send the probe somewhere
	 * else than the source itself, so it falls back to the root.
	 *
	 * @param array<string,mixed>|null $source The source object.
	 *
	 * @return string The path, empty for the source root.
	 *
	 * @spec openspec/changes/passwork-source/specs/passwork-source/spec.md#requirement-integriq-ships-a-passwork-source-template-req-pwk-002
	 */
	public function endpoint(array|null $source): string {
		$configuration = ($source['configuration'] ?? []);
		if (is_array($configuration) === false) {
			return '';
		}

		return self::relativePath(endpoint: ($configuration['probeEndpoint'] ?? ''));
	}//end endpoint()

	/**
	 * A path relative to the source, or '' for anything else (absolute URL, `//host`, not a string).
	 *
	 * @param mixed $endpoint The configured endpoint.
	 *
	 * @return string
	 *
	 * @spec openspec/changes/source-sync-generics/specs/source-management/spec.md#requirement-the-connection-test-uses-the-sources-probe-req-src-probe
	 */
	private static function relativePath(mixed $endpoint): string {
		if (is_string($endpoint) === false) {
			return '';
		}

		$endpoint = trim($endpoint);
		if ($endpoint === '' || str_starts_with($endpoint, '/') === false || str_starts_with($endpoint, '//') === true) {
			return '';
		}

		return $endpoint;
	}//end relativePath()

	/**
	 * A non-empty field name, or null.
	 *
	 * @param mixed $field The configured field.
	 *
	 * @return string|null
	 *
	 * @spec openspec/changes/source-sync-generics/specs/source-management/spec.md#requirement-the-connection-test-uses-the-sources-probe-req-src-probe
	 */
	private static function fieldOrNull(mixed $field): ?string {
		if (is_string($field) === false || trim($field) === '') {
			return null;
		}

		return trim($field);
	}//end fieldOrNull()

	/**
	 * Whether a decoded JSON body carries a non-empty top-level field.
	 *
	 * @param mixed  $body  The decoded body.
	 * @param string $field The field.
	 *
	 * @return bool True when it does.
	 */
	private static function carries(mixed $body, string $field): bool {
		return is_array($body) === true && empty($body[$field]) === false;
	}//end carries()

	/**
	 * Whether a source test got a 2xx/3xx answer.
	 *
	 * @param array<string,mixed> $test The source test outcome.
	 *
	 * @return bool True for an answer below 400.
	 */
	private static function succeeded(array $test): bool {
		$code = ($test['statusCode'] ?? null);
		return $test['outcome'] === SourceTestService::OUTCOME_RESPONSE && $code !== null && $code < 400;
	}//end succeeded()
}//end class
