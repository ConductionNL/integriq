<?php

/**
 * Unit tests: AdaptersRegistrar hands the whole component wiring to the app's registration context.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Adapters
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Adapters;

use OCA\Integriq\Adapters\AdaptersBindings;
use OCA\Integriq\Adapters\AdaptersRegistrar;
use OCP\AppFramework\Bootstrap\IRegistrationContext;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

/**
 * The registrar registers exactly what AdaptersBindings registers, on the context it is given.
 */
#[CoversClass(AdaptersRegistrar::class)]
#[UsesClass(AdaptersBindings::class)]
class AdaptersRegistrarTest extends TestCase {

	/**
	 * Record the aliases and service names registered on a fresh context.
	 *
	 * @param callable $register Receives the context and registers on it.
	 *
	 * @return array{aliases: array<string, string>, services: string[]}
	 */
	private function recorded(callable $register): array {
		$recorded = ['aliases' => [], 'services' => []];
		$context  = $this->createMock(IRegistrationContext::class);
		$context->method('registerServiceAlias')->willReturnCallback(
			function (string $alias, string $target) use (&$recorded): void {
				$recorded['aliases'][$alias] = $target;
			}
		);
		$context->method('registerService')->willReturnCallback(
			function (string $name, callable $factory) use (&$recorded): void {
				$recorded['services'][] = $name;
			}
		);

		$register($context);

		return $recorded;
	}//end recorded()

	/**
	 * Registering through the registrar gives the same aliases and services as the bindings alone, and not nothing.
	 *
	 * @return void
	 */
	public function testTheRegistrarRegistersTheBindingsOnTheGivenContext(): void {
		$direct    = $this->recorded(register: static fn (IRegistrationContext $context) => (new AdaptersBindings())->register(context: $context));
		$forwarded = $this->recorded(register: static fn (IRegistrationContext $context) => (new AdaptersRegistrar())->register(context: $context));

		$this->assertNotEmpty(actual: $forwarded['aliases']);
		$this->assertNotEmpty(actual: $forwarded['services']);
		$this->assertSame(expected: $direct, actual: $forwarded);
	}//end testTheRegistrarRegistersTheBindingsOnTheGivenContext()
}//end class
