<?php

/**
 * Whether a source's webhook registration should exist, and the address it points at.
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

use OCA\OpenRegister\Db\ObjectEntity;

/**
 * Active means the source is enabled, the flow exists and is enabled and the caller did
 * not switch it off. A flow catalogue that cannot be read is not "absent": the answer is
 * the `flow-unreadable` outcome, so the registration and its state are left alone.
 *
 * @spec openspec/changes/source-webhook-registration/specs/source-webhooks/spec.md#requirement-a-source-registers-its-webhook-at-the-provider-from-configuration-req-swh-001
 */
final class WebhookTarget {
	/**
	 * Constructor.
	 *
	 * @param WebhookFlows $flows The flow the webhook delivers to.
	 */
	public function __construct(
		private readonly WebhookFlows $flows,
	) {
	}//end __construct()

	/**
	 * The target, or the `flow-unreadable` outcome when the flow catalogue cannot be read.
	 *
	 * @param ObjectEntity         $source  The source; its organisation resolves a flow slug.
	 * @param array<string, mixed> $options The caller's options (`active` false switches it off).
	 *
	 * @return array{active: bool, hookUrl: string}|array{outcome: string, error: string}
	 *
	 * @spec openspec/changes/source-webhook-registration/specs/source-webhooks/spec.md#requirement-a-source-registers-its-webhook-at-the-provider-from-configuration-req-swh-001
	 */
	public function read(ObjectEntity $source, array $options): array {
		try {
			return $this->target(source: $source, options: $options);
		} catch (WebhookFlowsUnreadable $error) {
			return ['outcome' => 'flow-unreadable', 'error' => $error->getMessage()];
		}
	}//end read()

	/**
	 * Whether the registration should exist, and the address it points at.
	 *
	 * @param ObjectEntity         $source  The source; its organisation resolves a flow slug.
	 * @param array<string, mixed> $options The caller's options.
	 *
	 * @return array{active: bool, hookUrl: string}
	 *
	 * @throws WebhookFlowsUnreadable When the flow catalogue cannot be read.
	 */
	private function target(ObjectEntity $source, array $options): array {
		$data    = (array) $source->getObject();
		$webhook = (array) ($data['configuration']['webhook'] ?? []);
		if (($data['isEnabled'] ?? true) === false || ($options['active'] ?? true) === false) {
			return ['active' => false, 'hookUrl' => ''];
		}

		$flowId = trim((string) ($webhook['flow'] ?? ''));
		if ($flowId === '') {
			return ['active' => true, 'hookUrl' => trim((string) ($webhook['url'] ?? ''))];
		}

		$flow = $this->flows->find(flowId: $flowId, organisation: $source->getOrganisation());
		if ($flow === null || $flow['enabled'] === false) {
			return ['active' => false, 'hookUrl' => ''];
		}

		return ['active' => true, 'hookUrl' => $flow['hookUrl']];
	}//end target()
}//end class
