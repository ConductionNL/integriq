<?php

/**
 * Integriq EBoekhoudenSourceFactory.
 *
 * Builds an e-Boekhouden accounting source for one administration from the
 * inject-only API-token credential an administrator registered in the
 * OpenRegister credential broker.
 *
 * @category Service
 * @package  OCA\Integriq\Service\Adapter\Saas\Accounting\EBoekhouden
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

namespace OCA\Integriq\Service\Adapter\Saas\Accounting\EBoekhouden;

use OCA\Integriq\Service\Adapter\Saas\Accounting\AccountingSourceException;
use OCA\Integriq\Service\BrokeredCallService;
use OCA\Integriq\Service\BrokeredCallServiceInterface;
use Psr\Container\ContainerInterface;
use Throwable;

/**
 * Resolves the API token through the broker; the token never lives in a source field (REQ-ACS-004).
 *
 * @spec openspec/changes/accounting-source-eboekhouden/specs/accounting-source/spec.md#requirement-credentials-stay-in-the-credential-store-req-acs-004
 */
class EBoekhoudenSourceFactory {

	/**
	 * Constructor.
	 *
	 * @param ContainerInterface   $container Resolves the OpenRegister broker when it is installed.
	 * @param EBoekhoudenTransport $transport The HTTP seam.
	 */
	public function __construct(
		private readonly ContainerInterface $container,
		private readonly EBoekhoudenTransport $transport,
	) {
	}//end __construct()

	/**
	 * Build the source for one administration.
	 *
	 * @param string $credentialId   The inject-only credential holding the API token.
	 * @param string $administration A stable name for the administration, used in sourceRef.
	 * @param string $baseUrl        The API root, normally the source template's `location`.
	 *
	 * @return EBoekhoudenSource
	 *
	 * @throws AccountingSourceException When the credential is missing, unreadable or host-locked.
	 *
	 * @spec openspec/changes/accounting-source-eboekhouden/specs/accounting-source/spec.md#requirement-credentials-stay-in-the-credential-store-req-acs-004
	 */
	public function create(string $credentialId, string $administration, string $baseUrl=EBoekhoudenClient::BASE_URL): EBoekhoudenSource {
		if (trim($credentialId) === '') {
			throw new AccountingSourceException(reason: 'login-failed', message: 'The e-Boekhouden source names no API-token credential.');
		}

		try {
			$broker = $this->container->get(BrokeredCallService::BROKER_CLASS);
			$token  = $broker->resolveInjectable($credentialId, BrokeredCallServiceInterface::APP_ID);
		} catch (Throwable $exception) {
			throw new AccountingSourceException(
				reason: 'login-failed',
				message: 'The e-Boekhouden API-token credential could not be read ('.$exception::class.').'
			);
		}

		if (is_string($token) === false || trim($token) === '') {
			throw new AccountingSourceException(
				reason: 'login-failed',
				message: 'The e-Boekhouden API token must be an inject-only credential holding the token.'
			);
		}

		$client = new EBoekhoudenClient(transport: $this->transport, apiToken: trim($token), baseUrl: rtrim($baseUrl, '/'));

		return new EBoekhoudenSource(client: $client, administration: $administration);
	}//end create()
}//end class
