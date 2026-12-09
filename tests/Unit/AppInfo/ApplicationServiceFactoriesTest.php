<?php

/**
 * Tests for the service factories and guarded paths of Application.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\AppInfo
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\AppInfo;

use OCA\Integriq\AppInfo\Application;
use OCA\Integriq\Controller\HealthController;
use OCA\Integriq\Controller\MetricsController;
use OCA\Integriq\EventListener\EventListenerRegistrar;
use OCA\Integriq\Tests\Helpers\AppContainerInjection;
use OCA\OpenRegister\AppHost\Service\GenericActionAuthService;
use OCP\App\IAppManager;
use OCP\AppFramework\Bootstrap\IBootContext;
use OCP\AppFramework\Bootstrap\IRegistrationContext;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\IAppConfig;
use OCP\IGroupManager;
use OCP\IRequest;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use ReflectionClass;

/**
 * Invokes the factories register() hands to the registration context.
 */
#[CoversClass(Application::class)]
class ApplicationServiceFactoriesTest extends TestCase {

	use AppContainerInjection;

	/**
	 * Runs register() against doubles and returns the captured service factories.
	 *
	 * @return array<string, \Closure> Factories keyed by service name.
	 */
	private function captureFactories(): array {
		$factories = [];
		$context   = $this->createMock(IRegistrationContext::class);
		$context->method('registerService')->willReturnCallback(
			static function (string $name, $factory) use (&$factories): void {
				if ($factory instanceof \Closure) {
					$factories[$name] = $factory;
				}
			}
		);

		$dispatcher = $this->createMock(IEventDispatcher::class);
		$container  = $this->createMock($this->appContainerType());
		$container->method('get')->willReturnCallback(
			static function (string $id) use ($dispatcher) {
				if ($id === IEventDispatcher::class) {
					return $dispatcher;
				}

				throw new \RuntimeException('unexpected container id: ' . $id);
			}
		);

		$app = (new ReflectionClass(Application::class))->newInstanceWithoutConstructor();
		$this->injectAppContainer($app, $container);
		$app->register($context);

		return $factories;
	}//end captureFactories()

	/**
	 * A container serving an app manager with OpenRegister disabled.
	 *
	 * @return ContainerInterface The container double.
	 */
	private function containerWithoutOpenRegister(): ContainerInterface {
		$appManager = $this->createMock(IAppManager::class);
		$appManager->expects($this->once())
			->method('isEnabledForAnyone')
			->with('openregister')
			->willReturn(false);
		$request   = $this->createMock(IRequest::class);
		$container = $this->createMock(ContainerInterface::class);
		$container->method('get')->willReturnCallback(
			static fn (string $id) => match ($id) {
				IAppManager::class => $appManager,
				IRequest::class => $request,
				default => throw new \RuntimeException('unexpected id ' . $id),
			}
		);

		return $container;
	}//end containerWithoutOpenRegister()

	/**
	 * The health factory builds the controller without a delegate when OpenRegister is off.
	 *
	 * @return void
	 */
	public function testHealthFactoryBuildsControllerWithoutOpenRegister(): void {
		$factory = $this->captureFactories()[HealthController::class];

		$this->assertInstanceOf(HealthController::class, $factory($this->containerWithoutOpenRegister()));
	}//end testHealthFactoryBuildsControllerWithoutOpenRegister()

	/**
	 * The metrics factory builds the controller without a delegate when OpenRegister is off.
	 *
	 * @return void
	 */
	public function testMetricsFactoryBuildsControllerWithoutOpenRegister(): void {
		$factory = $this->captureFactories()[MetricsController::class];

		$this->assertInstanceOf(MetricsController::class, $factory($this->containerWithoutOpenRegister()));
	}//end testMetricsFactoryBuildsControllerWithoutOpenRegister()

	/**
	 * The action-auth factory builds OpenRegister's generic service scoped to integriq.
	 *
	 * @return void
	 */
	public function testActionAuthFactoryBuildsGenericService(): void {
		$factory   = $this->captureFactories()[GenericActionAuthService::class];
		$appConfig = $this->createMock(IAppConfig::class);
		$groups    = $this->createMock(IGroupManager::class);
		$container = $this->createMock(ContainerInterface::class);
		$container->method('get')->willReturnCallback(
			static fn (string $id) => match ($id) {
				IAppConfig::class => $appConfig,
				IGroupManager::class => $groups,
				default => throw new \RuntimeException('unexpected id ' . $id),
			}
		);

		$this->assertInstanceOf(GenericActionAuthService::class, $factory($container));
	}//end testActionAuthFactoryBuildsGenericService()

	/**
	 * Tables and Forms listeners are registered when those apps are enabled.
	 *
	 * @return void
	 */
	public function testEventTriggersRegisteredWhenTablesAndFormsEnabled(): void {
		$appManager = $this->createMock(IAppManager::class);
		$appManager->expects($this->exactly(2))
			->method('isEnabledForAnyone')
			->willReturnCallback(static fn (string $id) => in_array($id, ['tables', 'forms'], true));
		$container = $this->createMock($this->appContainerType());
		$container->method('get')->willReturnCallback(
			static fn (string $id) => $id === IAppManager::class ? $appManager : throw new \RuntimeException($id)
		);
		$app = (new ReflectionClass(Application::class))->newInstanceWithoutConstructor();
		$this->injectAppContainer($app, $container);

		$dispatcher = $this->createMock(IEventDispatcher::class);
		$dispatcher->expects($this->atLeast(2))->method($this->logicalOr('addServiceListener', 'addListener'));

		$method = (new ReflectionClass(Application::class))->getMethod('registerNextcloudEventTriggers');
		$method->invoke($app, new EventListenerRegistrar(), $dispatcher);
	}//end testEventTriggersRegisteredWhenTablesAndFormsEnabled()

	/**
	 * An unresolvable logger does not make the storage assertion throw.
	 *
	 * @return void
	 */
	public function testStorageAssertionSwallowsMissingLogger(): void {
		$skip   = getenv('INTEGRIQ_SKIP_STORAGE_MIGRATED_ASSERT');
		$legacy = getenv('OPENCONNECTOR_SKIP_STORAGE_MIGRATED_ASSERT');
		putenv('INTEGRIQ_SKIP_STORAGE_MIGRATED_ASSERT');
		putenv('OPENCONNECTOR_SKIP_STORAGE_MIGRATED_ASSERT');

		$appConfig = $this->createMock(IAppConfig::class);
		$appConfig->expects($this->once())->method('getValueString')->willReturn('false');
		$container = $this->createMock($this->appContainerType());
		$container->method('get')->willReturnCallback(
			static fn (string $id) => $id === IAppConfig::class ? $appConfig : throw new \RuntimeException('no ' . $id)
		);
		$app = (new ReflectionClass(Application::class))->newInstanceWithoutConstructor();
		$this->injectAppContainer($app, $container);

		try {
			(new ReflectionClass(Application::class))->getMethod('assertStorageMigrated')->invoke($app);
		} finally {
			if ($skip !== false) {
				putenv('INTEGRIQ_SKIP_STORAGE_MIGRATED_ASSERT=' . $skip);
			}

			if ($legacy !== false) {
				putenv('OPENCONNECTOR_SKIP_STORAGE_MIGRATED_ASSERT=' . $legacy);
			}
		}
	}//end testStorageAssertionSwallowsMissingLogger()

	/**
	 * boot() delegates to the service registrar, which reads the server container.
	 *
	 * @return void
	 */
	public function testBootDelegatesToServiceRegistrar(): void {
		$context = $this->createMock(IBootContext::class);
		$context->method('getServerContainer')->willThrowException(new \RuntimeException('no server'));

		$context->expects($this->atLeastOnce())->method('getServerContainer')->willThrowException(new \RuntimeException('no server'));

		$app = (new ReflectionClass(Application::class))->newInstanceWithoutConstructor();

		$this->expectExceptionMessage('no server');
		$app->boot($context);
	}//end testBootDelegatesToServiceRegistrar()
}//end class
