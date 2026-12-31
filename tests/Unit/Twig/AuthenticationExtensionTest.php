<?php

/**
 * The Twig extension that exposes the authentication helper functions.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Twig
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @link https://www.conduction.nl
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Twig;

use OCA\Integriq\Twig\AuthenticationExtension;
use OCA\Integriq\Twig\AuthenticationRuntime;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * Tests for AuthenticationExtension.
 */
#[CoversClass(AuthenticationExtension::class)]
class AuthenticationExtensionTest extends TestCase {

	/**
	 * The four token functions are registered and each points at the runtime.
	 *
	 * @return void
	 */
	public function testTheTokenFunctionsAreRegisteredOnTheRuntime(): void {
		$functions = [];
		foreach ((new AuthenticationExtension())->getFunctions() as $function) {
			$functions[$function->getName()] = $function->getCallable();
		}

		$this->assertSame(['oauthToken', 'decosToken', 'jwtToken', 'signedJwtExchangeToken'], array_keys($functions));
		foreach ($functions as $name => $callable) {
			$this->assertSame([AuthenticationRuntime::class, $name], $callable);
		}

	}//end testTheTokenFunctionsAreRegisteredOnTheRuntime()

	/**
	 * The function names are those of the registered functions, in order.
	 *
	 * @return void
	 */
	public function testTheFunctionNamesAreThoseOfTheRegisteredFunctions(): void {
		$this->assertSame(
			['oauthToken', 'decosToken', 'jwtToken', 'signedJwtExchangeToken'],
			(new AuthenticationExtension())->getFunctionNames()
		);

	}//end testTheFunctionNamesAreThoseOfTheRegisteredFunctions()
}//end class
