<?php

/**
 * The Db registrar binds each Db contract to the class that implements it.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Db
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2
 *
 * @spec exclude container wiring test, it checks which contract maps to which class
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Db;

use OCA\Integriq\Db\DbRegistrar;
use OCA\Integriq\Db\OptOutLogMapper;
use OCA\Integriq\Db\OptOutLogMapperInterface;
use OCA\Integriq\Db\OptOutMapper;
use OCA\Integriq\Db\OptOutMapperInterface;
use OCA\Integriq\Db\UnsubscribeShortLinkMapper;
use OCA\Integriq\Db\UnsubscribeShortLinkMapperInterface;
use OCP\AppFramework\Bootstrap\IRegistrationContext;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * The service aliases the registrar puts on the registration context.
 */
#[CoversClass(DbRegistrar::class)]
final class DbRegistrarTest extends TestCase {

	// phpcs:disable PEAR.Commenting.FunctionComment.Missing -- arrange/act/assert PHPUnit conventions.

	public function testEachContractIsAliasedToItsImplementation(): void {
		$aliases = [];
		$context = $this->createMock(type: IRegistrationContext::class);
		$context->method('registerServiceAlias')->willReturnCallback(
			function (string $alias, string $target) use (&$aliases): IRegistrationContext {
				$aliases[$alias] = $target;
				return $this->createStub(type: IRegistrationContext::class);
			}
		);

		(new DbRegistrar())->register(context: $context);

		$this->assertSame(
			expected: [
				OptOutMapperInterface::class => OptOutMapper::class,
				OptOutLogMapperInterface::class => OptOutLogMapper::class,
				UnsubscribeShortLinkMapperInterface::class => UnsubscribeShortLinkMapper::class,
			],
			actual: $aliases
		);
	}//end testEachContractIsAliasedToItsImplementation()

	public function testEveryImplementationImplementsItsContract(): void {
		$this->assertInstanceOf(
			expected: OptOutMapperInterface::class,
			actual: (new \ReflectionClass(objectOrClass: OptOutMapper::class))->newInstanceWithoutConstructor()
		);
		$this->assertInstanceOf(
			expected: OptOutLogMapperInterface::class,
			actual: (new \ReflectionClass(objectOrClass: OptOutLogMapper::class))->newInstanceWithoutConstructor()
		);
		$this->assertInstanceOf(
			expected: UnsubscribeShortLinkMapperInterface::class,
			actual: (new \ReflectionClass(objectOrClass: UnsubscribeShortLinkMapper::class))->newInstanceWithoutConstructor()
		);
	}//end testEveryImplementationImplementsItsContract()
}//end class
