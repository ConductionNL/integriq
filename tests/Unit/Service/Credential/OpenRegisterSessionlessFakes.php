<?php

/**
 * Stand-ins for OpenRegister's sessionless credential value classes, defined only when the real
 * OpenRegister (openregister#16509) is not loaded. The entry point itself is a fake object the
 * test container hands out; only its class name has to exist.
 *
 * @category Tests
 * @package  OCA\Integriq\Tests\Unit\Service\Credential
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

namespace OCA\OpenRegister\Service\Credential;

if (class_exists(SystemCredentialAccess::class) === false) {
	/**
	 * Name-only stand-in for the entry point.
	 */
	class SystemCredentialAccess {
	}
}

if (class_exists(SystemCredentialUse::class) === false) {
	/**
	 * The credential and the calling app.
	 */
	final class SystemCredentialUse {
		/**
		 * @param string $credentialId The credential.
		 * @param string $appId        The calling app.
		 */
		public function __construct(
			public readonly string $credentialId,
			public readonly string $appId,
		) {
		}
	}
}

if (class_exists(WebhookDelivery::class) === false) {
	/**
	 * The scheme, raw body and headers.
	 */
	final class WebhookDelivery {
		public const SCHEME_GITHUB = 'github-sha256';

		/**
		 * @var array<string, string>
		 */
		public array $headers = [];

		/**
		 * @param string $scheme  The scheme.
		 * @param string $payload The raw body.
		 */
		public function __construct(
			public readonly string $scheme,
			public readonly string $payload,
		) {
		}

		/**
		 * @param array<string, string> $headers The headers.
		 *
		 * @return self
		 */
		public function withHeaders(array $headers): self {
			$copy = clone $this;
			$copy->headers = array_change_key_case($headers, CASE_LOWER);

			return $copy;
		}

		/**
		 * @param string $name The header.
		 *
		 * @return string
		 */
		public function header(string $name): string {
			return (string) ($this->headers[strtolower($name)] ?? '');
		}
	}
}
