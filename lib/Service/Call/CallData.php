<?php

/**
 * The render boundary of an outbound call: what the source authored is a Twig
 * template, what the call carries is data.
 *
 * CallService renders the call configuration with the credential-hydrated
 * source in context. Only the source's own `configuration` and `headers` are
 * templates. The request data a call passes (a proxy caller's query, a Forms
 * answer, an object payload, a third-party cursor, a BSN) is taken out before
 * rendering and merged back afterwards, unrendered (security review #3043,
 * iq-a-f2 and api-f1). Never leaves CallService.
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

use OCA\Integriq\Service\CallServiceInterface;

/**
 * Separates per-call request data from the authored call config and merges it
 * back after rendering.
 *
 * @spec openspec/specs/http-call-engine/spec.md
 */
final class CallData {

	/**
	 * Per-call config keys that carry request data, never a template (api-f1).
	 *
	 * @var string[]
	 */
	public const KEYS = ['query', 'headers', 'json', 'body', 'form_params', 'multipart'];

	/**
	 * Take the per-call request data out of a call config before the source
	 * configuration is merged in and rendered.
	 *
	 * @param array $config The per-call configuration as the caller passed it.
	 *
	 * @return array{config: array, callData: array} The config without its data keys, and those keys.
	 *
	 * @spec openspec/specs/http-call-engine/spec.md
	 */
	public static function separate(array $config): array {
		$callData = [];
		foreach (self::KEYS as $key) {
			if (array_key_exists($key, $config) === true) {
				$callData[$key] = $config[$key];
				unset($config[$key]);
			}
		}

		return ['config' => $config, 'callData' => $callData];
	}//end separate()

	/**
	 * The dotted keys of per-call values that look like a Twig template (pp-f1).
	 *
	 * Before api-f1 such a value was rendered with the source in context; it is
	 * now sent literally, which CallService logs so an admin can move the
	 * template into the source configuration. Only keys are returned, never
	 * values: they can be credentials or personal data.
	 *
	 * @param array $callData The per-call request data.
	 *
	 * @return string[] The dotted keys holding a `{{ ... }}` string.
	 *
	 * @spec openspec/specs/http-call-engine/spec.md
	 */
	public static function templateKeys(array $callData): array {
		$keys = [];
		$walk = static function (mixed $value, string $path) use (&$walk, &$keys): void {
			if (is_array($value) === true) {
				foreach ($value as $key => $item) {
					$walk($item, $path . '.' . $key);
				}

				return;
			}

			if (is_string($value) === true && str_contains($value, '{{') === true && str_contains($value, '}}') === true) {
				$keys[] = $path;
			}
		};
		foreach ($callData as $key => $value) {
			$walk($value, (string)$key);
		}

		return $keys;
	}//end templateKeys()

	/**
	 * Merge the unrendered per-call request data into the rendered config (api-f1).
	 *
	 * The per-call value is the more specific statement and wins over what the
	 * source configuration authored for the same key: query and JSON keys are
	 * replaced key by key, headers case-insensitively, and a body or multipart
	 * payload as a whole. The per-call keys keep their position first, in the
	 * caller's order, as the source-level merge always put them.
	 *
	 * @param array $config   The rendered call configuration.
	 * @param array $callData The per-call request data, unrendered.
	 *
	 * @return array The configuration with the call data merged in.
	 *
	 * @spec openspec/specs/http-call-engine/spec.md
	 */
	public static function merge(array $config, array $callData): array {
		if ($callData === []) {
			return $config;
		}

		$config = self::mergeKeyed(config: $config, callData: $callData);

		$callHeaders = ($callData['headers'] ?? null);
		if (is_array($callHeaders) === true && $callHeaders !== []) {
			$config['headers'] = array_merge($callHeaders, self::withoutHeaders(headers: (array)($config['headers'] ?? []), names: $callHeaders));
		}

		foreach (['body', 'multipart'] as $key) {
			if (array_key_exists($key, $callData) === true && $callData[$key] !== null) {
				$config[$key] = $callData[$key];
			}
		}

		$ordered = array_intersect_key(array_replace($callData, $config), $callData);

		return array_replace($ordered, $config);
	}//end merge()

	/**
	 * Merge the per-call query, JSON and form parameters key by key (api-f1).
	 *
	 * An array value is replaced key by key over what the source authored;
	 * any other value replaces the authored one as a whole.
	 *
	 * @param array $config   The rendered call configuration.
	 * @param array $callData The per-call request data, unrendered.
	 *
	 * @return array The configuration with those keys merged in.
	 *
	 * @spec openspec/specs/http-call-engine/spec.md
	 */
	private static function mergeKeyed(array $config, array $callData): array {
		foreach (['query', 'json', 'form_params'] as $key) {
			if (array_key_exists($key, $callData) === false) {
				continue;
			}

			if (is_array($callData[$key]) === true && is_array($config[$key] ?? null) === true) {
				$config[$key] = array_replace_recursive($config[$key], $callData[$key]);
				continue;
			}

			$config[$key] = $callData[$key];
		}

		return $config;
	}//end mergeKeyed()

	/**
	 * Merge outside caller input beneath the rendered config (iq-a-f2).
	 *
	 * The input under {@see CallServiceInterface::CALLER_INPUT} comes from a
	 * caller outside the platform. The source's own (rendered) query
	 * parameters and headers win over it, headers compared case-insensitively,
	 * so the caller can neither override nor duplicate what the source
	 * authored. A non-empty caller payload is the request payload.
	 *
	 * @param array $config      The rendered call configuration.
	 * @param array $callerInput The caller's `query`, `headers`, `body`, `json`, `form_params` and `multipart`.
	 *
	 * @return array The configuration with the caller input merged in.
	 *
	 * @spec openspec/specs/http-call-engine/spec.md
	 */
	public static function mergeCallerInput(array $config, array $callerInput): array {
		$callerQuery = ($callerInput['query'] ?? []);
		if (is_array($callerQuery) === true && $callerQuery !== []) {
			$config['query'] = array_replace($callerQuery, (array)($config['query'] ?? []));
		}

		$callerHeaders = ($callerInput['headers'] ?? []);
		if (is_array($callerHeaders) === true && $callerHeaders !== []) {
			$authored = (array)($config['headers'] ?? []);
			$config['headers'] = array_merge(self::withoutHeaders(headers: $callerHeaders, names: $authored), $authored);
		}

		foreach (['body', 'json', 'form_params', 'multipart'] as $payloadKey) {
			$callerPayload = ($callerInput[$payloadKey] ?? null);
			if ($callerPayload !== null && $callerPayload !== '' && $callerPayload !== []) {
				$config[$payloadKey] = $callerPayload;
			}
		}

		return $config;
	}//end mergeCallerInput()

	/**
	 * The headers without those named (case-insensitively) in another header set.
	 *
	 * @param array $headers The headers to filter.
	 * @param array $names   Headers whose names are removed from $headers.
	 *
	 * @return array The remaining headers.
	 */
	private static function withoutHeaders(array $headers, array $names): array {
		$names = array_change_key_case($names, CASE_LOWER);

		return array_filter(
			$headers,
			static fn (mixed $name): bool => array_key_exists(strtolower((string)$name), $names) === false,
			ARRAY_FILTER_USE_KEY
		);
	}//end withoutHeaders()
}//end class
