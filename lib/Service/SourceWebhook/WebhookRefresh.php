<?php

/**
 * Refreshes the kept webhook registrations a provider inactivated.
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
 * A kept registration is refreshed when the `refresh.when` condition holds on the
 * answer of its `read` request, or always when there is no condition.
 *
 * @spec openspec/changes/source-webhook-registration/specs/source-webhooks/spec.md#requirement-a-source-registers-its-webhook-at-the-provider-from-configuration-req-swh-001
 */
final class WebhookRefresh {
	/**
	 * Constructor.
	 *
	 * @param SourceRequests   $requests  Sends the read and refresh requests.
	 * @param WebhookTemplates $templates Renders them.
	 */
	public function __construct(
		private readonly SourceRequests $requests,
		private readonly WebhookTemplates $templates,
	) {
	}//end __construct()

	/**
	 * Refresh the kept registrations whose `refresh.when` condition holds.
	 *
	 * @param WebhookRun           $run     The registration being ensured.
	 * @param array<string, mixed> $context The template context.
	 *
	 * @return array{outcome: string} `kept` or `refreshed`.
	 *
	 * @spec openspec/changes/source-webhook-registration/specs/source-webhooks/spec.md#requirement-a-source-registers-its-webhook-at-the-provider-from-configuration-req-swh-001
	 */
	public function refresh(WebhookRun $run, array $context): array {
		$refresh = $run->request(name: 'refresh');
		if ($refresh === []) {
			return ['outcome' => 'kept'];
		}

		$outcome = 'kept';
		foreach ($run->ids() as $key => $id) {
			$idContext = $context + ['id' => $id, 'event' => $key, 'key' => $key];
			if ($this->needsRefresh(run: $run, context: $idContext) === false) {
				continue;
			}

			$this->requests->send(source: $run->source, request: $this->templates->render(request: $refresh, context: $idContext));
			$outcome = 'refreshed';
		}

		return ['outcome' => $outcome];
	}//end refresh()

	/**
	 * Whether one registration needs a refresh: `refresh.when` holds on the `read` answer, or there is no condition.
	 *
	 * @param WebhookRun           $run     The registration being ensured.
	 * @param array<string, mixed> $context The template context with its id.
	 *
	 * @return bool
	 */
	private function needsRefresh(WebhookRun $run, array $context): bool {
		$when = ($run->request(name: 'refresh')['when'] ?? null);
		$read = $run->request(name: 'read');
		if (is_array($when) === false || $read === []) {
			return true;
		}

		$answer = $this->requests->send(source: $run->source, request: $this->templates->render(request: $read, context: $context));
		if ($answer['error'] !== '') {
			return false;
		}

		return $run->valueAt(data: $answer['body'], path: (string) ($when['path'] ?? '')) === ($when['equals'] ?? null);
	}//end needsRefresh()
}//end class
