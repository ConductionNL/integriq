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
use OCA\Integriq\Service\SessionlessCredentials;
use OCP\IUserSession;
use Psr\Container\ContainerInterface;
use Throwable;

/**
 * Reads the inject-only webhook secret for integriq, which the registration
 * sends to Jira. The registration runs in the background job, so without a
 * session the secret is resolved inside OpenRegister's system operation
 * (`SessionlessCredentials`); with a session, or on an OpenRegister without
 * that resolve, through the broker's `resolveInjectable()`. Any failure (no
 * broker, unknown credential, integriq not in its allowedApps, a host-locked
 * credential) answers an empty secret, so nothing is registered.
 *
 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-credentials-are-used-without-a-session-only-inside-openregisters-system-operation-req-jts-020
 */
final class BrokerJiraWebhookSecret implements JiraWebhookSecret {
	/**
	 * Constructor.
	 *
	 * @param ContainerInterface     $container   Resolves the OpenRegister broker when it is installed.
	 * @param SessionlessCredentials $sessionless The resolve inside OpenRegister's system operation.
	 * @param IUserSession           $userSession Whether a user session is present.
	 *
	 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-credentials-are-used-without-a-session-only-inside-openregisters-system-operation-req-jts-020
	 */
	public function __construct(
		private readonly ContainerInterface $container,
		private readonly SessionlessCredentials $sessionless,
		private readonly IUserSession $userSession,
	) {
	}//end __construct()

	/**
	 * The secret held under a credential id, or an empty string when it cannot be read.
	 *
	 * @param string $credentialId The broker credential id of the webhook secret.
	 *
	 * @return string The secret, or ''.
	 *
	 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-credentials-are-used-without-a-session-only-inside-openregisters-system-operation-req-jts-020
	 */
	public function secret(string $credentialId): string {
		if (trim($credentialId) === '') {
			return '';
		}

		try {
			$secret = $this->resolved(credentialId: $credentialId);
		} catch (Throwable) {
			return '';
		}

		if (is_string($secret) === false) {
			return '';
		}

		return $secret;
	}//end secret()

	/**
	 * Resolve through the sessionless path when there is no session and OpenRegister offers it.
	 *
	 * @param string $credentialId The credential id.
	 *
	 * @return mixed The broker's answer.
	 */
	private function resolved(string $credentialId): mixed {
		if ($this->userSession->getUser() === null && $this->sessionless->available() === true) {
			return $this->sessionless->resolve(credentialId: $credentialId, purpose: 'issue-tracker-webhook-registration');
		}

		return $this->container->get(BrokeredCallService::BROKER_CLASS)
			->resolveInjectable($credentialId, BrokeredCallServiceInterface::APP_ID);
	}//end resolved()
}//end class
