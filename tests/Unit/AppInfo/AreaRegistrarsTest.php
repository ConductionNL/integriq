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

	/**
	 * The curated agent tools are found by OpenRegister's scanner, never
	 * registered as a tool provider: the scannable alias resolves to
	 * IntegriqScannableServices naming IntegriqAgentTools, and no registrar,
	 * nor any registration string in lib/, binds an IMcpToolProvider alias.
	 *
	 * @spec openspec/specs/openconnector-mcp-tool-surface/spec.md#scenario-curated-action-tools-are-discovered-not-registered-as-a-provider
	 *
	 * @return void
	 */
	public function testTheAgentToolsAreDiscoveredNotRegisteredAsAProvider(): void {
		$factories = [];
		$context = $this->createMock(IRegistrationContext::class);
		$context->method('registerService')->willReturnCallback(
			static function (string $name, \Closure $factory) use (&$factories): void {
				$factories[$name] = $factory;
			}
		);
		(new McpRegistrar())->register(context: $context);

		$container = $this->createMock(\Psr\Container\ContainerInterface::class);
		$container->method('get')->willReturnCallback(
			static fn (string $id) => ($id === \OCA\Integriq\Mcp\IntegriqScannableServices::class) ? new \OCA\Integriq\Mcp\IntegriqScannableServices() : null
		);
		$resolved = $factories['OCA\\OpenRegister\\Mcp\\IMcpScannableServices::integriq']($container);
		$this->assertInstanceOf(\OCA\Integriq\Mcp\IntegriqScannableServices::class, $resolved);
		$this->assertSame([\OCA\Integriq\Mcp\IntegriqAgentTools::class], $resolved->getScannableServiceClasses());

		foreach (self::registrars() as [$registrar]) {
			$recorded = $this->record($registrar);
			foreach (array_merge(array_column($recorded['aliases'], 0), $recorded['classes']) as $name) {
				$this->assertStringNotContainsString('IMcpToolProvider', $name, $registrar);
			}
		}

		$root = dirname(__DIR__, 3) . '/lib';
		$files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS));
		foreach ($files as $file) {
			if ($file->getExtension() !== 'php') {
				continue;
			}

			$this->assertDoesNotMatchRegularExpression(
				'/IMcpToolProvider::integriq[\'"]/',
				(string)file_get_contents($file->getPathname()),
				$file->getPathname() . ' binds a tool-provider alias'
			);
		}

	}//end testTheAgentToolsAreDiscoveredNotRegisteredAsAProvider()

	public function testTheFlowRegistrarDelegatesItsListeners(): void {
		$dispatcher = $this->createMock(IEventDispatcher::class);
		$dispatcher->expects($this->exactly(2))->method('addServiceListener');
		(new FlowRegistrar())->registerListeners($dispatcher);

	}//end testTheFlowRegistrarDelegatesItsListeners()

	public function testFlowNodesListenToTheRegisterEvent(): void {
		$dispatcher = $this->createMock(IEventDispatcher::class);
		$registered = [];
		$dispatcher->expects($this->exactly(2))->method('addServiceListener')->willReturnCallback(
			static function (string $event, string $listener) use (&$registered): void {
				$registered[$event] = $listener;
			}
		);
		(new FlowBindings())->registerListeners($dispatcher);
		$this->assertSame(
			[
				'OCA\OpenRegister\Service\Flow\RegisterFlowNodesEvent' => 'OCA\Integriq\Flow\FlowNodeListener',
				'OCA\OpenRegister\Service\Flow\RegisterFlowEntityReadersEvent' => 'OCA\Integriq\Flow\FlowEntityReaderListener',
			],
			$registered
		);
		foreach ($registered as $listener) {
			$this->assertTrue(class_exists($listener));
		}

	}//end testFlowNodesListenToTheRegisterEvent()
}//end class
