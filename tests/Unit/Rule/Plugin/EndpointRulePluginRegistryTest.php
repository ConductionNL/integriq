<?php

/**
 * Unit tests for the endpoint rule plugin registry: ids, lookup and the collect event.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Rule\Plugin
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @spec openspec/specs/rule-pipeline/spec.md#requirement-a-custom-rule-runs-a-registered-plug-in-req-gtp-002
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Rule\Plugin;

use OCA\Integriq\Rule\Plugin\EndpointRulePluginInterface;
use OCA\Integriq\Rule\Plugin\EndpointRulePluginRegistry;
use OCA\Integriq\Rule\Plugin\RegisterEndpointRulePluginsEvent;
use OCP\AppFramework\Http\JSONResponse;
use OCP\EventDispatcher\IEventDispatcher;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * Ids are trimmed and listed sorted, a lookup trims too, and the collect event is dispatched once.
 */
#[CoversClass(EndpointRulePluginRegistry::class)]
final class EndpointRulePluginRegistryTest extends TestCase {
	/**
	 * A plugin with the given id.
	 *
	 * @param string $id The plugin id.
	 *
	 * @return EndpointRulePluginInterface
	 */
	private function plugin(string $id): EndpointRulePluginInterface {
		return new class($id) implements EndpointRulePluginInterface {
			/**
			 * @param string $id The plugin id.
			 */
			public function __construct(private readonly string $id) {
			}

			/**
			 * @return string
			 */
			public function pluginId(): string {
				return $this->id;
			}

			/**
			 * @return array<string, mixed>|JSONResponse
			 */
			public function process(array $rule, array $data): array|JSONResponse {
				return $data;
			}
		};
	}//end plugin()

	/**
	 * Plugins given to the constructor are found by id, ids come back sorted, and a lookup trims the id.
	 *
	 * @return void
	 */
	public function testConstructorPluginsAreFoundByTrimmedIdAndListedSorted(): void {
		$b        = $this->plugin('b-plugin');
		$a        = $this->plugin(' a-plugin ');
		$registry = new EndpointRulePluginRegistry(plugins: [$b, $a]);

		$this->assertSame(['a-plugin', 'b-plugin'], $registry->ids());
		$this->assertSame($b, $registry->pluginFor('b-plugin'));
		$this->assertSame($a, $registry->pluginFor('  a-plugin'));
		$this->assertNull($registry->pluginFor('missing'));
	}//end testConstructorPluginsAreFoundByTrimmedIdAndListedSorted()

	/**
	 * A nameless plugin is refused, a taken id is refused and the first stays; both answer false.
	 *
	 * @return void
	 */
	public function testRegisterAnswersWhetherThePluginWasKept(): void {
		$first    = $this->plugin('same');
		$registry = new EndpointRulePluginRegistry();

		$this->assertFalse($registry->register($this->plugin('   ')));
		$this->assertTrue($registry->register($first));
		$this->assertFalse($registry->register($this->plugin('same')));
		$this->assertSame($first, $registry->pluginFor('same'));
		$this->assertSame(['same'], $registry->ids());
	}//end testRegisterAnswersWhetherThePluginWasKept()

	/**
	 * The first lookup dispatches the collect event once, and a plugin an app adds in a listener is found.
	 *
	 * @return void
	 */
	public function testTheCollectEventIsDispatchedOnceAndLetsAppsRegister(): void {
		$late       = $this->plugin('late');
		$dispatcher = $this->createMock(IEventDispatcher::class);
		$registry   = new EndpointRulePluginRegistry(dispatcher: $dispatcher);
		$dispatcher->expects($this->once())->method('dispatchTyped')->with(
			$this->callback(
				function (mixed $event) use ($late, $registry): bool {
					$this->assertInstanceOf(RegisterEndpointRulePluginsEvent::class, $event);
					$registry->register($late);

					return true;
				}
			)
		);

		$this->assertSame($late, $registry->pluginFor('late'));
		$this->assertSame(['late'], $registry->ids());
		$this->assertNull($registry->pluginFor('other'));
	}//end testTheCollectEventIsDispatchedOnceAndLetsAppsRegister()
}//end class
