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
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;

#[CoversClass(\OCA\Integriq\Service\OpenRegisterScope::class)]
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
	/**
	 * Without the alias for the contract, the concrete class from the container is the runner.
	 *
	 * @return void
	 */
	public function testWithoutTheContractAliasTheConcreteClassIsTheRunner(): void {
		$scope     = $this->createMock(SystemOperationContextInterface::class);
		$container = $this->createMock(ContainerInterface::class);
		$container->method('get')->willReturnCallback(
			static function (string $id) use ($scope): object {
				if ($id === SystemWrite::CONTRACT) {
					throw new class('no alias') extends \RuntimeException implements \Psr\Container\NotFoundExceptionInterface {
					};
				}

				self::assertSame('OCA\\OpenRegister\\Service\\SystemOperationContext', $id);
				return $scope;
			}
		);

		$this->assertSame([$scope, 'run'], (new OpenRegisterScope(container: $container))->runner());
	}//end testWithoutTheContractAliasTheConcreteClassIsTheRunner()

	/**
	 * When neither the contract nor the class resolves, only the pre-contract class is left.
	 *
	 * @return void
	 */
	public function testWhenNothingResolvesThePreContractClassIsLeft(): void {
		$container = $this->createMock(ContainerInterface::class);
		$container->method('get')->willThrowException(
			new class('nothing') extends \RuntimeException implements \Psr\Container\ContainerExceptionInterface {
			}
		);

		$this->assertSame([SystemWrite::CONTEXT, 'run'], (new OpenRegisterScope(container: $container))->runner());
	}//end testWhenNothingResolvesThePreContractClassIsLeft()
}//end class
