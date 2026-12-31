<?php

/**
 * Deletes webhook registrations at the provider.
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
 * Sends a registration's delete request for each id; a gone one (404) counts as deleted.
 * Used for a removal and for undoing a registration whose secret could not be stored.
 *
 * @spec openspec/changes/fix-webhook-registration-paths-and-refusals/specs/source-webhooks/spec.md#requirement-a-provider-secret-is-stored-by-credential-name-or-the-registration-is-undone
 */
final class WebhookDeletes {
	/**
	 * Constructor.
	 *
	 * @param SourceRequests   $requests  Sends the delete requests.
	 * @param WebhookTemplates $templates Renders the delete template.
	 */
	public function __construct(
		private readonly SourceRequests $requests,
		private readonly WebhookTemplates $templates,
	) {
	}//end __construct()

	/**
	 * Delete registrations at the provider.
	 *
	 * @param WebhookRun            $run       The registration being ensured.
	 * @param array<string, string> $ids       Key => provider id.
	 * @param array<string, mixed>  $variables The template variables.
	 *
	 * @return array<string, string> The ids the provider refused to delete.
	 *
	 * @spec openspec/changes/fix-webhook-registration-paths-and-refusals/specs/source-webhooks/spec.md#requirement-a-provider-secret-is-stored-by-credential-name-or-the-registration-is-undone
	 */
	public function all(WebhookRun $run, array $ids, array $variables): array {
		$left   = [];
		$delete = $run->request(name: 'delete');
		foreach ($ids as $key => $id) {
			$request = $this->templates->render(request: $delete, context: ['id' => $id, 'event' => $key, 'key' => $key, 'variables' => $variables]);
			$answer  = $this->requests->send(source: $run->source, request: $request);
			if ($answer['error'] !== '' && $answer['status'] !== 404) {
				$left[$key] = $id;
			}
		}

		return $left;
	}//end all()

	/**
	 * The outcome of a registration undone because its secret could not be stored.
	 *
	 * A hook at the provider that signs with a secret the broker does not hold can never
	 * be verified, so it is removed; one the provider refused to delete is named.
	 *
	 * @param array<string, string> $left The ids the provider refused to delete.
	 *
	 * @return array{outcome: string, error: string}
	 *
	 * @spec openspec/changes/fix-webhook-registration-paths-and-refusals/specs/source-webhooks/spec.md#requirement-a-provider-secret-is-stored-by-credential-name-or-the-registration-is-undone
	 */
	public function failedStore(array $left): array {
		$error = 'The provider\'s secret could not be stored, so the new registrations were removed again.';
		if ($left !== []) {
			$error = 'The provider\'s secret could not be stored, and the provider refused removing a new registration.';
		}

		return ['outcome' => 'secret-store-failed', 'error' => $error];
	}//end failedStore()
}//end class
