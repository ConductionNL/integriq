<?php

/**
 * SystemOperationCredentials: OpenRegister's sessionless credential use (stub).
 *
 * @category Service
 * @package  OCA\OpenRegister\Service\Credential
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @link https://conduction.nl
 */

declare(strict_types=1);

namespace OCA\OpenRegister\Service\Credential;

/**
 * Webhook signature checks and background resolves without a user session, only inside
 * OpenRegister's system operation.
 *
 * @spec exclude Stub of an OpenRegister service; its spec (credential-broker) lives in OpenRegister.
 */
class SystemOperationCredentials {
	/**
	 * Whether a webhook delivery was signed with the secret held under a credential.
	 *
	 * @param string               $credentialId The credential bound to the receiving connection.
	 * @param string               $appId        The calling app's own id.
	 * @param string               $scheme       `github`, `jira` or `tempo`.
	 * @param string               $payload      The raw request body.
	 * @param array<string, mixed> $headers      The request headers.
	 *
	 * @return bool
	 */
	public function verifyWebhookSignature(string $credentialId, string $appId, string $scheme, string $payload, array $headers): bool {
		return false;
	}//end verifyWebhookSignature()

	/**
	 * Resolve an inject-only credential for a background job of an allowed app.
	 *
	 * @param string $credentialId The credential.
	 * @param string $appId        The calling app's own id.
	 * @param string $purpose      A short audit label.
	 *
	 * @return string|null
	 */
	public function resolveForSystemOperation(string $credentialId, string $appId, string $purpose): ?string {
		return null;
	}//end resolveForSystemOperation()
}//end class
