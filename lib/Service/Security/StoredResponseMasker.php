<?php

/**
 * Integriq StoredResponseMasker.
 *
 * Masks a stored call record response the way the call engine masks one on
 * write: its headers, and its body when that is UTF-8 text.
 *
 * @category Service
 * @package  OCA\Integriq\Service\Security
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://www.Integriq.nl
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Service\Security;

/**
 * Masks a stored call record response with the engine's sensitive-field rules.
 *
 * @spec openspec/specs/http-call-engine/spec.md#requirement-req-006-calllog-request-response-redaction-before-persistence
 */
class StoredResponseMasker {

	/**
	 * Constructor.
	 *
	 * @param SensitiveFieldRegistry $registry The masking the engine applies on write.
	 */
	public function __construct(
		private readonly SensitiveFieldRegistry $registry,
	) {
	}//end __construct()

	/**
	 * The stored response with its headers and body masked, or null when nothing changes.
	 *
	 * @param mixed $stored The `response` column as stored (JSON text).
	 *
	 * @return string|null The masked response as JSON, or null to leave the row alone.
	 *
	 * @spec openspec/specs/http-call-engine/spec.md#requirement-req-006-calllog-request-response-redaction-before-persistence
	 */
	public function maskedResponse(mixed $stored): ?string {
		if (is_string($stored) === false || $stored === '') {
			return null;
		}

		$response = json_decode($stored, true);
		if (is_array($response) === false) {
			return null;
		}

		$masked = $this->maskedParts(response: $response);
		if ($masked === $response) {
			return null;
		}

		$encoded = json_encode($masked);
		if ($encoded === false) {
			return null;
		}

		return $encoded;
	}//end maskedResponse()

	/**
	 * A decoded response with its headers and, when UTF-8, its body masked.
	 *
	 * @param array<string, mixed> $response The decoded response.
	 *
	 * @return array<string, mixed>
	 */
	private function maskedParts(array $response): array {
		$masked = $response;
		if (is_array($masked['headers'] ?? null) === true) {
			$masked['headers'] = $this->registry->redactHeaders(headers: $masked['headers']);
		}

		if (is_string($masked['body'] ?? null) === true && ($masked['encoding'] ?? 'UTF-8') === 'UTF-8') {
			$masked['body'] = $this->registry->redactIssuedTokensInJson(body: $masked['body']);
		}

		return $masked;
	}//end maskedParts()
}//end class
