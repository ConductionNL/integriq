<?php

/**
 * Unit tests: what SourcesBindings registers, and what each factory builds.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Sources
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Sources;

use OCA\Integriq\Adapters\Pdok\PdokGeocodingClient as AdapterPdokGeocodingClient;
use OCA\Integriq\Adapters\Pdok\PdokWfsClient;
use OCA\Integriq\Adapters\Pdok\PdokWmsClient;
use OCA\Integriq\Sources\Pdok\PdokGeocodingClient as SourcePdokGeocodingClient;
use OCA\Integriq\Sources\Pdok\PdokWfsSourceAdapter;
use OCA\Integriq\Sources\Pdok\PdokWmsSourceAdapter;
use OCA\Integriq\Sources\Roster\RosterDeliveryService;
use OCA\Integriq\Sources\Roster\RosterDeliveryServiceInterface;
use OCA\Integriq\Sources\Roster\RosterTargetConfiguration;
use OCA\Integriq\Sources\Roster\RosterTargetConfigurationInterface;
use OCA\Integriq\Sources\SourcesBindings;
use OCA\Integriq\Sources\Swv\DossierHandoffAdapterInterface;
use OCA\Integriq\Sources\Swv\SwvHandoffSourceAdapter;
use OCP\AppFramework\Bootstrap\IRegistrationContext;
use OCP\IAppConfig;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use ReflectionProperty;

/**
 * Every alias and factory SourcesBindings registers, resolved against a container of doubles.
 */
#[CoversClass(SourcesBindings::class)]
class SourcesBindingsTest extends TestCase {

	/**
	 * The registered aliases, alias => target.
	 *
	 * @var array<string, string>
	 */
	private array $aliases = [];

	/**
	 * The registered factories, service => factory.
	 *
	 * @var array<string, callable>
	 */
	private array $factories = [];

	/**
	 * Register the bindings into a recording context.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();

		$context = $this->createMock(IRegistrationContext::class);
		$context->method('registerServiceAlias')->willReturnCallback(
			function (string $alias, string $target): void {
				$this->aliases[$alias] = $target;
			}
		);
		$context->method('registerService')->willReturnCallback(
			function (string $name, callable $factory): void {
				$this->factories[$name] = $factory;
			}
		);

		(new SourcesBindings())->register($context);
	}//end setUp()

	/**
	 * The roster and dossier interfaces are aliased to their implementation.
	 *
	 * @return void
	 */
	public function testTheInterfacesAreAliasedToTheirImplementation(): void {
		$this->assertSame(
			[
				RosterTargetConfigurationInterface::class => RosterTargetConfiguration::class,
				RosterDeliveryServiceInterface::class => RosterDeliveryService::class,
				DossierHandoffAdapterInterface::class => SwvHandoffSourceAdapter::class,
			],
			$this->aliases
		);
		$this->assertSame(
			[PdokWmsSourceAdapter::class, PdokWfsSourceAdapter::class, SourcePdokGeocodingClient::class],
			array_keys($this->factories)
		);
	}//end testTheInterfacesAreAliasedToTheirImplementation()

	/**
	 * Each PDOK source adapter is built from the container's config, logger and the flag-bound client.
	 *
	 * @return void
	 */
	public function testThePdokSourceAdaptersGetTheirConfigLoggerAndClient(): void {
		$config = $this->createMock(IAppConfig::class);
		$logger = $this->createMock(LoggerInterface::class);
		$wms = $this->createMock(PdokWmsClient::class);
		$wfs = $this->createMock(PdokWfsClient::class);
		$geocoding = $this->createMock(AdapterPdokGeocodingClient::class);

		$container = $this->createMock(ContainerInterface::class);
		$container->method('get')->willReturnMap(
			[
				['OCP\IAppConfig', $config],
				['Psr\Log\LoggerInterface', $logger],
				[PdokWmsClient::class, $wms],
				[PdokWfsClient::class, $wfs],
				[AdapterPdokGeocodingClient::class, $geocoding],
			]
		);

		$expected = [
			PdokWmsSourceAdapter::class => ['wmsClient', $wms],
			PdokWfsSourceAdapter::class => ['wfsClient', $wfs],
			SourcePdokGeocodingClient::class => ['geocodingClient', $geocoding],
		];
		foreach ($expected as $class => [$clientProperty, $client]) {
			$built = $this->factories[$class]($container);

			$this->assertInstanceOf($class, $built);
			$this->assertSame($config, (new ReflectionProperty($class, 'config'))->getValue($built));
			$this->assertSame($logger, (new ReflectionProperty($class, 'logger'))->getValue($built));
			$this->assertSame($client, (new ReflectionProperty($class, $clientProperty))->getValue($built));
		}
	}//end testThePdokSourceAdaptersGetTheirConfigLoggerAndClient()
}//end class
