<?php

/**
 * OpenRegisterScope finds the scope SystemWrite runs a declared system write through.
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 *
 * @category  Test
 * @package   OCA\Integriq\Tests\Unit\Service
 * @author    Conduction Development Team <dev@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 * @link      https://Integriq.app
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service;

use OCA\Integriq\Service\OpenRegisterScope;
use OCA\Integriq\Service\SystemWrite;
use OCA\OpenRegister\Kernel\Contracts\SystemOperationContextInterface;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;

/**
 * @covers \OCA\Integriq\Service\OpenRegisterScope
 */
class OpenRegisterScopeTest extends TestCase {

	/**
	 * Without a container only the pre-contract static class can answer (the stub here).
	 *
	 * @return void
	 */
	public function testWithoutAContainerThePreContractClassRuns(): void {
		$this->assertSame([SystemWrite::CONTEXT, 'run'], (new OpenRegisterScope())->runner());
	}//end testWithoutAContainerThePreContractClassRuns()

	/**
	 * With the contract in the container, its run() is the runner.
	 *
	 * @return void
	 */
	public function testTheContractFromTheContainerIsTheRunner(): void {
		$scope     = $this->createMock(SystemOperationContextInterface::class);
		$container = $this->createMock(ContainerInterface::class);
		$container->method('get')->willReturn($scope);

		$this->assertSame([$scope, 'run'], (new OpenRegisterScope(container: $container))->runner());
	}//end testTheContractFromTheContainerIsTheRunner()
}//end class
