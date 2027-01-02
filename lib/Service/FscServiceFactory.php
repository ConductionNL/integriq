<?php

/**
 * Integriq FscServiceFactory.
 *
 * Builds FscCallService with the transports extension apps contributed.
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
use OCA\Integriq\Service\Fsc\FscDirectoryClient;
use OCA\Integriq\Service\Fsc\LogFscConnectivityProvider;
use OCA\Integriq\Service\Security\RawSourceResolver;
use OCA\OpenRegister\Service\ObjectService as ORObjectService;
use Psr\Container\ContainerInterface;

/**
 * Builds FscCallService from the app container.
 *
 * @spec openspec/specs/fsc-connectivity/spec.md#scenario-the-interface-is-the-single-seam-for-adding-a-compatible-alternative-transport
 */
final class FscServiceFactory {

	/**
	 * Build the service.
	 *
	 * @param ContainerInterface $container The app container.
	 *
	 * @return FscCallService
	 *
	 * @spec openspec/specs/fsc-connectivity/spec.md#scenario-the-interface-is-the-single-seam-for-adding-a-compatible-alternative-transport
	 */
	public function __invoke(ContainerInterface $container): FscCallService {
		$collector = $container->get(ConnectorExtensionCollector::class);
		$merger    = new ExtensionProviders(extensions: $collector, seam: ConnectorExtensionCollector::SEAM_FSC);

		return new FscCallService(
			objectService: $container->get(ORObjectService::class),
			logProvider: $container->get(LogFscConnectivityProvider::class),
			restProvider: $container->get(FscDirectoryClient::class),
			rawSourceResolver: $container->get(RawSourceResolver::class),
			providers: $merger->merge(providers: [])
		);
	}//end __invoke()
}//end class
