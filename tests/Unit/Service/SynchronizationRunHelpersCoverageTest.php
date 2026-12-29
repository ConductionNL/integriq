<?php

/**
 * Unit tests for the best-effort run helpers of SynchronizationService.
 *
 * Releasing a run lock, refusing an overlapping run and recording a failed run
 * each swallow a failing write and log it instead; the derived target uuid is
 * stable per synchronization + origin id; sub-object ids are refreshed on
 * nested lists.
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
use OCA\Integriq\Service\MappingService;
use OCA\Integriq\Service\ObjectService;
use OCA\Integriq\Service\SynchronizationApprovalGate;
use OCA\Integriq\Service\SynchronizationLogService;
use OCA\Integriq\Service\SynchronizationRunLog;
use OCA\Integriq\Service\SynchronizationRunProgressService;
use OCA\Integriq\Service\SynchronizationService;
use OCA\Integriq\Tests\Helpers\ObjectServiceMockBuilder;
use OCP\IAppConfig;
use OCP\Lock\ILockingProvider;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use ReflectionMethod;
use ReflectionProperty;
use RuntimeException;
use Symfony\Component\Uid\Uuid;

/**
 * Best-effort run helpers of the synchronization engine.
 */
#[CoversClass(\OCA\Integriq\Service\SynchronizationService::class)]
class SynchronizationRunHelpersCoverageTest extends TestCase {

	/**
	 * @var LoggerInterface&MockObject
	 */
	private $logger;

	/**
	 * @var SynchronizationLogService&MockObject
	 */
	private $logService;

	/**
	 * @var SynchronizationRunProgressService&MockObject
	 */
	private $progress;

	/**
	 * @var SynchronizationService
	 */
	private SynchronizationService $service;

	/**
	 * Build the service over mocks.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();

		$this->logger = $this->createMock(LoggerInterface::class);
		$this->logService = $this->createMock(SynchronizationLogService::class);
		$this->progress = $this->createMock(SynchronizationRunProgressService::class);

		$container = $this->createMock(ContainerInterface::class);
		$container->method('get')->willReturnCallback(
			fn (string $id) => match ($id) {
				SynchronizationRunProgressService::class => $this->progress,
				default => null,
			}
		);

		$this->service = new SynchronizationService(
			$this->createMock(CallService::class),
			$this->createMock(MappingService::class),
			$container,
			ObjectServiceMockBuilder::make($this),
			$this->createMock(ObjectService::class),
			$this->logger,
			$this->logService,
			$this->createMock(IAppConfig::class),
			$this->createMock(SynchronizationApprovalGate::class),
		);
	}//end setUp()

	/**
	 * Invoke a private method of the service.
	 *
	 * @param string $method The method name.
	 * @param array  $args   Named arguments.
	 *
	 * @return mixed
	 */
	private function call(string $method, array $args): mixed {
		$reflection = new ReflectionMethod(SynchronizationService::class, $method);

		return $reflection->invokeArgs($this->service, $args);
	}//end call()

	/**
	 * A lock that cannot be released is logged, not thrown.
	 *
	 * @return void
	 */
	public function testReleaseRunLockSwallowsAFailingRelease(): void {
		$locking = $this->createMock(ILockingProvider::class);
		$locking->expects($this->once())->method('releaseLock')
			->with('integriq/synchronization-run/s1', ILockingProvider::LOCK_EXCLUSIVE)
			->willThrowException(new RuntimeException('gone'));
		(new ReflectionProperty(SynchronizationService::class, 'lockingProvider'))->setValue($this->service, $locking);

		$this->logger->expects($this->once())->method('warning')->with(
			$this->stringContains('could not release the run lock'),
			['path' => 'integriq/synchronization-run/s1', 'exception' => 'gone']
		);

		$this->call('releaseRunLock', ['path' => 'integriq/synchronization-run/s1']);
	}//end testReleaseRunLockSwallowsAFailingRelease()

	/**
	 * A refused run whose log cannot be stored still answers the refusal.
	 *
	 * @return void
	 */
	public function testRefuseOverlappingRunSurvivesAFailingLogWrite(): void {
		$this->logService->method('update')->willThrowException(new RuntimeException('db down'));
		$this->logger->expects($this->once())->method('warning')->with(
			$this->stringContains('refused overlapping run'),
			['exception' => 'db down']
		);

		$result = $this->call(
			'refuseOverlappingRun',
			['log' => new SynchronizationRunLog(), 'ownsTrace' => false, 'trace' => null]
		);

		$this->assertSame(SynchronizationService::ALREADY_RUNNING, $result['message']);
	}//end testRefuseOverlappingRunSurvivesAFailingLogWrite()

	/**
	 * Recording a failed run logs both a failing log write and a failing progress close.
	 *
	 * @return void
	 */
	public function testRecordFailedRunLogsFailingLogAndProgressWrites(): void {
		$this->logService->expects($this->once())->method('update')->willThrowException(new RuntimeException('log write'));
		$this->progress->expects($this->once())->method('finish')
			->with('failed', $this->isType('array'), $this->stringContains('RuntimeException: boom'))
			->willThrowException(new RuntimeException('progress write'));

		$messages = [];
		$this->logger->method('error')->willReturnCallback(
			function (string $message, array $context) use (&$messages): void {
				$messages[] = [$message, $context['exception'] ?? null];
			}
		);

		$this->call(
			'recordFailedRun',
			[
				'log' => new SynchronizationRunLog(),
				'result' => ['objects' => ['found' => 1]],
				'exception' => new RuntimeException('boom'),
				'startTime' => microtime(true),
			]
		);

		$this->assertSame('Synchronization run failed', $messages[0][0]);
		$this->assertStringContainsString('could not store the run log of a failed run', $messages[1][0]);
		$this->assertSame('log write', $messages[1][1]);
		$this->assertStringContainsString('could not close the progress record', $messages[2][0]);
		$this->assertSame('progress write', $messages[2][1]);
	}//end testRecordFailedRunLogsFailingLogAndProgressWrites()

	/**
	 * The derived uuid is a v5 of synchronization id + origin id, and random without an origin.
	 *
	 * @return void
	 */
	public function testDeriveTargetUuid(): void {
		$expected = (string)Uuid::v5(
			Uuid::fromString((string)(new \ReflectionClassConstant(SynchronizationService::class, 'TARGET_UUID_NAMESPACE'))->getValue()),
			'sync-1|origin-1'
		);

		$this->assertSame(
			$expected,
			$this->call('deriveTargetUuid', ['synchronization' => ['id' => 'sync-1'], 'synchronizationContract' => ['originId' => 'origin-1']])
		);
		$this->assertSame(
			$expected,
			$this->call('deriveTargetUuid', ['synchronization' => ['uuid' => 'sync-1'], 'synchronizationContract' => ['originId' => 'origin-1']])
		);

		$random = $this->call('deriveTargetUuid', ['synchronization' => ['id' => 'sync-1'], 'synchronizationContract' => []]);
		$this->assertTrue(Uuid::isValid($random));
		$this->assertNotSame($expected, $random);
	}//end testDeriveTargetUuid()

	/**
	 * A list of associative sub-objects is walked and the object comes back whole, list included.
	 *
	 * @return void
	 */
	public function testUpdateIdsOnSubObjectsWalksAListOfSubObjects(): void {
		$result = $this->call(
			'updateIdsOnSubObjects',
			[
				'subObjectsConfig' => [],
				'synchronizationId' => 'sync-1',
				'targetObject' => ['title' => 'x', 'children' => [['name' => 'a'], 'scalar', ['name' => 'b']], 'tags' => ['p', 'q']],
			]
		);

		$this->assertSame(['title' => 'x', 'children' => [['name' => 'a'], 'scalar', ['name' => 'b']], 'tags' => ['p', 'q']], $result);
	}//end testUpdateIdsOnSubObjectsWalksAListOfSubObjects()
}//end class
