<?php

declare(strict_types=1);

/**
 * OrganisationBridgeServiceTest
 *
 * Unit tests for the OrganisationBridgeService class to verify organization
 * functionality integration with OpenRegister app.
 *
 * @category  Test
 * @package   Integriq
 * @author    Conduction <info@conduction.nl>
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 * @version   1.0.0
 * @link      https://github.com/ConductionNL/opencatalogi
 *
 * SPDX-FileCopyrightText: 2025 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

namespace OCA\Integriq\Tests\Unit\Service;

use OCA\Integriq\Service\OrganisationBridgeService;
use OCP\App\IAppManager;
use OCP\IContainer;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerExceptionInterface;
use Psr\Log\LoggerInterface;

/**
 * Test class for OrganisationBridgeService
 *
 * Tests the bridge service functionality including fallback behavior
 * when OpenRegister is not available.
 *
 * @psalm-suppress UnusedClass
 */
class OrganisationBridgeServiceTest extends TestCase {
	/**
	 * Test that service returns null when OpenRegister is not installed
	 *
	 * @return void
	 *
	 * @spec openspec/specs/organisation-bridge/spec.md#scenario-openregister-not-installed-returns-null-silently
	 */
	public function testGetOrganisationServiceWhenOpenRegisterNotInstalled(): void {
		// Mock app manager to return false for openregister
		$appManager = $this->createMock(IAppManager::class);
		$appManager->method('getEnabledApps')
			->willReturn(['integriq', 'files']);

		$container = $this->createMock(IContainer::class);
		$container->expects($this->never())->method('get');
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects($this->never())->method($this->anything());

		$service = new OrganisationBridgeService($appManager, $container, $logger);

		$result = $service->getOrganisationService();
		$this->assertNull($result);
	}

	/**
	 * Test that service returns null when OpenRegister is installed but service not available
	 *
	 * @return void
	 *
	 * @spec openspec/specs/organisation-bridge/spec.md#scenario-container-resolution-failure-returns-null-with-warning
	 */
	public function testGetOrganisationServiceWhenServiceNotAvailable(): void {
		// Mock app manager to return true for openregister
		$appManager = $this->createMock(IAppManager::class);
		$appManager->method('getEnabledApps')
			->willReturn(['integriq', 'openregister', 'files']);

		$container = $this->createMock(IContainer::class);
		$container->method('get')
			->with('OCA\OpenRegister\Service\OrganisationService')
			->willThrowException(new class extends \Exception implements ContainerExceptionInterface {});

		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects($this->once())
			->method('warning')
			->with('OpenRegister OrganisationService not available');

		$service = new OrganisationBridgeService($appManager, $container, $logger);

		$result = $service->getOrganisationService();
		$this->assertNull($result);
	}

	/**
	 * Test that service returns correct stats when OpenRegister is not available
	 *
	 * @return void
	 *
	 * @spec openspec/specs/organisation-bridge/spec.md#scenario-or-unavailable-returns-empty-shape
	 */
	public function testGetUserOrganisationStatsWhenServiceNotAvailable(): void {
		// Mock app manager to return false for openregister
		$appManager = $this->createMock(IAppManager::class);
		$appManager->method('getEnabledApps')
			->willReturn(['integriq', 'files']);

		$container = $this->createMock(IContainer::class);
		$logger = $this->createMock(LoggerInterface::class);

		$service = new OrganisationBridgeService($appManager, $container, $logger);

		$result = $service->getUserOrganisationStats();

		$this->assertIsArray($result);
		$this->assertEquals(0, $result['total']);
		$this->assertNull($result['active']);
		$this->assertEmpty($result['results']);
		$this->assertFalse($result['available']);
		$this->assertArrayNotHasKey('error', $result);
	}

	/**
	 * Test that service returns correct result when setting active organization fails
	 *
	 * @return void
	 */
	public function testSetActiveOrganisationWhenServiceNotAvailable(): void {
		// Mock app manager to return false for openregister
		$appManager = $this->createMock(IAppManager::class);
		$appManager->method('getEnabledApps')
			->willReturn(['integriq', 'files']);

		$container = $this->createMock(IContainer::class);
		$logger = $this->createMock(LoggerInterface::class);

		$service = new OrganisationBridgeService($appManager, $container, $logger);

		$result = $service->setActiveOrganisation('test-uuid');

		$this->assertIsArray($result);
		$this->assertFalse($result['success']);
		$this->assertEquals('Organization service not available', $result['message']);
		$this->assertFalse($result['available']);
	}

	/**
	 * Test that service correctly identifies when organization service is available
	 *
	 * @return void
	 *
	 * @spec openspec/specs/organisation-bridge/spec.md#scenario-or-present-returns-true
	 */
	public function testIsOrganisationServiceAvailable(): void {
		// Mock app manager to return true for openregister
		$appManager = $this->createMock(IAppManager::class);
		$appManager->method('getEnabledApps')
			->willReturn(['integriq', 'openregister', 'files']);

		$container = $this->createMock(IContainer::class);
		$container->method('get')
			->with('OCA\OpenRegister\Service\OrganisationService')
			->willReturn($this->createMock(\OCA\OpenRegister\Service\OrganisationService::class));

		$logger = $this->createMock(LoggerInterface::class);

		$service = new OrganisationBridgeService($appManager, $container, $logger);

		$result = $service->isOrganisationServiceAvailable();
		$this->assertTrue($result);
	}

	/**
	 * The predicate is false when OpenRegister is not installed.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/organisation-bridge/spec.md#scenario-or-missing-returns-false
	 */
	public function testIsOrganisationServiceAvailableIsFalseWithoutOpenRegister(): void {
		$appManager = $this->createMock(IAppManager::class);
		$appManager->method('getEnabledApps')
			->willReturn(['integriq', 'files']);

		$service = new OrganisationBridgeService($appManager, $this->createMock(IContainer::class), $this->createMock(LoggerInterface::class));

		$this->assertFalse($service->isOrganisationServiceAvailable());
	}

	/**
	 * Test that service returns empty array when getting user organizations fails
	 *
	 * @return void
	 */
	public function testGetUserOrganisationsWhenServiceNotAvailable(): void {
		// Mock app manager to return false for openregister
		$appManager = $this->createMock(IAppManager::class);
		$appManager->method('getEnabledApps')
			->willReturn(['integriq', 'files']);

		$container = $this->createMock(IContainer::class);
		$logger = $this->createMock(LoggerInterface::class);

		$service = new OrganisationBridgeService($appManager, $container, $logger);

		$result = $service->getUserOrganisations();
		$this->assertIsArray($result);
		$this->assertEmpty($result);
	}

	/**
	 * Test that service returns null when getting active organization fails
	 *
	 * @return void
	 */
	public function testGetActiveOrganisationWhenServiceNotAvailable(): void {
		// Mock app manager to return false for openregister
		$appManager = $this->createMock(IAppManager::class);
		$appManager->method('getEnabledApps')
			->willReturn(['integriq', 'files']);

		$container = $this->createMock(IContainer::class);
		$logger = $this->createMock(LoggerInterface::class);

		$service = new OrganisationBridgeService($appManager, $container, $logger);

		$result = $service->getActiveOrganisation();
		$this->assertNull($result);
	}
	/**
	 * A bridge whose OpenRegister organisation service answers the default uuid with the given callback.
	 *
	 * @param callable $answer Produces the default organisation uuid (or throws).
	 *
	 * @return OrganisationBridgeService
	 */
	private function bridgeAnswering(callable $answer): OrganisationBridgeService {
		$appManager = $this->createMock(IAppManager::class);
		$appManager->method('getEnabledApps')->willReturn(['openregister']);

		$organisations = new class($answer) extends \OCA\OpenRegister\Service\OrganisationService {
			/**
			 * @var callable
			 */
			private $answer;

			/**
			 * @param callable $answer The answer.
			 */
			public function __construct(callable $answer) {
				$this->answer = $answer;
			}

			/**
			 * @return mixed
			 */
			public function getDefaultOrganisationUuid() {
				return ($this->answer)();
			}
		};

		$container = $this->createMock(IContainer::class);
		$container->method('get')->with('OCA\OpenRegister\Service\OrganisationService')->willReturn($organisations);

		return new OrganisationBridgeService($appManager, $container, $this->createMock(LoggerInterface::class));
	}

	/**
	 * The default organisation uuid is passed through from OpenRegister.
	 *
	 * @return void
	 */
	public function testGetDefaultOrganisationUuidReturnsOpenRegistersUuid(): void {
		$this->assertSame('org-uuid-1', $this->bridgeAnswering(static fn () => 'org-uuid-1')->getDefaultOrganisationUuid());
	}

	/**
	 * Without OpenRegister there is no default organisation.
	 *
	 * @return void
	 */
	public function testGetDefaultOrganisationUuidWithoutOpenRegisterIsNull(): void {
		$appManager = $this->createMock(IAppManager::class);
		$appManager->method('getEnabledApps')->willReturn(['integriq']);
		$container = $this->createMock(IContainer::class);
		$container->expects($this->never())->method('get');

		$service = new OrganisationBridgeService($appManager, $container, $this->createMock(LoggerInterface::class));

		$this->assertNull($service->getDefaultOrganisationUuid());
	}

	/**
	 * A failing lookup yields null instead of an error.
	 *
	 * @return void
	 */
	public function testGetDefaultOrganisationUuidSwallowsFailures(): void {
		$service = $this->bridgeAnswering(static function () {
			throw new \RuntimeException('database gone');
		});

		$this->assertNull($service->getDefaultOrganisationUuid());
	}

	/**
	 * An empty or non-string uuid is no default organisation.
	 *
	 * @return void
	 */
	public function testGetDefaultOrganisationUuidRejectsEmptyOrNonStringUuid(): void {
		$this->assertNull($this->bridgeAnswering(static fn () => '')->getDefaultOrganisationUuid());
		$this->assertNull($this->bridgeAnswering(static fn () => null)->getDefaultOrganisationUuid());
		$this->assertNull($this->bridgeAnswering(static fn () => 42)->getDefaultOrganisationUuid());
	}
}
