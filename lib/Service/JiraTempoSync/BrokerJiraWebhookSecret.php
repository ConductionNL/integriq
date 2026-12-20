<?php

/**
 * Resolves the Jira webhook secret from OpenRegister's credential broker.
 *
 * @category Service
 * @package  OCA\Integriq\Service\JiraTempoSync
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

namespace OCA\Integriq\Service\JiraTempoSync;

use OCA\Integriq\Service\BrokeredCallService;
use OCA\Integriq\Service\BrokeredCallServiceInterface;
use Psr\Container\ContainerInterface;
use Throwable;

/**
 * Reads the inject-only webhook secret for integriq through the broker's
 * `resolveInjectable()`. Any failure (no broker, unknown credential, integriq
 * not in its allowedApps, a host-locked credential) answers an empty secret,
 * which makes the receiver refuse the delivery.
 *
 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-the-sync-is-driven-by-jira-webhooks-req-jts-008
 */
final class BrokerJiraWebhookSecret implements JiraWebhookSecret {
	/**
	 * Constructor.
	 *
	 * @param ContainerInterface $container Resolves the OpenRegister broker when it is installed.
	 *
	 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-the-sync-is-driven-by-jira-webhooks-req-jts-008
	 */
	public function __construct(
		private readonly ContainerInterface $container,
	) {
	}//end __construct()

	/**
	 * The secret held under a credential id, or an empty string when it cannot be read.
	 *
	 * @param string $credentialId The broker credential id of the webhook secret.
	 *
	 * @return string The secret, or ''.
	 *
	 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-the-sync-is-driven-by-jira-webhooks-req-jts-008
	 */
	public function secret(string $credentialId): string {
		if (trim($credentialId) === '') {
			return '';
		}

		try {
			$secret = $this->container->get(BrokeredCallService::BROKER_CLASS)
				->resolveInjectable($credentialId, BrokeredCallServiceInterface::APP_ID);
		} catch (Throwable) {
			return '';
		}

		if (is_string($secret) === false) {
			return '';
		}

		return $secret;
	}//end secret()
}//end class
