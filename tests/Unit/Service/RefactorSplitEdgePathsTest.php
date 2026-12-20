<?php

/**
 * Edge-path tests for units split out of EndpointService and SynchronizationService.
 *
 * Covers the early-return branches of the extracted helpers (no tier policy,
 * a header-less type with nothing to check, a sub-object property that is not
 * an array, an upload config whose file or object cannot be found).
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service;

use OCA\Integriq\Rule\AvgBsnPolicyRule;
use OCA\Integriq\Rule\CompositeFanoutRule;
use OCA\Integriq\Rule\ReferenceNumberRule;
use OCA\Integriq\Service\ApprovalService;
use OCA\Integriq\Service\CallService;
use OCA\Integriq\Service\Consumer\OpenRegisterCredentialBridge;
use OCA\Integriq\Service\ConsumerScopeService;
use OCA\Integriq\Service\EndpointService;
use OCA\Integriq\Service\EngineFlowRunnerInterface;
use OCA\Integriq\Service\MappingService;
use OCA\Integriq\Service\ObjectService;
use OCA\Integriq\Service\ProductPolicyService;
use OCA\Integriq\Service\RateLimit\InboundRateLimitService;
use OCA\Integriq\Service\RuleService;
use OCA\Integriq\Service\IwmoIjwSyncService;
use OCA\Integriq\Service\StorageService;
use OCA\Integriq\Service\VerzuimloketService;
use OCA\Integriq\Service\SynchronizationApprovalGate;
use OCA\Integriq\Service\SynchronizationLogService;
use OCA\Integriq\Service\SynchronizationService;
use OCA\Integriq\Service\WebhookSignatureService;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Service\ObjectService as ORObjectService;
use OCP\IAppConfig;
use OCP\IConfig;
use OCP\IRequestId;
use OCP\IURLGenerator;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use ReflectionMethod;
use ReflectionProperty;

/**
 * Early-return branches of the helpers the unit-size refactor extracted.
 */
class RefactorSplitEdgePathsTest extends TestCase {

	/**
	 * An EndpointService over doubles.
	 *
	 * @return EndpointService
	 */
	private function endpointService(): EndpointService {
		$logger = $this->createMock(LoggerInterface::class);
		$orObjectService = $this->createMock(ORObjectService::class);

		return new EndpointService(
			$this->createMock(ObjectService::class),
			$this->createMock(CallService::class),
			$logger,
			$this->createMock(IURLGenerator::class),
			$this->createMock(MappingService::class),
			$orObjectService,
			$this->createMock(IConfig::class),
			$this->createMock(StorageService::class),
			$this->createMock(OpenRegisterCredentialBridge::class),
			$this->createMock(ContainerInterface::class),
			$this->createMock(SynchronizationService::class),
			$this->createMock(RuleService::class),
			new WebhookSignatureService($logger),
			$this->createMock(InboundRateLimitService::class),
			new CompositeFanoutRule($orObjectService, $logger),
			new ReferenceNumberRule(),
			new AvgBsnPolicyRule(),
			$this->createMock(ApprovalService::class),
			$this->createMock(IRequestId::class),
			$this->createMock(originalClassName: EngineFlowRunnerInterface::class),
			$this->createMock(ConsumerScopeService::class),
			$this->createMock(\OCA\OpenRegister\Db\SchemaMapper::class),
			$this->createMock(\OCA\OpenRegister\Service\FileService::class)
		);
	}//end endpointService()

	/**
	 * A SynchronizationService whose container hands back the given services.
	 *
	 * @param array<string, object> $services Container entries by id.
	 *
	 * @return SynchronizationService
	 */
	private function syncService(array $services): SynchronizationService {
		$container = $this->createMock(ContainerInterface::class);
		$container->method('get')->willReturnCallback(
			static fn (string $id) => ($services[$id] ?? null)
		);

		$appConfig = $this->createMock(IAppConfig::class);
		$appConfig->method('hasKey')->willReturn(false);

		return new SynchronizationService(
			$this->createMock(CallService::class),
			$this->createMock(MappingService::class),
			$container,
			$this->createMock(ORObjectService::class),
			$this->createMock(ObjectService::class),
			$this->createMock(LoggerInterface::class),
			$this->createMock(SynchronizationLogService::class),
			$appConfig,
			$this->createMock(SynchronizationApprovalGate::class),
		);
	}//end syncService()

	/**
	 * A tier the product does not define leaves the request unthrottled.
	 *
	 * @return void
	 */
	public function testProductRateLimitSkippedWithoutTierPolicy(): void {
		$service = $this->endpointService();

		$policy = $this->createMock(ProductPolicyService::class);
		$policy->method('isRetired')->willReturn(false);
		$policy->method('resolveActiveSubscription')->willReturn(new ObjectEntity());
		$policy->method('resolveTierPolicy')->willReturn(null);

		$property = new ReflectionProperty(EndpointService::class, 'productPolicy');
		$property->setValue($service, $policy);

		$method = new ReflectionMethod(EndpointService::class, 'enforceProductRateLimit');
		$result = $method->invoke($service, new ObjectEntity(), new ObjectEntity(), 'consumer-1');

		self::assertNull($result);
	}//end testProductRateLimitSkippedWithoutTierPolicy()

	/**
	 * A type that presents neither a session nor a certificate has nothing to check.
	 *
	 * @return void
	 */
	public function testHeaderlessAuthenticationOfOtherTypeIsAccepted(): void {
		$method = new ReflectionMethod(EndpointService::class, 'authenticateHeaderless');
		$result = $method->invoke($this->endpointService(), [], 'none', 'GET');

		self::assertNull($result);
	}//end testHeaderlessAuthenticationOfOtherTypeIsAccepted()

	/**
	 * A sub-object property that is not an array is skipped.
	 *
	 * @return void
	 */
	public function testSubObjectContractsSkipNonArrayProperty(): void {
		$service = $this->syncService([]);

		$method = new ReflectionMethod(SynchronizationService::class, 'updateContractsForSubObjects');
		$method->invoke($service, ['child' => []], 'sync-1', ['child' => 'a string']);

		$this->addToAssertionCount(1);
	}//end testSubObjectContractsSkipNonArrayProperty()

	/**
	 * A fileId that resolves to no node yields no files.
	 *
	 * @return void
	 */
	public function testUploadFilesEmptyWhenFileIdUnknown(): void {
		$files = new class {
			public function getFileById(int $id): mixed {
				return null;
			}
		};
		$service = $this->syncService(['OCA\OpenRegister\Service\FileService' => $files]);

		$method = new ReflectionMethod(SynchronizationService::class, 'resolveUploadFiles');

		self::assertSame([], $method->invoke($service, ['fileId' => 12], []));
	}//end testUploadFilesEmptyWhenFileIdUnknown()

	/**
	 * An object without attached files yields no files.
	 *
	 * @return void
	 */
	public function testUploadFilesEmptyWhenObjectHasNoFiles(): void {
		$files = new class {
			public function getFiles(mixed $object): array {
				return [];
			}
		};
		$objects = new class {
			public function find(mixed $id): mixed {
				return new \stdClass();
			}
		};
		$service = $this->syncService(
			[
				'OCA\OpenRegister\Service\FileService'   => $files,
				'OCA\OpenRegister\Service\ObjectService' => $objects,
			]
		);

		$method = new ReflectionMethod(SynchronizationService::class, 'resolveUploadFiles');

		self::assertSame([], $method->invoke($service, ['objectId' => 'abc'], []));
	}//end testUploadFilesEmptyWhenObjectHasNoFiles()

	/**
	 * An empty kenmerk matches no outbound verzuim message.
	 *
	 * @return void
	 */
	public function testFindByKenmerkEmptyIsNull(): void {
		$service = (new \ReflectionClass(VerzuimloketService::class))->newInstanceWithoutConstructor();
		$method = new ReflectionMethod(VerzuimloketService::class, 'findByKenmerk');

		self::assertNull($method->invoke($service, ''));
	}//end testFindByKenmerkEmptyIsNull()

	/**
	 * An empty referentienummer matches no iWMO/iJW message.
	 *
	 * @return void
	 */
	public function testFindByRefEmptyIsNull(): void {
		$service = (new \ReflectionClass(IwmoIjwSyncService::class))->newInstanceWithoutConstructor();
		$method = new ReflectionMethod(IwmoIjwSyncService::class, 'findByRef');

		self::assertNull($method->invoke($service, ''));
	}//end testFindByRefEmptyIsNull()
}//end class
