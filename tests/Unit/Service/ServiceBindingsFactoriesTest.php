<?php

/**
 * ServiceBindings factory unit tests
 *
 * The service bindings register factories for the provider registries and
 * the OCS clients, and on boot hand integriq's integration providers to
 * OpenRegister. These tests run every registered factory against a container
 * double and pin which providers each registry is built from, and that a boot
 * failure is logged rather than thrown.
 *
 * @category Tests
 * @package  OCA\Integriq\Tests\Unit\Service
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * @link https://conduction.nl
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service;

use OCA\Integriq\Service\Credential\PersonalCredentialLookup;
use OCA\Integriq\Service\Adapter\DataInfra\FtpsAdapter;
use OCA\Integriq\Service\Adapter\DataInfra\DatabaseAdapter;
use OCA\Integriq\Service\Adapter\DataInfra\S3Adapter;
use OCA\Integriq\Service\Adapter\DataInfra\NextcloudFolderAdapter;
use OCA\Integriq\Service\Adapter\DataInfra\SftpAdapter;
use OCA\Integriq\Service\Adapter\DocumentCms\SharePointOnlineAdapter;
use OCA\Integriq\Service\Adapter\EndpointWorkspace\AzureVirtualDesktopAdapter;
use OCA\Integriq\Service\Adapter\EndpointWorkspace\CitrixDaasAdapter;
use OCA\Integriq\Service\Adapter\EndpointWorkspace\IntuneAdapter;
use OCA\Integriq\Service\Adapter\EndpointWorkspace\JamfProAdapter;
use OCA\Integriq\Service\Adapter\Saas\Microsoft365Adapter;
use OCA\Integriq\Service\Adapter\Saas\Microsoft365AdapterInterface;
use OCA\Integriq\Service\DigitalPost\BerichtenboxProvider;
use OCA\Integriq\Service\DigitalPost\DigitalPostProviderRegistry;
use OCA\Integriq\Service\DigitalPost\LogDigitalPostProvider;
use OCA\Integriq\Service\DigitalPost\PostexProvider;
use OCA\Integriq\Service\Event\EventForwardingGuardInterface;
use OCA\Integriq\Service\Event\EventLoopGuard;
use OCA\Integriq\Service\Forms\FormsClientInterface;
use OCA\Integriq\Service\Forms\FormsOcsClient;
use OCA\Integriq\Service\Integration\SynchronizationContractProvider;
use OCA\Integriq\Service\Oso\LogOsoProvider;
use OCA\Integriq\Service\Oso\OsoKennisnetClient;
use OCA\Integriq\Service\Oso\OsoProviderRegistry;
use OCA\Integriq\Service\Registry\BrpVolgindicatieProvider;
use OCA\Integriq\Service\Registry\KvkMutatieProvider;
use OCA\Integriq\Service\Registry\LogSubscriptionProvider;
use OCA\Integriq\Service\Registry\SubscriptionRegistry;
use OCA\Integriq\Service\Rod\LogRodProvider;
use OCA\Integriq\Service\Rod\RodEdukoppelingClient;
use OCA\Integriq\Service\Rod\RodProviderRegistry;
use OCA\Integriq\Service\Payment\LogPaymentProvider;
use OCA\Integriq\Service\Payment\MolliePaymentProvider;
use OCA\Integriq\Service\Payment\PaymentProviderRegistry;
use OCA\Integriq\Service\ServiceBindings;
use OCA\Integriq\Service\SettingsService;
use OCA\Integriq\Service\Tables\TablesClientInterface;
use OCA\Integriq\Service\Tables\TablesOcsClient;
use OCA\Integriq\Service\UwlrEduV\LogUwlrEduVProvider;
use OCA\Integriq\Service\UwlrEduV\UwlrEduVKennisnetClient;
use OCA\Integriq\Service\UwlrEduV\UwlrEduVProviderRegistry;
use OCA\Integriq\Service\Verzuimloket\LogVerzuimloketProvider;
use OCA\Integriq\Service\Verzuimloket\VerzuimloketEdukoppelingClient;
use OCA\Integriq\Service\Verzuimloket\VerzuimloketProviderRegistry;
use OCA\Integriq\Tests\Support\FunctionShadow;
use OCA\OpenRegister\Service\Integration\IntegrationRegistry;
use OCP\AppFramework\Bootstrap\IBootContext;
use OCP\AppFramework\Bootstrap\IRegistrationContext;
use OCP\IAppConfig;
use OCA\Integriq\BackgroundJob\RetentionRebaseSchedulerInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use OCP\IServerContainer;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use RuntimeException;

/**
 * Unit tests for the registered factories and the boot hand-off.
 */
#[CoversClass(\OCA\Integriq\Service\ServiceBindings::class)]
#[UsesClass(\OCA\Integriq\Service\Registry\SubscriptionRegistry::class)]
#[UsesClass(\OCA\Integriq\Service\DigitalPost\DigitalPostProviderRegistry::class)]
#[UsesClass(\OCA\Integriq\Service\Rod\RodProviderRegistry::class)]
#[UsesClass(\OCA\Integriq\Service\Verzuimloket\VerzuimloketProviderRegistry::class)]
#[UsesClass(\OCA\Integriq\Service\Oso\OsoProviderRegistry::class)]
#[UsesClass(\OCA\Integriq\Service\UwlrEduV\UwlrEduVProviderRegistry::class)]
#[UsesClass(\OCA\Integriq\Service\SettingsService::class)]
#[UsesClass(\OCA\Integriq\Service\Objecten\ObjectenWiring::class)]
class ServiceBindingsFactoriesTest extends TestCase {

	/**
	 * The doubles the container handed out, by id.
	 *
	 * @var array<string, object>
	 */
	private array $resolved = [];

	public function testEachProviderRegistryIsBuiltFromItsProviders(): void {
		$factories = $this->factories();
		$container = $this->container();

		$subscriptions = $factories[SubscriptionRegistry::class]($container);
		$this->assertSame(
			[BrpVolgindicatieProvider::class, KvkMutatieProvider::class, LogSubscriptionProvider::class],
			array_map(fn (string $id): string => $this->classOf($subscriptions->get($id)), ['BrpVolgindicatieProvider', 'KvkMutatieProvider', 'LogSubscriptionProvider'])
		);

		$this->assertRegistryHolds($factories[DigitalPostProviderRegistry::class]($container), [BerichtenboxProvider::class, PostexProvider::class, LogDigitalPostProvider::class]);
		$this->assertRegistryHolds($factories[RodProviderRegistry::class]($container), [RodEdukoppelingClient::class, LogRodProvider::class]);
		$this->assertRegistryHolds($factories[VerzuimloketProviderRegistry::class]($container), [VerzuimloketEdukoppelingClient::class, LogVerzuimloketProvider::class]);
		$this->assertRegistryHolds($factories[OsoProviderRegistry::class]($container), [OsoKennisnetClient::class, LogOsoProvider::class]);
		$this->assertRegistryHolds($factories[UwlrEduVProviderRegistry::class]($container), [UwlrEduVKennisnetClient::class, LogUwlrEduVProvider::class]);

		$payments = $factories[PaymentProviderRegistry::class]($container);
		$this->assertSame($container->get(MolliePaymentProvider::class), $payments->find(providerId: 'MolliePaymentProvider'));
		$this->assertSame($container->get(LogPaymentProvider::class), $payments->find(providerId: 'LogPaymentProvider'));
	}//end testEachProviderRegistryIsBuiltFromItsProviders()

	public function testTheOcsClientsResolveToTheirImplementations(): void {
		$factories = $this->factories();
		$container = $this->container();

		$this->assertSame($this->resolved[TablesOcsClient::class] ?? $container->get(TablesOcsClient::class), $factories[TablesClientInterface::class]($container));
		$this->assertSame($container->get(FormsOcsClient::class), $factories[FormsClientInterface::class]($container));
		$this->assertInstanceOf(EventLoopGuard::class, $factories[EventForwardingGuardInterface::class]());
	}//end testTheOcsClientsResolveToTheirImplementations()

	public function testTheSettingsServiceIsBuiltFromTheConfigRebaseSchedulerAndLogger(): void {
		$container = $this->container();

		$settings = $this->factories()[SettingsService::class]($container);

		$this->assertInstanceOf(SettingsService::class, $settings);
		foreach ([IAppConfig::class, RetentionRebaseSchedulerInterface::class, LoggerInterface::class] as $id) {
			$this->assertArrayHasKey($id, $this->resolved);
		}
	}//end testTheSettingsServiceIsBuiltFromTheConfigRebaseSchedulerAndLogger()

	/**
	 * The Microsoft 365 adapter the document search reads through is handed the lookup of each person's delegated grant.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/document-cms-connectors/spec.md#requirement-a-microsoft-365-source-answers-a-document-search-across-files-mail-and-chat-req-dcc-008
	 */
	public function testTheMicrosoft365AdapterReadsEachPersonsDelegatedGrant(): void {
		$container = $this->container();
		$grants    = $container->get(PersonalCredentialLookup::class);
		$adapter   = $container->get(Microsoft365Adapter::class);
		$adapter->expects(self::once())->method('useDelegatedGrants')->with(personalCredentials: $grants);

		$this->assertSame(expected: $adapter, actual: $this->factories()[Microsoft365AdapterInterface::class]($container));
	}//end testTheMicrosoft365AdapterReadsEachPersonsDelegatedGrant()

	/**
	 * Boot hands OpenRegister's registry the twelve integration providers, in order.
	 *
	 * @return void
	 */
	public function testBootHandsTheTwelveIntegrationProvidersToOpenRegisterInOrder(): void {
		$registry = new class extends IntegrationRegistry {
			/** @var array<int, object> */
			public array $added = [];

			/**
			 * @param object $provider The provider.
			 *
			 * @return bool
			 */
			public function addProvider(object $provider): bool {
				$this->added[] = $provider;
				return true;
			}
		};
		$this->resolved[IntegrationRegistry::class] = $registry;
		$context = $this->createMock(IBootContext::class);
		$context->method('getServerContainer')->willReturn($this->container());

		(new ServiceBindings())->boot(context: $context);

		$this->assertSame(
			[
				SynchronizationContractProvider::class,
				AzureVirtualDesktopAdapter::class,
				IntuneAdapter::class,
				JamfProAdapter::class,
				CitrixDaasAdapter::class,
				SharePointOnlineAdapter::class,
				Microsoft365Adapter::class,
				S3Adapter::class,
				SftpAdapter::class,
				FtpsAdapter::class,
				NextcloudFolderAdapter::class,
				DatabaseAdapter::class,
			],
			array_map(fn (object $provider): string => $this->classOf($provider), $registry->added)
		);
	}//end testBootHandsTheTwelveIntegrationProvidersToOpenRegisterInOrder()

	/**
	 * Where OpenRegister offers a provider loader, boot builds no provider; the loader adds all twelve, in order.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/repair-and-app-boot/spec.md#requirement-integrationprovider-boot-time-registration-with-or-integrationregistry-req-002
	 */
	public function testBootDefersTheProvidersToOpenRegistersLoader(): void {
		$registry = new class extends IntegrationRegistry {
			/** @var array<int, object> */
			public array $added = [];

			/** @var array<int, callable> */
			public array $loaders = [];

			/**
			 * @param object $provider The provider.
			 *
			 * @return bool
			 */
			public function addProvider(object $provider): bool {
				$this->added[] = $provider;
				return true;
			}

			/**
			 * @param callable $loader The loader.
			 *
			 * @return void
			 */
			public function addProviderLoader(callable $loader): void {
				$this->loaders[] = $loader;
			}
		};
		$this->resolved[IntegrationRegistry::class] = $registry;
		$context = $this->createMock(originalClassName: IBootContext::class);
		$context->method('getServerContainer')->willReturn($this->container());

		(new ServiceBindings())->boot(context: $context);

		$this->assertCount(expectedCount: 1, haystack: $registry->loaders);
		$this->assertSame(expected: [], actual: $registry->added);
		$this->assertSame(
			expected: [IntegrationRegistry::class],
			actual: array_keys($this->resolved),
			message: 'Boot built a provider before the registry was read.'
		);

		($registry->loaders[0])();

		$this->assertSame(expected: [
				SynchronizationContractProvider::class,
				AzureVirtualDesktopAdapter::class,
				IntuneAdapter::class,
				JamfProAdapter::class,
				CitrixDaasAdapter::class,
				SharePointOnlineAdapter::class,
				Microsoft365Adapter::class,
				S3Adapter::class,
				SftpAdapter::class,
				FtpsAdapter::class,
				NextcloudFolderAdapter::class,
				DatabaseAdapter::class,
			],
			actual: array_map(fn (object $provider): string => $this->classOf(double: $provider), $registry->added)
		);
	}//end testBootDefersTheProvidersToOpenRegistersLoader()

	/**
	 * A provider that cannot be built inside the loader is logged, not thrown.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/repair-and-app-boot/spec.md#requirement-integrationprovider-boot-time-registration-with-or-integrationregistry-req-002
	 */
	public function testALoaderFailureIsLoggedNotThrown(): void {
		$logger = $this->createMock(originalClassName: LoggerInterface::class);
		$logger->expects($this->once())->method('warning')->with(
			$this->stringContains(string: 'failed to register IntegrationProviders with OR — adapter broke')
		);
		$registry = new class extends IntegrationRegistry {
			/**
			 * @param object $provider The provider.
			 *
			 * @return bool
			 */
			public function addProvider(object $provider): bool {
				return true;
			}
		};
		$container = $this->createMock(originalClassName: ContainerInterface::class);
		$container->method('get')->willReturnCallback(
			static function (string $id) use ($logger): object {
				if ($id === 'Psr\Log\LoggerInterface') {
					return $logger;
				}

				throw new RuntimeException('adapter broke');
			}
		);

		ServiceBindings::addIntegrationProviders(container: $container, registry: $registry);
	}//end testALoaderFailureIsLoggedNotThrown()

	public function testABootFailureIsLoggedNotThrown(): void {
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects($this->once())->method('warning')->with(
			$this->stringContains('failed to register IntegrationProviders with OR — container broke'),
			$this->callback(static fn (array $context): bool => $context['exception'] instanceof RuntimeException)
		);
		$container = $this->createMock(originalClassName: IServerContainer::class);
		$container->method('get')->willReturnCallback(
			static function (string $id) use ($logger): object {
				if ($id === 'Psr\Log\LoggerInterface') {
					return $logger;
				}

				throw new RuntimeException('container broke');
			}
		);
		$context = $this->createMock(IBootContext::class);
		$context->method('getServerContainer')->willReturn($container);

		(new ServiceBindings())->boot(context: $context);
	}//end testABootFailureIsLoggedNotThrown()

	public function testABootFailureWithoutALoggerIsSwallowed(): void {
		$container = $this->createMock(originalClassName: IServerContainer::class);
		$container->method('get')->willThrowException(new RuntimeException('no container'));
		$context = $this->createMock(IBootContext::class);
		$context->method('getServerContainer')->willReturn($container);

		(new ServiceBindings())->boot(context: $context);

		$this->addToAssertionCount(1);
	}//end testABootFailureWithoutALoggerIsSwallowed()

	/**
	 * Every factory the bindings register, by service id.
	 *
	 * @return array<string, callable>
	 */
	private function factories(): array {
		$factories = [];
		$context = $this->createMock(IRegistrationContext::class);
		$context->method('registerService')->willReturnCallback(
			static function (string $name, callable $factory) use (&$factories): void {
				$factories[$name] = $factory;
			}
		);

		(new ServiceBindings())->register(context: $context);

		return $factories;
	}//end factories()

	/**
	 * A container handing out one double per id; providers answer to their short class name.
	 *
	 * The double is an IServerContainer, the type a real Nextcloud's
	 * IBootContext::getServerContainer() declares (the published OCP package
	 * declares ContainerInterface), so the double fits both.
	 *
	 * @return IServerContainer
	 */
	private function container(): IServerContainer {
		$container = $this->createMock(originalClassName: IServerContainer::class);
		$container->method('get')->willReturnCallback(
			function (string $id): object {
				if (isset($this->resolved[$id]) === false) {
					$double = $this->createMock($id);
					$short = substr($id, (strrpos($id, '\\') + 1));
					foreach (['getProviderId', 'registryId'] as $method) {
						if (method_exists($id, $method) === true) {
							$double->method($method)->willReturn($short);
						}
					}

					$this->resolved[$id] = $double;
				}

				return $this->resolved[$id];
			}
		);

		return $container;
	}//end container()

	/**
	 * Assert a ProviderIndex-backed registry answers each provider by its id.
	 *
	 * @param object             $registry The registry.
	 * @param array<int, string> $classes  The provider classes it should hold.
	 *
	 * @return void
	 */
	private function assertRegistryHolds(object $registry, array $classes): void {
		foreach ($classes as $class) {
			$short = substr($class, (strrpos($class, '\\') + 1));
			$this->assertTrue($registry->has($short), $short);
			$this->assertSame($this->resolved[$class], $registry->get($short));
		}
	}//end assertRegistryHolds()

	/**
	 * The class a double stands in for.
	 *
	 * @param object $double The double.
	 *
	 * @return string
	 */
	private function classOf(object $double): string {
		return (string)array_search($double, $this->resolved, true);
	}//end classOf()

	protected function tearDown(): void {
		FunctionShadow::reset();
		parent::tearDown();
	}//end tearDown()

	/**
	 * Without OpenRegister's integration registry the boot registers nothing and never touches the container.
	 *
	 * @return void
	 */
	public function testBootDoesNothingWithoutTheIntegrationRegistry(): void {
		FunctionShadow::override(
			'class_exists',
			static fn (array $args, callable $real): bool => ltrim((string)$args[0], '\\') === IntegrationRegistry::class ? false : $real(...$args)
		);
		$context = $this->createMock(IBootContext::class);
		$context->expects($this->never())->method('getServerContainer');

		(new ServiceBindings())->boot(context: $context);
	}
}//end class
