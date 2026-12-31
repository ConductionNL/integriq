<?php

/**
 * Reads and writes the secrets of a webhook registration through the credential broker.
 *
 * @category Service
 * @package  OCA\Integriq\Service\SourceWebhook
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

namespace OCA\Integriq\Service\SourceWebhook;

/**
 * The secrets of a webhook registration live in the credential broker only.
 *
 * @spec openspec/changes/source-webhook-registration/specs/source-webhooks/spec.md#requirement-a-source-registers-its-webhook-at-the-provider-from-configuration-req-swh-001
 */
interface WebhookSecrets {
	/**
	 * The secret a credential reference names, or '' when it cannot be read.
	 *
	 * @param array<string, mixed> $ref The reference, `{credentialId}` or `{credentialName}`.
	 *
	 * @return string The secret, or ''.
	 *
	 * @spec openspec/changes/source-webhook-registration/specs/source-webhooks/spec.md#requirement-a-source-registers-its-webhook-at-the-provider-from-configuration-req-swh-001
	 */
	public function read(array $ref): string;

	/**
	 * Write a secret over the credential a reference names.
	 *
	 * @param array<string, mixed> $ref    The reference, `{credentialId}`.
	 * @param string               $secret The secret.
	 *
	 * @return bool True when the broker took the write.
	 *
	 * @spec openspec/changes/source-webhook-registration/specs/source-webhooks/spec.md#requirement-a-source-registers-its-webhook-at-the-provider-from-configuration-req-swh-001
	 */
	public function write(array $ref, string $secret): bool;
}//end interface
