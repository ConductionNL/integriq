<?php

/**
 * Integriq KissServiceFactory.
 *
 * Builds KissSyncService with the transports extension apps contributed.
 *
 * @category Service
 * @package  OCA\Integriq\Service
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * @version GIT: <git_id>
 *
 * @link https://conduction.nl
 *
 * @spec openspec/specs/fsc-connectivity/spec.md#scenario-the-interface-is-the-single-seam-for-adding-a-compatible-alternative-transport
 */

declare(strict_types=1);

namespace OCA\Integriq\Service;

use OCA\Integriq\Service\Extension\ConnectorExtensionCollector;
use OCA\Integriq\Service\Extension\ExtensionProviders;
use OCA\Integriq\Service\Kiss\CallEventLog;
use OCA\Integriq\Service\Kiss\KlantinteractiesClient;
use OCA\Integriq\Service\Kiss\LogKlantinteractiesProvider;
use OCA\Integriq\Service\Security\RawSourceResolver;
use OCA\OpenRegister\Service\ObjectService as ORObjectService;
use OCP\IL10N;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;

/**
 * Builds KissSyncService from the app container.
 *
 * @spec openspec/specs/fsc-connectivity/spec.md#scenario-the-interface-is-the-single-seam-for-adding-a-compatible-alternative-transport
 */
final class KissServiceFactory {

	/**
	 * Build the service.
	 *
	 * @param ContainerInterface $container The app container.
	 *
	 * @return KissSyncService
	 *
	 * @spec openspec/specs/fsc-connectivity/spec.md#scenario-the-interface-is-the-single-seam-for-adding-a-compatible-alternative-transport
	 */
	public function __invoke(ContainerInterface $container): KissSyncService {
		$collector = $container->get(ConnectorExtensionCollector::class);
		$merger    = new ExtensionProviders(extensions: $collector, seam: ConnectorExtensionCollector::SEAM_KLANTINTERACTIES);

		return new KissSyncService(
			objectService: $container->get(ORObjectService::class),
			logProvider: $container->get(LogKlantinteractiesProvider::class),
			restProvider: $container->get(KlantinteractiesClient::class),
			l: $container->get(IL10N::class),
			logger: $container->get(LoggerInterface::class),
			rawSourceResolver: $container->get(RawSourceResolver::class),
			callEvents: $container->get(CallEventLog::class),
			providers: $merger->merge(providers: [])
		);
	}//end __invoke()
}//end class
