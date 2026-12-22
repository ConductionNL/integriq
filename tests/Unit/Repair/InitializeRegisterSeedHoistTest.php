<?php

/**
 * Tests that schema-level seed blocks reach OpenRegister as listed objects.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Repair
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2
 *
 * @spec openspec/specs/repair-and-app-boot/spec.md#requirement-register-descriptor-import-via-or-configurationservice-on-install-upgrade-req-001
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Repair;

use OCA\Integriq\Repair\InitializeRegister;
use OCA\Integriq\Repair\SchemaSeedHoist;
use OCA\OpenRegister\Service\ConfigurationService;
use OCP\IAppConfig;
use OCP\Migration\IOutput;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;

/**
 * OpenRegister seeds only `components.objects`; a schema's `x-openregister-seed` is dropped as unknown.
 *
 * @covers \OCA\Integriq\Repair\SchemaSeedHoist
 * @covers \OCA\Integriq\Repair\InitializeRegister
 */
final class InitializeRegisterSeedHoistTest extends TestCase {
	use RoutesTheImport;


	/**
	 * Load the ConfigurationService stand-in when OpenRegister is absent.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();
		require_once __DIR__ . '/../../stubs/openregister-service-stubs.php';
	}//end setUp()

	/**
	 * Seeds move to components.objects after the objects already listed, and the key is removed.
	 *
	 * @return void
	 */
	public function testSchemaSeedsAreListedAsObjects(): void {
		$listed     = ['@self' => ['register' => 'integriq', 'schema' => 'endpoint', 'slug' => 'ping'], 'name' => 'Ping'];
		$seed       = ['@self' => ['register' => 'integriq', 'schema' => 'api_product', 'slug' => 'p1'], 'endpoints' => ['@ref:endpoint:ping']];
		$descriptor = [
			'components' => [
				'objects' => [$listed],
				'schemas' => [
					'api_product' => ['type' => 'object', 'x-openregister-seed' => [$seed]],
					'endpoint'    => ['type' => 'object'],
				],
			],
		];

		$hoisted = (new SchemaSeedHoist())->hoist(descriptor: $descriptor);

		$this->assertSame(expected: [$listed, $seed], actual: $hoisted['components']['objects']);
		$this->assertArrayNotHasKey(key: 'x-openregister-seed', array: $hoisted['components']['schemas']['api_product']);
		$this->assertSame(expected: ['type' => 'object'], actual: $hoisted['components']['schemas']['endpoint']);
	}//end testSchemaSeedsAreListedAsObjects()

	/**
	 * A seed whose identity a fragment already lists is left out: the listed object wins.
	 *
	 * @return void
	 */
	public function testAnAlreadyListedSeedIsNotListedTwice(): void {
		$listed     = ['@self' => ['register' => 'integriq', 'schema' => 'api_product', 'slug' => 'p1'], 'name' => 'Listed'];
		$descriptor = [
			'components' => [
				'objects' => [$listed],
				'schemas' => [
					'api_product' => [
						'x-openregister-seed' => [
							['@self' => ['register' => 'integriq', 'schema' => 'api_product', 'slug' => 'p1'], 'name' => 'Seed'],
							['@self' => ['register' => 'integriq', 'schema' => 'api_product', 'slug' => 'p2'], 'name' => 'Other'],
							['@self' => ['register' => 'integriq', 'schema' => 'api_product', 'slug' => 'p2'], 'name' => 'Again'],
						],
					],
				],
			],
		];

		$hoisted = (new SchemaSeedHoist())->hoist(descriptor: $descriptor);

		$this->assertSame(expected: ['Listed', 'Other'], actual: array_column(array: $hoisted['components']['objects'], column_key: 'name'));
	}//end testAnAlreadyListedSeedIsNotListedTwice()

	/**
	 * A seed without a slug is left out: the import could never find it again.
	 *
	 * @return void
	 */
	public function testASeedWithoutSlugIsLeftOut(): void {
		$descriptor = [
			'components' => [
				'schemas' => [
					'notificaties_abonnement' => [
						'x-openregister-seed' => [['@self' => ['register' => 'integriq'], 'callbackUrl' => 'https://example.org'], 'not-an-object'],
					],
				],
			],
		];

		$hoisted = (new SchemaSeedHoist())->hoist(descriptor: $descriptor);

		$this->assertArrayNotHasKey(key: 'objects', array: $hoisted['components']);
		$this->assertArrayNotHasKey(key: 'x-openregister-seed', array: $hoisted['components']['schemas']['notificaties_abonnement']);
	}//end testASeedWithoutSlugIsLeftOut()

	/**
	 * A seed block that is not a list hoists nothing, and an already listed
	 * object that is not an array stays listed as it was.
	 *
	 * @return void
	 */
	public function testASeedBlockThatIsNoListHoistsNothing(): void {
		$descriptor = [
			'components' => [
				'objects' => ['opaque'],
				'schemas' => [
					'notificaties_abonnement' => ['x-openregister-seed' => 'not a list'],
					'plain' => 'not a schema',
				],
			],
		];

		$hoisted = (new SchemaSeedHoist())->hoist(descriptor: $descriptor);

		$this->assertSame(expected: ['opaque'], actual: $hoisted['components']['objects']);
		$this->assertSame(expected: [], actual: $hoisted['components']['schemas']['notificaties_abonnement']);
		$this->assertSame(expected: 'not a schema', actual: $hoisted['components']['schemas']['plain']);
	}//end testASeedBlockThatIsNoListHoistsNothing()

	/**
	 * A descriptor without schemas is returned unchanged.
	 *
	 * @return void
	 */
	public function testADescriptorWithoutSchemasIsUnchanged(): void {
		$this->assertSame(expected: ['openapi' => '3.0.0'], actual: (new SchemaSeedHoist())->hoist(descriptor: ['openapi' => '3.0.0']));
	}//end testADescriptorWithoutSchemasIsUnchanged()

	/**
	 * A seed whose schema merged first still follows the seed it references; a self-reference and a cycle keep their order.
	 *
	 * @return void
	 */
	public function testAReferencingSeedFollowsItsTarget(): void {
		$subscription = ['@self' => ['schema' => 'subscription', 'slug' => 's1'], 'product' => '@ref:product:p2'];
		$product1     = ['@self' => ['schema' => 'product', 'slug' => 'p1'], 'self' => '@ref:product:p1'];
		$product2     = ['@self' => ['schema' => 'product', 'slug' => 'p2'], 'outside' => '@ref:endpoint:unlisted'];
		$cycleA       = ['@self' => ['schema' => 'loop', 'slug' => 'a'], 'next' => '@ref:loop:b'];
		$cycleB       = ['@self' => ['schema' => 'loop', 'slug' => 'b'], 'next' => '@ref:loop:a'];
		$descriptor   = [
			'components' => [
				'schemas' => [
					'subscription' => ['x-openregister-seed' => [$subscription]],
					'product'      => ['x-openregister-seed' => [$product1, $product2]],
					'loop'         => ['x-openregister-seed' => [$cycleA, $cycleB]],
				],
			],
		];

		$hoisted = (new SchemaSeedHoist())->hoist(descriptor: $descriptor);

		$this->assertSame(expected: [$product1, $product2, $subscription, $cycleA, $cycleB], actual: $hoisted['components']['objects']);
	}//end testAReferencingSeedFollowsItsTarget()

	/**
	 * The shipped descriptor hands every seed reference target to the import before the seed that references it.
	 *
	 * @return void
	 */
	public function testShippedSeedReferencesResolveWithinTheImport(): void {
		$captured = [];
		$service  = $this->createMock(originalClassName: ConfigurationService::class);
		$this->routeImport(
			service: $service,
			handler: static function (string $appId, array $data, string $version) use (&$captured): array {
				$captured = $data;

				return [];
			}
		);
		$container = $this->createMock(originalClassName: ContainerInterface::class);
		$container->method('get')->willReturn($service);
		$appConfig = $this->createMock(originalClassName: IAppConfig::class);
		$appConfig->method('getValueString')->willReturn('1.0.0');

		$step = new InitializeRegister(container: $container, appConfig: $appConfig, logger: $this->createMock(originalClassName: LoggerInterface::class));
		$step->run(output: $this->createMock(originalClassName: IOutput::class));

		$seen = [];
		foreach ($captured['components']['objects'] as $object) {
			array_walk_recursive(
				$object,
				function (mixed $value) use (&$seen): void {
					if (is_string($value) === true && str_starts_with($value, '@ref:') === true) {
						$this->assertArrayHasKey(key: substr(string: $value, offset: 5), array: $seen, message: $value . ' has no earlier seed');
					}
				}
			);
			$key = $object['@self']['schema'] . ':' . $object['@self']['slug'];
			$this->assertArrayNotHasKey(key: $key, array: $seen, message: $key . ' is listed twice');
			$seen[$key] = true;
		}

		$this->assertArrayHasKey(key: 'api_product:api-product-zaken-api-v1', array: $seen);
		foreach ($captured['components']['schemas'] as $schema) {
			$this->assertArrayNotHasKey(key: 'x-openregister-seed', array: $schema);
		}
	}//end testShippedSeedReferencesResolveWithinTheImport()
}//end class
