<?php

/**
 * Unit tests for AuthBindings.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Auth
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Auth;

use OCA\Integriq\Auth\AuthBindings;
use OCA\Integriq\Auth\Idp\GovernmentIdpAdapterInterface;
use OCA\Integriq\Auth\Idp\IdpLoginServiceInterface;
use OCA\Integriq\Auth\Idp\LogGovernmentIdpAdapter;
use OCP\AppFramework\Bootstrap\IRegistrationContext;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;

/**
 * The auth contracts are aliased, and the government IdP seam resolves to the refusing adapter.
 */
#[CoversClass(AuthBindings::class)]
class AuthBindingsTest extends TestCase {

	/**
	 * Every alias is registered and the IdP factory builds the log adapter.
	 *
	 * @return void
	 */
	public function testTheGovernmentIdpSeamIsTheLogAdapter(): void {
		$aliases = [];
		$factories = [];
		$context = $this->createMock(IRegistrationContext::class);
		$context->method('registerServiceAlias')->willReturnCallback(
			static function (string $alias, string $target) use (&$aliases): void {
				$aliases[$alias] = $target;
			}
		);
		$context->method('registerService')->willReturnCallback(
			static function (string $name, callable $factory) use (&$factories): void {
				$factories[$name] = $factory;
			}
		);

		(new AuthBindings())->register($context);

		$this->assertArrayHasKey(IdpLoginServiceInterface::class, $aliases);
		$this->assertSame([GovernmentIdpAdapterInterface::class], array_keys($factories));

		$container = $this->createMock(ContainerInterface::class);
		$container->expects($this->once())->method('get')->with('Psr\Log\LoggerInterface')
			->willReturn($this->createMock(LoggerInterface::class));
		$this->assertInstanceOf(LogGovernmentIdpAdapter::class, $factories[GovernmentIdpAdapterInterface::class]($container));

	}//end testTheGovernmentIdpSeamIsTheLogAdapter()

}//end class
