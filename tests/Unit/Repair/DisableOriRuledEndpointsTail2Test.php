<?php

/**
 * Tail coverage tests for DisableOriRuledEndpoints.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Repair
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Repair;

use OCA\Integriq\Repair\DisableOriRuledEndpoints;
use OCA\OpenRegister\Service\ObjectService;
use OCP\IAppConfig;
use OCP\Migration\IOutput;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use stdClass;

/**
 * Covers the step name and a bare findAll list holding non-entity rows.
 */
#[CoversClass(\OCA\Integriq\Repair\DisableOriRuledEndpoints::class)]
final class DisableOriRuledEndpointsTail2Test extends TestCase {

	/**
	 * The repair step names what it does.
	 *
	 * @return void
	 */
	public function testName(): void {
		$repair = new DisableOriRuledEndpoints(
			container: $this->createMock(ContainerInterface::class),
			appConfig: $this->createMock(IAppConfig::class)
		);

		$this->assertSame('Switch off the ORI parity endpoints decidiq publishes by rule', $repair->getName());
	}//end testName()

	/**
	 * Rows that are not entities are skipped: nothing is saved, and the step still completes.
	 *
	 * @return void
	 */
	public function testNonEntityRowsAreSkipped(): void {
		$objects = $this->createMock(ObjectService::class);
		$objects->method('findAll')->willReturn(['not-an-entity', new stdClass()]);
		$objects->expects($this->never())->method('saveObject');
		$container = $this->createMock(ContainerInterface::class);
		$container->method('get')->willReturn($objects);

		$appConfig = $this->createMock(IAppConfig::class);
		$appConfig->method('getValueBool')->willReturn(false);
		$appConfig->expects($this->once())->method('setValueBool')->with('integriq', DisableOriRuledEndpoints::MARKER_KEY, true);

		$output = $this->createMock(IOutput::class);
		$output->expects($this->once())->method('info')->with('Integriq: switched off 0 ruled ORI parity endpoint(s).');

		(new DisableOriRuledEndpoints(container: $container, appConfig: $appConfig))->run($output);
	}//end testNonEntityRowsAreSkipped()
}//end class
