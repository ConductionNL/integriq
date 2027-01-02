<?php

/**
 * Integriq ConnectorExtensionServicesTest.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service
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
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service;

use OCA\Integriq\Service\ConnectorExtensionServices;
use OCA\Integriq\Service\FscCallService;
use OCA\Integriq\Service\IwmoIjwSyncService;
use OCA\Integriq\Service\KissSyncService;
use OCP\AppFramework\Bootstrap\IRegistrationContext;
use PHPUnit\Framework\TestCase;

/**
 * The connector services that take extension transports are registered by their class.
 */
class ConnectorExtensionServicesTest extends TestCase {

	/**
	 * @spec openspec/specs/fsc-connectivity/spec.md#scenario-the-interface-is-the-single-seam-for-adding-a-compatible-alternative-transport
	 *
	 * @return void
	 */
	public function testTheThreeConnectorServicesAreRegisteredWithAFactory(): void {
		$registered = [];
		$context    = $this->createMock(IRegistrationContext::class);
		$context->method('registerService')->willReturnCallback(
			static function (string $name, callable $factory) use (&$registered): void {
				$registered[$name] = $factory;
			}
		);

		(new ConnectorExtensionServices())->register(context: $context);

		$this->assertSame(
			[FscCallService::class, KissSyncService::class, IwmoIjwSyncService::class],
			array_keys($registered)
		);
	}//end testTheThreeConnectorServicesAreRegisteredWithAFactory()
}//end class
