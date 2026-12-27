<?php

/**
 * A mock-mode source answers a synchronization's fetch from its configuration.
 *
 * The registry gateway and the channel adapters already honour a source's
 * `configuration.mock` / `configuration.mockResponse`; the synchronization
 * fetch did not, so a synchronization over a mock source always went out to
 * the network. These tests drive the real fetch and assert that a mock source
 * is answered from its canned body as one page, with no call made, and that
 * a live source still calls out.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2
 *
 * @spec openspec/changes/archive/2026-11-30-sync-fetch-honours-source-mock/specs/source-management/spec.md#requirement-a-mock-mode-source-shall-answer-a-synchronizations-fetch-from-its-configuration
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service;

use OCA\Integriq\Service\CallService;
use OCA\Integriq\Service\MappingService;
use OCA\Integriq\Service\ObjectService;
use OCA\Integriq\Service\SynchronizationLogService;
use OCA\Integriq\Service\Synchronization\ApiFetch;
use OCA\Integriq\Service\SynchronizationService;
use OCA\Integriq\Service\Tables\TablesSyncAdapter;
use OCA\Integriq\Tests\Helpers\ObjectServiceMockBuilder;
use OCA\OpenRegister\Db\ObjectEntity;
use OCP\IAppConfig;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use ReflectionMethod;

/**
 * The synchronization fetch of a mock-mode source.
 */
class SynchronizationMockSourceFetchTest extends TestCase {

	/**
	 * The service under test, with the given call service.
	 *
	 * @param CallService&MockObject $callService The call service double.
	 *
	 * @return SynchronizationService
	 */
	private function service(CallService $callService): SynchronizationService {
		$appConfig = $this->createMock(originalClassName: IAppConfig::class);
		$appConfig->method('hasKey')->willReturn(false);

		return new SynchronizationService(
			callService: $callService,
			mappingService: $this->createMock(originalClassName: MappingService::class),
			containerInterface: $this->createMock(originalClassName: ContainerInterface::class),
			orObjectService: ObjectServiceMockBuilder::make($this),
			objectService: $this->createMock(originalClassName: ObjectService::class),
			logger: $this->createMock(originalClassName: LoggerInterface::class),
			synchronizationLogService: $this->createMock(originalClassName: SynchronizationLogService::class),
			appConfig: $appConfig,
			approvalGate: $this->createMock(originalClassName: \OCA\Integriq\Service\SynchronizationApprovalGate::class),
			tablesSyncAdapter: $this->createMock(originalClassName: TablesSyncAdapter::class),
		);
	}//end service()

	/**
	 * Run the real fetchAllPages() for one source.
	 *
	 * @param SynchronizationService $service The service.
	 * @param array<string,mixed> $configuration The source's configuration.
	 *
	 * @return array The fetch result.
	 */
	private function fetch(SynchronizationService $service, array $configuration): array {
		$method = new ReflectionMethod(SynchronizationService::class, 'fetchAllPages');
		$method->setAccessible(true);

		$fetch = new ApiFetch(synchronization: ['id' => 'sync-1', 'sourceConfig' => ['resultsPosition' => 'results']], data: null);
		$fetch->source = ['id' => 'src-1', '_transient' => true, 'uuid' => 'src-1', 'configuration' => $configuration];
		$fetch->endpoint = 'https://example.invalid/records';
		$fetch->usesPagination = true;

		return $method->invoke($service, $fetch);
	}//end fetch()

	/**
	 * A mock source answers with its canned records as one page, and nothing is called.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/source-management/spec.md#scenario-a-synchronization-over-a-mock-source-reads-the-canned-records
	 */
	public function testAMockSourceAnswersFromItsConfigurationWithoutACall(): void {
		$callService = $this->createMock(originalClassName: CallService::class);
		$callService->expects($this->never())->method('call');

		$page = $this->fetch(
			service: $this->service(callService: $callService),
			configuration: ['mock' => true, 'mockResponse' => ['results' => [['id' => 'a', 'naam' => 'De Vries'], ['id' => 'b', 'naam' => 'Jansen']]]]
		);

		self::assertSame(expected: [['id' => 'a', 'naam' => 'De Vries'], ['id' => 'b', 'naam' => 'Jansen']], actual: $page['objects']);
		self::assertTrue(condition: $page['complete']);
		self::assertSame(expected: 1, actual: $page['pagesFetched']);
	}//end testAMockSourceAnswersFromItsConfigurationWithoutACall()

	/**
	 * A source that stopped carrying every record answers an empty page, not a failed one.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/source-management/spec.md#scenario-a-mock-source-that-stopped-carrying-a-record
	 */
	public function testAnEmptyCannedAnswerIsAnEmptyPageNotAFailure(): void {
		$callService = $this->createMock(originalClassName: CallService::class);
		$callService->expects($this->never())->method('call');

		$page = $this->fetch(
			service: $this->service(callService: $callService),
			configuration: ['mock' => 'true', 'mockResponse' => ['results' => []]]
		);

		self::assertSame(expected: [], actual: $page['objects']);
		self::assertTrue(condition: $page['complete']);
		self::assertNull(actual: $page['failureReason']);
	}//end testAnEmptyCannedAnswerIsAnEmptyPageNotAFailure()

	/**
	 * A canned body written as a JSON string is read like an object one.
	 *
	 * @return void
	 */
	public function testACannedBodyGivenAsTextIsRead(): void {
		$callService = $this->createMock(originalClassName: CallService::class);
		$callService->expects($this->never())->method('call');

		$page = $this->fetch(
			service: $this->service(callService: $callService),
			configuration: ['mock' => true, 'mockResponse' => '{"results":[{"id":"a"}]}']
		);

		self::assertSame(expected: [['id' => 'a']], actual: $page['objects']);
	}//end testACannedBodyGivenAsTextIsRead()

	/**
	 * A source without the flag, or with it off, still calls out.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/source-management/spec.md#scenario-removing-the-mock-flag-restores-the-real-upstream-call
	 * @spec openspec/specs/source-management/spec.md#scenario-a-live-source-is-still-called
	 */
	public function testALiveSourceStillCallsOut(): void {
		$callLog = new ObjectEntity();
		$callLog->setObject(
			[
				'statusCode' => 200,
				'response' => ['statusCode' => 200, 'headers' => [], 'body' => '{"results":[{"id":"live"}]}'],
			]
		);
		$callService = $this->createMock(originalClassName: CallService::class);
		$callService->expects($this->atLeastOnce())->method('call')->willReturn($callLog);

		$service = $this->service(callService: $callService);
		$method = new ReflectionMethod(SynchronizationService::class, 'fetchAllPages');
		$method->setAccessible(true);
		$fetch = new ApiFetch(synchronization: ['id' => 'sync-1', 'sourceConfig' => ['resultsPosition' => 'results']], data: null);
		$fetch->source = [
			'id'            => 'src-1',
			'_transient'    => true,
			'uuid'          => 'src-1',
			'configuration' => ['mock' => false, 'mockResponse' => ['results' => [['id' => 'canned']]]],
		];
		$fetch->endpoint = 'https://example.invalid/records';
		$fetch->usesPagination = false;
		$page = $method->invoke($service, $fetch);

		self::assertSame(expected: [['id' => 'live']], actual: $page['objects']);
	}//end testALiveSourceStillCallsOut()

	/**
	 * Removing the flag, even with the canned body left behind, makes the fetch call the upstream again.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/source-management/spec.md#scenario-removing-the-mock-flag-restores-the-real-upstream-call
	 */
	public function testRemovingTheMockFlagRestoresTheRealCall(): void {
		$callLog = new ObjectEntity();
		$callLog->setObject(
			[
				'statusCode' => 200,
				'response' => ['statusCode' => 200, 'headers' => [], 'body' => '{"results":[{"id":"upstream"}]}'],
			]
		);
		$callService = $this->createMock(originalClassName: CallService::class);
		$callService->expects($this->atLeastOnce())->method('call')->willReturn($callLog);

		$method = new ReflectionMethod(SynchronizationService::class, 'fetchAllPages');
		$method->setAccessible(true);
		$fetch = new ApiFetch(synchronization: ['id' => 'sync-1', 'sourceConfig' => ['resultsPosition' => 'results']], data: null);
		$fetch->source = ['id' => 'src-1', '_transient' => true, 'uuid' => 'src-1', 'configuration' => ['mockResponse' => ['results' => [['id' => 'canned']]]]];
		$fetch->endpoint = 'https://example.invalid/records';
		$fetch->usesPagination = false;
		$page = $method->invoke($this->service(callService: $callService), $fetch);

		self::assertSame(expected: [['id' => 'upstream']], actual: $page['objects']);
	}//end testRemovingTheMockFlagRestoresTheRealCall()
}//end class
