<?php

/**
 * Keeps a source's webhook registration state through a configuration write.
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
 * The state (the provider's hook ids and the fingerprint) is the only record of the hooks
 * at the provider. A configuration write that drops or carries a stale state would orphan
 * them, so every write the registration did not make (WebhookStateWrites) keeps the stored state.
 *
 * @spec openspec/changes/fix-webhook-registration-paths-and-refusals/specs/source-webhooks/spec.md#requirement-a-configuration-write-keeps-the-webhook-registration-state
 */
final class WebhookStateKeeper {
	/**
	 * The configuration to save instead, or null when the write may stand.
	 *
	 * @param array<string, mixed> $stored The stored source.
	 * @param array<string, mixed> $saved  The source as it is about to be saved.
	 *
	 * @return array<string, mixed>|null The saved configuration with the stored state back.
	 */
	public function kept(array $stored, array $saved): ?array {
		$state = ($stored['configuration']['webhook']['state'] ?? null);
		if (is_array($state) === false || $state === []) {
			return null;
		}

		$configuration = (array) ($saved['configuration'] ?? []);
		if (($configuration['webhook']['state'] ?? null) === $state) {
			return null;
		}

		$configuration['webhook']          = (array) ($configuration['webhook'] ?? []);
		$configuration['webhook']['state'] = $state;
		return $configuration;
	}//end kept()
}//end class
