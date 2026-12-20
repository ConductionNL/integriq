<?php

/**
 * Unit tests for the per-area registrars and FlowBindings: every service alias points at a class that implements it.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\AppInfo
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\AppInfo;

use OCA\Integriq\Adapters\AdaptersRegistrar;
use OCA\Integriq\Auth\AuthRegistrar;
use OCA\Integriq\Bridge\BridgeRegistrar;
use OCA\Integriq\Broker\BrokerRegistrar;
use OCA\Integriq\Connectors\ConnectorsRegistrar;
use OCA\Integriq\Db\DbRegistrar;
use OCA\Integriq\Expression\ExpressionRegistrar;
use OCA\Integriq\AppInfo\McpRegistrar;
use OCA\Integriq\Flow\FlowBindings;
use OCA\Integriq\Flow\FlowRegistrar;
use OCA\Integriq\Gateway\GatewayRegistrar;
use OCA\Integriq\Intake\IntakeRegistrar;
use OCA\Integriq\Outbound\OutboundRegistrar;
use OCA\Integriq\Sections\SectionsRegistrar;
use OCA\Integriq\Settings\SettingsRegistrar;
use OCA\Integriq\SetupCheck\SetupCheckRegistrar;
use OCA\Integriq\Sources\SourcesRegistrar;
use OCP\AppFramework\Bootstrap\IRegistrationContext;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\SetupCheck\ISetupCheck;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A binding that names a class not implementing its contract only fails when
 * the container first resolves it, at runtime; this pins every alias here.
 */
class AreaRegistrarsTest extends TestCase {

	/**
	 * The registrars under test.
	 *
	 * @return array<string,array{class-string}>
	 */
	public static function registrars(): array {
		$classes = [
			AdaptersRegistrar::class,
			AuthRegistrar::class,
			BridgeRegistrar::class,
			BrokerRegistrar::class,
			ConnectorsRegistrar::class,
			DbRegistrar::class,
			ExpressionRegistrar::class,
			FlowBindings::class,
			FlowRegistrar::class,
			GatewayRegistrar::class,
			IntakeRegistrar::class,
			OutboundRegistrar::class,
			SectionsRegistrar::class,
			SettingsRegistrar::class,
			SetupCheckRegistrar::class,
			SourcesRegistrar::class,
		];
		$cases = [];
		foreach ($classes as $class) {
			$cases[substr((string)strrchr($class, '\\'), 1)] = [$class];
		}

		return $cases;

	}//end registrars()

	/**
	 * Run a registrar against a recording context.
	 *
	 * @param class-string $registrar The registrar class.
	 *
	 * @return array{aliases: list<array{string,string}>, classes: list<string>, checks: list<string>}
	 */
	private function record(string $registrar): array {
		$aliases = [];
		$classes = [];
		$checks = [];
		$context = $this->createMock(IRegistrationContext::class);
		$context->method('registerServiceAlias')->willReturnCallback(
			static function (string $alias, string $target) use (&$aliases): void {
				$aliases[] = [$alias, $target];
			}
		);
		$context->method('registerService')->willReturnCallback(
			static function (string $name) use (&$classes): void {
				$classes[] = $name;
			}
		);
		$context->method('registerSetupCheck')->willReturnCallback(
			static function (string $class) use (&$checks): void {
				$checks[] = $class;
			}
		);
		foreach (['registerEventListener', 'registerMiddleware', 'registerDashboardWidget', 'registerNotifierService', 'registerSearchProvider'] as $method) {
			$context->method($method)->willReturnCallback(
				static function (string ...$args) use (&$classes): void {
					foreach ($args as $arg) {
						if (str_contains($arg, '\\') === true) {
							$classes[] = $arg;
						}
					}
				}
			);
		}

		(new $registrar())->register(context: $context);
		return ['aliases' => $aliases, 'classes' => $classes, 'checks' => $checks];

	}//end record()

	#[DataProvider('registrars')]
	public function testEveryAliasTargetImplementsItsContract(string $registrar): void {
		$recorded = $this->record($registrar);
		$this->assertNotSame([], array_merge($recorded['aliases'], $recorded['classes'], $recorded['checks']), $registrar . ' registers nothing');
		foreach ($recorded['checks'] as $check) {
			$this->assertTrue(is_a($check, ISetupCheck::class, true), $check . ' is not a setup check');
		}

		foreach ($recorded['aliases'] as [$alias, $target]) {
			$this->assertTrue(interface_exists($alias) || class_exists($alias), $alias . ' does not exist');
			$this->assertTrue(class_exists($target), $target . ' does not exist');
			$this->assertTrue(is_a($target, $alias, true), $target . ' does not implement ' . $alias);
		}

		foreach ($recorded['classes'] as $class) {
			$this->assertTrue(class_exists($class) || interface_exists($class), $class . ' does not exist');
		}

	}//end testEveryAliasTargetImplementsItsContract()

	#[DataProvider('registrars')]
	public function testNoContractIsBoundTwice(string $registrar): void {
		$contracts = array_column($this->record($registrar)['aliases'], 0);
		$this->assertSame(array_values(array_unique($contracts)), $contracts);

	}//end testNoContractIsBoundTwice()

	public function testTheMcpScannableServicesAreRegisteredUnderTheAppKey(): void {
		$names = [];
		$context = $this->createMock(IRegistrationContext::class);
		$context->expects($this->once())->method('registerService')->willReturnCallback(
			static function (string $name, \Closure $factory) use (&$names): void {
				$names[] = $name;
			}
		);
		(new McpRegistrar())->register(context: $context);
		$this->assertSame(['OCA\\OpenRegister\\Mcp\\IMcpScannableServices::integriq'], $names);

	}//end testTheMcpScannableServicesAreRegisteredUnderTheAppKey()

	public function testTheFlowRegistrarDelegatesItsListeners(): void {
		$dispatcher = $this->createMock(IEventDispatcher::class);
		$dispatcher->expects($this->once())->method('addServiceListener');
		(new FlowRegistrar())->registerListeners($dispatcher);

	}//end testTheFlowRegistrarDelegatesItsListeners()

	public function testFlowNodesListenToTheRegisterEvent(): void {
		$dispatcher = $this->createMock(IEventDispatcher::class);
		$dispatcher->expects($this->once())->method('addServiceListener')->with(
			'OCA\OpenRegister\Service\Flow\RegisterFlowNodesEvent',
			'OCA\Integriq\Flow\FlowNodeListener'
		);
		(new FlowBindings())->registerListeners($dispatcher);
		$this->assertTrue(class_exists('OCA\Integriq\Flow\FlowNodeListener'));

	}//end testFlowNodesListenToTheRegisterEvent()
}//end class
