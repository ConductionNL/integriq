<?php

/**
 * Integriq ConnectorExtensionServices.
 *
 * Registers the connector services that take the transports extension apps contribute.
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

use OCA\Integriq\Service\Fsc\FscServiceFactory;
use OCA\Integriq\Service\IwmoIjw\IwmoIjwServiceFactory;
use OCA\Integriq\Service\Kiss\KissServiceFactory;
use OCP\AppFramework\Bootstrap\IRegistrationContext;

/**
 * Builds FscCallService, KissSyncService and IwmoIjwSyncService with their own transports
 * followed by those an extension app contributed through the collect event.
 *
 * @spec openspec/specs/fsc-connectivity/spec.md#scenario-the-interface-is-the-single-seam-for-adding-a-compatible-alternative-transport
 */
final class ConnectorExtensionServices {

	/**
	 * Register the three services.
	 *
	 * @param IRegistrationContext $context The registration context.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/fsc-connectivity/spec.md#scenario-the-interface-is-the-single-seam-for-adding-a-compatible-alternative-transport
	 */
	public function register(IRegistrationContext $context): void {
		$context->registerService(FscCallService::class, new FscServiceFactory());
		$context->registerService(KissSyncService::class, new KissServiceFactory());
		$context->registerService(IwmoIjwSyncService::class, new IwmoIjwServiceFactory());
	}//end register()
}//end class
