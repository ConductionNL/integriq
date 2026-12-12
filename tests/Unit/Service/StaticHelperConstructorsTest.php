<?php

/**
 * The static helper and constants classes cannot be instantiated from outside.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git-id>
 *
 * @link https://conduction.nl
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service;

use OCA\Integriq\Service\Sms\PhoneNumberValidator;
use OCA\Integriq\Service\StufZkn\StufZknNamespaces;
use OCA\Integriq\Service\SystemWrite;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

/**
 * Each class keeps a private, side-effect-free constructor.
 */
#[CoversClass(PhoneNumberValidator::class)]
#[CoversClass(StufZknNamespaces::class)]
#[CoversClass(SystemWrite::class)]
final class StaticHelperConstructorsTest extends TestCase {

	/**
	 * The classes.
	 *
	 * @return array<string, array{class-string}>
	 */
	public static function classes(): array {
		return [
			'PhoneNumberValidator' => [PhoneNumberValidator::class],
			'StufZknNamespaces'    => [StufZknNamespaces::class],
			'SystemWrite'          => [SystemWrite::class],
		];
	}//end classes()

	/**
	 * The constructor is private and, run anyway, builds an instance without failing.
	 *
	 * @param class-string $class The class.
	 *
	 * @return void
	 */
	#[DataProvider('classes')]
	public function testTheConstructorIsPrivateAndInert(string $class): void {
		$reflection = new ReflectionClass($class);
		$constructor = $reflection->getConstructor();

		$this->assertNotNull($constructor);
		$this->assertTrue($constructor->isPrivate());
		$this->assertFalse($reflection->isInstantiable());

		$instance = $reflection->newInstanceWithoutConstructor();
		$constructor->invoke($instance);
		$this->assertInstanceOf($class, $instance);
	}//end testTheConstructorIsPrivateAndInert()
}//end class
