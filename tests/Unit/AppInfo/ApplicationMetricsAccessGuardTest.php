<?php

/**
 * The metrics delegate is built with OpenRegister's access guard.
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\AppInfo
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://www.Integriq.nl
 *
 * @spec openspec/specs/prometheus-metrics/spec.md
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\AppInfo;

use OCA\Integriq\AppInfo\Application;
use OCA\OpenRegister\AppHost\Observability\MetricsAccessGuard;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use ReflectionClass;

if (class_exists(MetricsAccessGuard::class) === false) {
	require_once __DIR__ . '/../../stubs/OCA/OpenRegister/AppHost/Observability/MetricsAccessGuard.php';
}

/**
 * GenericMetricsController answers 403 to everyone, the administrator included,
 * when it is built without a guard. The delegate integriq builds must carry
 * OpenRegister's own guard.
 */
class ApplicationMetricsAccessGuardTest extends TestCase {
	/**
	 * The guard handed to the delegate is the one OpenRegister's container holds.
	 *
	 * @return void
	 */
	public function testTheDelegateGetsOpenRegistersOwnGuard(): void {
		// OpenRegister's guard takes four services and the test stub takes none,
		// so build it without its constructor: only its identity is asserted.
		$guard     = (new ReflectionClass(objectOrClass: MetricsAccessGuard::class))->newInstanceWithoutConstructor();
		$container = $this->createMock(originalClassName: ContainerInterface::class);
		$container->expects($this->once())
			->method('get')
			->with(MetricsAccessGuard::class)
			->willReturn($guard);

		$method = (new ReflectionClass(objectOrClass: Application::class))->getMethod(name: 'metricsAccessGuard');

		$this->assertSame(expected: $guard, actual: $method->invoke(null, $container));

	}//end testTheDelegateGetsOpenRegistersOwnGuard()
}//end class
