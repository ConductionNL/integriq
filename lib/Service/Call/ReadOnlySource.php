<?php

/**
 * The read-only guard of a source: which calls it lets out.
 *
 * A source with `readOnly: true` may only be read (any value but absent,
 * null or false counts: the switch fails closed). The guard is a security
 * control, not a convenience: it decides on the method the call engine is
 * about to send, after every override (the caller's method, a flow node's
 * request method, the source's `createMethod`/`updateMethod`/`destroyMethod`)
 * has been applied, and before any request is built. It reads the source as
 * stored, so a call configuration or a flow can never switch it off.
 *
 * The switch is read from two places of the stored source: the top-level
 * `readOnly`/`readOnlyAllow` and the same keys inside its free-form
 * `configuration`. Either one switches the guard on. The second place is
 * always stored, so a source schema that predates the guard (and would drop
 * the top-level properties as undeclared) cannot turn the guard off.
 *
 * Passes: GET, and the exact non-GET calls the source declares in
 * `readOnlyAllow` (its login and logout, as `{method, endpoint}`), matched on
 * the method and the endpoint path without its query string. Refused: every
 * other method, and a GET that asks the server to treat it as another method
 * through a method-override header.
 *
 * @category Service
 * @package  OCA\Integriq\Service\Call
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * @link https://www.integriq.nl
 */

declare(strict_types=1);

namespace OCA\Integriq\Service\Call;

/**
 * Decides whether a call to a read-only source may leave the process.
 *
 * @spec openspec/changes/source-read-only-guard/specs/http-call-engine/spec.md#requirement-a-read-only-source-sends-only-reads-req-rog-001
 */
final class ReadOnlySource {

	/**
	 * Headers that ask a server to treat a request as another method.
	 */
	private const METHOD_OVERRIDE_HEADERS = ['x-http-method-override', 'x-http-method', 'x-method-override'];

	/**
	 * Constructor.
	 *
	 * @param array<string, mixed> $sourceData The source as stored.
	 */
	public function __construct(
		private readonly array $sourceData,
	) {

	}//end __construct()

	/**
	 * Whether the source is read-only. Fails closed (ADR-102): any value but
	 * absent, null or boolean false switches the guard on, so a mistyped
	 * `"true"` or `1` still guards the source.
	 *
	 * @return bool
	 *
	 * @spec openspec/changes/source-read-only-guard/specs/http-call-engine/spec.md#requirement-a-read-only-source-sends-only-reads-req-rog-001
	 */
	public function applies(): bool {
		return ($this->sourceData['readOnly'] ?? false) !== false || ($this->configuration()['readOnly'] ?? false) !== false;
	}//end applies()

	/**
	 * The source's free-form configuration; anything but an array holds nothing.
	 *
	 * @return array<string, mixed>
	 *
	 * @spec openspec/changes/source-read-only-guard/specs/http-call-engine/spec.md#requirement-the-guard-survives-a-source-schema-that-lags-req-rog-002
	 */
	private function configuration(): array {
		$configuration = ($this->sourceData['configuration'] ?? []);
		if (is_array($configuration) === false) {
			return [];
		}

		return $configuration;
	}//end configuration()

	/**
	 * Why the call is refused, or null when it may be sent.
	 *
	 * @param CallRequestLine      $line   The method and endpoint about to be sent.
	 * @param array<string, mixed> $config The merged call configuration (its headers are checked).
	 *
	 * @return string|null The refusal, naming the method and endpoint, never a credential.
	 *
	 * @spec openspec/changes/source-read-only-guard/specs/http-call-engine/spec.md#requirement-a-read-only-source-sends-only-reads-req-rog-001
	 */
	public function refusal(CallRequestLine $line, array $config): ?string {
		if ($this->applies() === false) {
			return null;
		}

		if ($line->method === 'GET') {
			return $this->overrideRefusal(headers: ($config['headers'] ?? []));
		}

		if ($this->declares(line: $line) === true) {
			return null;
		}

		return 'Refused: source is read-only; ' . $line->describe() . ' is not one of its declared calls';
	}//end refusal()

	/**
	 * A refusal when a GET carries a method-override header, else null.
	 *
	 * @param mixed $headers The call's headers.
	 *
	 * @return string|null
	 */
	private function overrideRefusal(mixed $headers): ?string {
		if (is_array($headers) === false) {
			return null;
		}

		$names = array_map(static fn ($name): string => strtolower((string)$name), array_keys($headers));
		if (array_intersect($names, self::METHOD_OVERRIDE_HEADERS) === []) {
			return null;
		}

		return 'Refused: source is read-only; a method-override header is not allowed';
	}//end overrideRefusal()

	/**
	 * Whether the source declares this exact non-GET call (its login or logout).
	 *
	 * @param CallRequestLine $line The method and endpoint about to be sent.
	 *
	 * @return bool
	 */
	private function declares(CallRequestLine $line): bool {
		foreach ($this->declaredCalls() as $declared) {
			if ($declared->equals(other: $line) === true) {
				return true;
			}
		}

		return false;
	}//end declares()

	/**
	 * The declared non-GET calls; a malformed entry declares nothing.
	 *
	 * The top-level list is used when it is stored, else the one in the
	 * configuration: the two places never add up to more than one list.
	 *
	 * @return array<int, CallRequestLine>
	 */
	private function declaredCalls(): array {
		$allow = ($this->sourceData['readOnlyAllow'] ?? $this->configuration()['readOnlyAllow'] ?? []);
		if (is_array($allow) === false) {
			return [];
		}

		$lines = array_map(fn ($entry): ?CallRequestLine => $this->declaredLine(entry: $entry), $allow);

		return array_values(array_filter($lines));
	}//end declaredCalls()

	/**
	 * One declared call (`{method, endpoint}`), or null when the entry is not one.
	 *
	 * @param mixed $entry One entry of `readOnlyAllow`.
	 *
	 * @return CallRequestLine|null
	 */
	private function declaredLine(mixed $entry): ?CallRequestLine {
		if (is_array($entry) === false || is_string($entry['method'] ?? null) === false || is_string($entry['endpoint'] ?? null) === false) {
			return null;
		}

		$line = new CallRequestLine(method: $entry['method'], endpoint: $entry['endpoint']);
		if ($line->isComplete() === false) {
			return null;
		}

		return $line;
	}//end declaredLine()
}//end class
