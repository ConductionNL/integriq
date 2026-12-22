<?php

/**
 * Answers the hook address and state of the flow a webhook delivers to.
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
 * The flow a source's webhook delivers to: whether it is enabled and the
 * absolute address of its webhook trigger.
 *
 * @spec openspec/changes/source-webhook-registration/specs/source-webhooks/spec.md#requirement-a-source-registers-its-webhook-at-the-provider-from-configuration-req-swh-001
 */
interface WebhookFlows {
	/**
	 * The flow's state and hook address, or null when the flow does not exist.
	 *
	 * A configuration package names the flow by slug; a slug is looked up in the
	 * organisation of the source that names it (FlowReferenceResolver).
	 *
	 * @param string      $flowId       The flow uuid or slug.
	 * @param string|null $organisation The organisation a slug is looked up in.
	 *
	 * @return array{enabled: bool, hookUrl: string}|null The flow, `hookUrl` '' when it has no webhook trigger.
	 *
	 * @throws WebhookFlowsUnreadable When it cannot tell whether the flow exists; never answered as null.
	 *
	 * @spec openspec/changes/source-webhook-registration/specs/source-webhooks/spec.md#requirement-a-source-registers-its-webhook-at-the-provider-from-configuration-req-swh-001
	 */
	public function find(string $flowId, ?string $organisation=null): ?array;
}//end interface
