<?php

/**
 * Unit tests for the run lock and the failed-run record of an extern-to-intern run.
 *
 * Two overlapping full runs of one synchronization both find an object changed
 * and both write it, so a full run holds an exclusive lock and a second one is
 * refused with `already_running`. A run that throws leaves a run log with the
 * reason and releases its lock. Ported from the run-lock cases of #4446.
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

use OCA\Integriq\Service\CallService;
use OCA\Integriq\Service\ExecutionTraceService;
use OCA\Integriq\Service\MappingService;
use OCA\Integriq\Service\ObjectService;
use OCA\Integriq\Service\SynchronizationApprovalGate;
use OCA\Integriq\Service\SynchronizationLogService;
use OCA\Integriq\Service\SynchronizationRunProgressService;
use OCA\Integriq\Service\SynchronizationService;
use OCA\Integriq\Tests\Helpers\ObjectServiceMockBuilder;
use OCP\IAppConfig;
use OCP\Lock\ILockingProvider;
use OCP\Lock\LockedException;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use ReflectionMethod;

/**
 * The run lock, the refused overlapping run and the failed-run log.
 *
 * @spec openspec/specs/synchronization-engine/spec.md#requirement-one-full-run-of-a-synchronization-at-a-time-and-a-failed-run-is-recorded-req-027
 */
class SynchronizationRunLockTest extends TestCase {

	private const SYNC_ID = 'sync-run-lock';

	/**
	 * @var SynchronizationService&MockObject
	 */
	private $service;

	/**
	 * @var CallService&MockObject
	 */
	private $callService;

	/**
	 * @var ILockingProvider&MockObject
	 */
	private $lockingProvider;

	/**
	 * The execution trace service double.
	 *
	 * @var ExecutionTraceService&MockObject
	 */
	private $traces;

	/**
	 * The run progress service double.
	 *
	 * @var SynchronizationRunProgressService&MockObject
	 */
	private $progress;

	/**
	 * Every target write, by origin id.
	 *
	 * @var string[]
	 */
	private array $writes = [];

	/**
	 * Run logs the log service saved.
	 *
	 * @var array<int, array>
	 */
	private array $savedRunLogs = [];

	/**
	 * The service's constructor arguments, without the optional source adapters.
	 *
	 * @var array<int, mixed>
	 */
	private array $serviceArgs = [];

	/**
	 * Build the service over mocks; only the target write is replaced.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();

		$orObjectService = ObjectServiceMockBuilder::make($this);
		$orObjectService->method('find')->willReturn(
			ObjectServiceMockBuilder::objectEntity($this, ['location' => 'https://example.test', 'enabled' => true], 'source-1')
		);
		$orObjectService->method('findAll')->willReturn(['results' => [], 'total' => 0]);
		$orObjectService->method('saveObject')->willReturnCallback(
			fn ($object, ...$rest) => ObjectServiceMockBuilder::objectEntity($this, is_array($object) ? $object : [], 'saved')
		);

		$this->callService = $this->createMock(CallService::class);
		$this->callService->method('applyConfigDot')->willReturnArgument(0);

		$this->lockingProvider = $this->createMock(ILockingProvider::class);
		$this->traces = $this->createMock(ExecutionTraceService::class);
		$this->progress = $this->createMock(SynchronizationRunProgressService::class);
		$container = $this->createMock(ContainerInterface::class);
		$container->method('get')->willReturnCallback(
			fn (string $id) => match ($id) {
				ILockingProvider::class => $this->lockingProvider,
				ExecutionTraceService::class => $this->traces,
				SynchronizationRunProgressService::class => $this->progress,
				default => null,
			}
		);

		$appConfig = $this->createMock(IAppConfig::class);
		$appConfig->method('hasKey')->willReturn(false);

		$logOrService = ObjectServiceMockBuilder::make($this);
		$logOrService->method('saveObject')->willReturnCallback(
			function ($object, ...$rest) {
				$this->savedRunLogs[] = $object;

				return ObjectServiceMockBuilder::objectEntity($this, $object, 'run-log-' . count($this->savedRunLogs));
			}
		);
		$logService = new SynchronizationLogService($logOrService, $this->createMock(\OCP\IUserSession::class), $this->createMock(\OCP\ISession::class));

		$this->serviceArgs = [
			$this->callService,
			$this->createMock(MappingService::class),
			$container,
			$orObjectService,
			$this->createMock(ObjectService::class),
			$this->createMock(LoggerInterface::class),
			$logService,
			$appConfig,
			$this->createMock(SynchronizationApprovalGate::class),
		];
		$this->service = $this->getMockBuilder(SynchronizationService::class)
			->setConstructorArgs($this->serviceArgs)
			->onlyMethods(['updateTarget'])
			->getMock();

		$this->service->method('updateTarget')->willReturnCallback(
			function (array $synchronizationContract, ...$rest) {
				$this->writes[] = (string)$synchronizationContract['originId'];

				return array_merge($synchronizationContract, ['targetId' => 'target-1', 'targetLastAction' => 'create']);
			}
		);
	}//end setUp()

	/**
	 * The synchronization payload.
	 *
	 * @return array
	 */
	private function synchronization(): array {
		return [
			'id' => self::SYNC_ID,
			'name' => 'Run lock',
			'sourceId' => 'source-1',
			'sourceType' => 'api',
			'targetType' => 'register/schema',
			'targetId' => '1/2',
			'sourceConfig' => ['endpoint' => '/items', 'resultsPosition' => 'items', 'usesPagination' => true],
		];
	}//end synchronization()

	/**
	 * The source answers these objects on page 1, then an empty page.
	 *
	 * @param array<int, array> $objects The source objects.
	 *
	 * @return void
	 */
	private function source(array $objects): void {
		$page = 0;
		$this->callService->method('call')->willReturnCallback(
			function (...$args) use (&$page, $objects) {
				$page++;
				$items = (($page % 2) === 1) ? $objects : [];

				return ObjectServiceMockBuilder::objectEntity(
					$this,
					['response' => ['statusCode' => 200, 'body' => json_encode(['items' => $items]), 'encoding' => 'UTF-8', 'headers' => []]],
					'call-' . $page
				);
			}
		);
	}//end source()

	/**
	 * A second full run of the same synchronization is refused while one holds the lock.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/synchronization-engine/spec.md#scenario-an-overlapping-run-is-refused
	 */
	public function testAnOverlappingRunIsRefused(): void {
		$this->source([['id' => 'o-1']]);
		$this->lockingProvider->method('acquireLock')->willThrowException(new LockedException('integriq/synchronization-run/' . self::SYNC_ID));
		$this->callService->expects($this->never())->method('call');

		$result = $this->service->synchronize(synchronization: $this->synchronization());

		$this->assertSame(SynchronizationService::ALREADY_RUNNING, $result['message']);
		$this->assertSame([], $this->writes);
		$this->assertSame(SynchronizationService::ALREADY_RUNNING, end($this->savedRunLogs)['message'], 'The refusal leaves a run log');
	}//end testAnOverlappingRunIsRefused()

	/**
	 * A full run takes the lock of its synchronization and releases it when done.
	 *
	 * @return void
	 */
	public function testAFullRunTakesAndReleasesItsLock(): void {
		$this->source([['id' => 'o-1']]);
		$this->lockingProvider->expects($this->once())->method('acquireLock')
			->with('integriq/synchronization-run/' . self::SYNC_ID, ILockingProvider::LOCK_EXCLUSIVE);
		$this->lockingProvider->expects($this->once())->method('releaseLock')
			->with('integriq/synchronization-run/' . self::SYNC_ID, ILockingProvider::LOCK_EXCLUSIVE);

		$this->service->synchronize(synchronization: $this->synchronization());

		$this->assertSame(['o-1'], $this->writes);
	}//end testAFullRunTakesAndReleasesItsLock()

	/**
	 * A test run takes no lock: it writes nothing, so it cannot double-write.
	 *
	 * @return void
	 */
	public function testATestRunTakesNoLock(): void {
		$this->source([['id' => 'o-1']]);
		$this->lockingProvider->expects($this->never())->method('acquireLock');

		$this->service->synchronize(synchronization: $this->synchronization(), isTest: true);

		$this->assertSame([], $this->writes);
	}//end testATestRunTakesNoLock()

	/**
	 * A run that throws leaves a run log with the reason, closes its progress
	 * record and trace as failed, and releases its lock.
	 *
	 * @spec openspec/specs/synchronization-engine/spec.md#scenario-a-failed-run-is-visible
	 *
	 * @return void
	 */
	public function testAFailedRunLeavesARunLogAndReleasesItsLock(): void {
		$this->callService->method('call')->willThrowException(new \RuntimeException('source is down'));
		$this->progress->expects($this->once())->method('finish')
			->with('failed', $this->isType('array'), $this->stringContains('RuntimeException: source is down'));
		$this->traces->expects($this->once())->method('persist')
			->with($this->anything(), 'failed');
		$this->lockingProvider->expects($this->once())->method('acquireLock');
		$this->lockingProvider->expects($this->once())->method('releaseLock')
			->with('integriq/synchronization-run/' . self::SYNC_ID, ILockingProvider::LOCK_EXCLUSIVE);

		try {
			$this->service->synchronize(synchronization: $this->synchronization());
			$this->fail('The run must still throw');
		} catch (\Throwable $exception) {
			$this->assertStringContainsString('source is down', $exception->getMessage());
		}

		$this->assertNotEmpty($this->savedRunLogs, 'A failed run leaves a run log');
		$this->assertStringStartsWith('Failed: ', (string)end($this->savedRunLogs)['message']);
		$this->assertStringContainsString('source is down', (string)end($this->savedRunLogs)['message']);
		$this->assertStringContainsString('RuntimeException: ', (string)end($this->savedRunLogs)['message'], 'The run log names the exception class');
		$this->assertMatchesRegularExpression('/\\(SynchronizationRunLockTest\\.php:\\d+\\)$/', (string)end($this->savedRunLogs)['message'], 'The run log names the place, by file name only');
	}//end testAFailedRunLeavesARunLogAndReleasesItsLock()

	/**
	 * A synchronization `updated` in another zone than the contract's last check is compared as a moment.
	 *
	 * 10:00+02:00 is 08:00 UTC, before the 09:00 UTC check. Compared as strings
	 * ("10" > "09") it read as newer, and every object was written again.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/synchronization-engine/spec.md#requirement-change-detection-is-independent-of-how-a-timestamp-is-typed-req-024
	 */
	public function testTheSynchronizationDateIsComparedAsAMomentNotAString(): void {
		$unchanged = new ReflectionMethod(SynchronizationService::class, 'synchronizationUnchangedSince');

		$this->assertTrue($unchanged->invoke($this->service, ['updated' => '2026-12-07T10:00:00+02:00'], '2026-12-07T09:00:00+00:00'));
		$this->assertFalse($unchanged->invoke($this->service, ['updated' => '2026-12-07T10:00:00+00:00'], '2026-12-07T09:00:00+00:00'));
		$this->assertTrue($unchanged->invoke($this->service, [], '2026-12-07T09:00:00+00:00'), 'No `updated` is no reason to rewrite');
	}//end testTheSynchronizationDateIsComparedAsAMomentNotAString()

	/**
	 * A nextcloud-form synchronization whose Forms app has since been disabled fails
	 * as a configuration error: the run log says the Forms app is not enabled, and no
	 * Forms endpoint is called.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/nextcloud-forms-connector/spec.md#scenario-run-against-nextcloud-form-fails-cleanly-when-forms-is-disabled
	 */
	public function testANextcloudFormRunFailsCleanlyWhenFormsIsDisabled(): void {
		$client = $this->createMock(\OCA\Integriq\Service\Forms\FormsClientInterface::class);
		foreach (get_class_methods(\OCA\Integriq\Service\Forms\FormsClientInterface::class) as $method) {
			$client->expects($this->never())->method($method);
		}

		$appManager = $this->createMock(\OCP\App\IAppManager::class);
		$appManager->method('isEnabledForUser')->willReturn(false);
		$forms = new \OCA\Integriq\Service\Forms\FormsSyncAdapter($client, $appManager, $this->createMock(LoggerInterface::class));

		$service = $this->getMockBuilder(SynchronizationService::class)
			->setConstructorArgs([...$this->serviceArgs, null, $forms])
			->onlyMethods(['updateTarget'])
			->getMock();
		$service->expects($this->never())->method('updateTarget');
		$this->callService->expects($this->never())->method('call');
		$this->progress->expects($this->once())->method('finish')
			->with('failed', $this->isType('array'), $this->stringContains('The Forms app is not enabled'));

		$synchronization = array_merge(
			$this->synchronization(),
			['sourceType' => 'nextcloud-form', 'sourceConfig' => ['formId' => 42]]
		);

		try {
			$service->synchronize(synchronization: $synchronization);
			$this->fail('The run must fail');
		} catch (\OCA\Integriq\Exception\FormsFeatureDisabledException $exception) {
			$this->assertStringContainsString('The Forms app is not enabled', $exception->getMessage());
		}

		$this->assertNotEmpty($this->savedRunLogs, 'the failed run leaves a run log');
		$message = (string)end($this->savedRunLogs)['message'];
		$this->assertStringContainsString('FormsFeatureDisabledException', $message, 'the log names the configuration error');
		$this->assertStringContainsString('The Forms app is not enabled', $message);
		$this->assertSame([], $this->writes, 'nothing is written');
	}//end testANextcloudFormRunFailsCleanlyWhenFormsIsDisabled()
}//end class
