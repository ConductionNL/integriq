<?php

/**
 * A TempoSecretWriter over OpenRegister's credential broker.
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
use SensitiveParameter;
use Throwable;

/**
 * Writes through the broker's `rewriteInjectable()`, the trusted in-process
 * path the Passwork session store takes too: only a plain inject-only secret
 * that integriq may read is rewritten, and any refusal leaves it unchanged.
 *
 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-tempo-worklogs-arrive-by-webhook-req-jts-016
 */
final class BrokerTempoSecretWriter implements TempoSecretWriter {
	/**
	 * The broker's request value object.
	 */
	private const REQUEST_CLASS = 'OCA\OpenRegister\Service\Credential\InjectableSecretRequest';

	/**
	 * Constructor.
	 *
	 * @param ContainerInterface $container Resolves the broker lazily.
	 */
	public function __construct(
		private readonly ContainerInterface $container,
	) {
	}//end __construct()

	/**
	 * Write the secrets over the credential.
	 *
	 * @param string                $credentialId The broker credential id.
	 * @param array<string, string> $secrets      Event => shared secret.
	 *
	 * @return bool True when the broker took the write.
	 *
	 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-tempo-worklogs-arrive-by-webhook-req-jts-016
	 */
	public function write(string $credentialId, #[SensitiveParameter] array $secrets): bool {
		if (trim($credentialId) === '' || class_exists(self::REQUEST_CLASS) === false) {
			return false;
		}

		$requestClass = self::REQUEST_CLASS;
		try {
			$this->container->get(BrokeredCallService::BROKER_CLASS)->rewriteInjectable(
				new $requestClass($credentialId, BrokeredCallServiceInterface::APP_ID),
				json_encode((object) $secrets, JSON_THROW_ON_ERROR)
			);
		} catch (Throwable) {
			return false;
		}

		return true;
	}//end write()
}//end class
