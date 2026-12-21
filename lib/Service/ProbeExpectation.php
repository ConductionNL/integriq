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
		$field = ($source['configuration']['probeExpect']['bodyHas'] ?? null);
		if (is_string($field) === false || $field === '' || self::succeeded(test: $test) === false) {
			return null;
		}

		if (self::carries(body: json_decode((string)($test['result']['response']['body'] ?? ''), true), field: $field) === true) {
			return null;
		}

		return $field;
	}//end missingField()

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

		$endpoint = ($configuration['probeEndpoint'] ?? '');
		if (is_string($endpoint) === false) {
			return '';
		}

		$endpoint = trim($endpoint);
		if ($endpoint === '' || str_starts_with($endpoint, '/') === false || str_starts_with($endpoint, '//') === true) {
			return '';
		}

		return $endpoint;
	}//end endpoint()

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
