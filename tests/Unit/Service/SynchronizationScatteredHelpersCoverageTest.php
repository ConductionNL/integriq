<?php

/**
 * Unit tests for small private guards of SynchronizationService.
 *
 * Covers the early-return branches of the pagination, JSONL, ZGW, contract
 * claim and file-fetch slot helpers.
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
use OCA\Integriq\Service\Synchronization\ExternSyncRun;
use OCA\Integriq\Service\Synchronization\FileFetchRun;
use OCA\Integriq\Service\Synchronization\PagedFetch;
use OCA\Integriq\Service\SynchronizationApprovalGate;
use OCA\Integriq\Service\SynchronizationLogService;
use OCA\Integriq\Service\SynchronizationService;
use OCA\Integriq\Tests\Helpers\ObjectServiceMockBuilder;
use OCP\IAppConfig;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use ReflectionClass;
use ReflectionMethod;
use ReflectionProperty;

/**
 * Early-return guards of the synchronization engine.
 */
#[CoversClass(\OCA\Integriq\Service\SynchronizationService::class)]
class SynchronizationScatteredHelpersCoverageTest extends TestCase {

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
		$this->service = new SynchronizationService(
			$this->createMock(CallService::class),
			$this->createMock(MappingService::class),
			$this->createMock(ContainerInterface::class),
			ObjectServiceMockBuilder::make($this),
			$this->createMock(ObjectService::class),
			$this->createMock(LoggerInterface::class),
			$this->createMock(SynchronizationLogService::class),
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
	private function call(string $method, array $args=[]): mixed {
		return (new ReflectionMethod(SynchronizationService::class, $method))->invokeArgs($this->service, $args);
	}//end call()

	/**
	 * Set a private property of the service.
	 *
	 * @param string $name  The property.
	 * @param mixed  $value The value.
	 *
	 * @return void
	 */
	private function setProp(string $name, mixed $value): void {
		(new ReflectionProperty(SynchronizationService::class, $name))->setValue($this->service, $value);
	}//end setProp()

	/**
	 * An unknown mutation type matches no related-object trigger.
	 *
	 * @return void
	 */
	public function testUnknownMutationTypeMatchesNothing(): void {
		$this->assertSame([], $this->call('findAllByRelatedObjectTrigger', ['register' => 1, 'schema' => 2, 'mutationType' => 'patch']));
	}//end testUnknownMutationTypeMatchesNothing()

	/**
	 * An empty page has no next page.
	 *
	 * @return void
	 */
	public function testEmptyResultHasNoNextPage(): void {
		$this->assertNull(
			$this->call(
				'getNextPageInfo',
				['run' => new PagedFetch(source: [], synchronization: []), 'result' => []]
			)
		);
	}//end testEmptyResultHasNoNextPage()

	/**
	 * A non-positive maxPages leaves the known last page as the ceiling; a positive one caps it.
	 *
	 * @return void
	 */
	public function testPrefetchCeiling(): void {
		$this->setProp('lastPageFromLink', 40);
		$this->assertSame(40, $this->call('prefetchCeiling', ['sourceConfig' => ['maxPages' => 0]]));
		$this->assertSame(5, $this->call('prefetchCeiling', ['sourceConfig' => ['maxPages' => 5]]));
	}//end testPrefetchCeiling()

	/**
	 * Without a synchronization id no last page is predicted.
	 *
	 * @return void
	 */
	public function testPredictLastPageNeedsASynchronizationId(): void {
		$this->assertNull($this->call('predictLastPage', ['synchronization' => [], 'sourceConfig' => ['pageSize' => 10]]));
	}//end testPredictLastPageNeedsASynchronizationId()

	/**
	 * A non-array query yields no page size.
	 *
	 * @return void
	 */
	public function testResolvePageSizeRejectsScalarQuery(): void {
		$this->assertNull($this->call('resolvePageSize', ['sourceConfig' => ['query' => 'limit=5']]));
		$this->assertSame(7, $this->call('resolvePageSize', ['sourceConfig' => ['pageSize' => '7']]));
	}//end testResolvePageSizeRejectsScalarQuery()

	/**
	 * A non-positive JSONL page size falls back to the default; a positive one is kept.
	 *
	 * @return void
	 */
	public function testJsonLinesBatchSize(): void {
		$default = (new ReflectionClass(SynchronizationService::class))->getConstant('DEFAULT_JSONL_BATCH_SIZE');
		$this->assertSame($default, $this->call('jsonLinesBatchSize', ['sourceConfig' => ['pageSize' => 0], 'isTest' => false]));
		$this->assertSame(25, $this->call('jsonLinesBatchSize', ['sourceConfig' => ['pageSize' => 25], 'isTest' => false]));
		$this->assertSame(1, $this->call('jsonLinesBatchSize', ['sourceConfig' => ['pageSize' => 25], 'isTest' => true]));
	}//end testJsonLinesBatchSize()

	/**
	 * A failed JSONL batch carries a string version, and drops a non-string one.
	 *
	 * @return void
	 */
	public function testFailedJsonLinesBatchVersion(): void {
		$batch = $this->call('failedJsonLinesBatch', ['page' => 3, 'reason' => 'boom', 'version' => 'v9', 'pagesFetched' => 2]);
		$this->assertSame(
			['objects' => [], 'complete' => false, 'failureReason' => 'boom', 'pagesFetched' => 2, 'resumePage' => 3, 'sourceVersion' => 'v9'],
			$batch
		);
		$this->assertNull($this->call('failedJsonLinesBatch', ['page' => 1, 'version' => 12])['sourceVersion']);
	}//end testFailedJsonLinesBatchVersion()

	/**
	 * The case identificatie is read, trimmed, from the configured field.
	 *
	 * @return void
	 */
	public function testZgwCaseIdentificatie(): void {
		$this->assertSame('Z-1', $this->call('zgwCaseIdentificatie', ['zgw' => ['zaakIdentificatieField' => 'case'], 'document' => ['case' => '  Z-1 ']]));
		$this->assertSame('', $this->call('zgwCaseIdentificatie', ['zgw' => [], 'document' => ['case' => 'Z-1']]));
	}//end testZgwCaseIdentificatie()

	/**
	 * A filled scalar wins over the fallback; blank text does not.
	 *
	 * @return void
	 */
	public function testFilledOr(): void {
		$this->assertSame('42', $this->call('filledOr', ['value' => 42, 'fallback' => 'x']));
		$this->assertSame('x', $this->call('filledOr', ['value' => '  ', 'fallback' => 'x']));
		$this->assertSame('x', $this->call('filledOr', ['value' => ['a'], 'fallback' => 'x']));
	}//end testFilledOr()

	/**
	 * A claim that never recorded its check time is stale; a fresh one is not.
	 *
	 * @return void
	 */
	public function testContractClaimIsStale(): void {
		$this->assertTrue($this->call('contractClaimIsStale', ['contract' => []]));
		$this->assertTrue($this->call('contractClaimIsStale', ['contract' => ['sourceLastChecked' => '']]));
		$this->assertFalse($this->call('contractClaimIsStale', ['contract' => ['sourceLastChecked' => (new \DateTime())->format(DATE_ATOM)]]));
	}//end testContractClaimIsStale()

	/**
	 * Buffered rows are counted across every group.
	 *
	 * @return void
	 */
	public function testCountBufferedTargetRows(): void {
		$this->setProp('targetWriteBuffer', ['a' => ['rows' => [1, 2]], 'b' => ['rows' => [3]], 'c' => []]);
		$this->assertSame(3, $this->call('countBufferedTargetRows'));
	}//end testCountBufferedTargetRows()

	/**
	 * A run that already carries its source returns it without a lookup.
	 *
	 * @return void
	 */
	public function testFilePickupSourcePrefersTheRunSource(): void {
		$run = (new ReflectionClass(ExternSyncRun::class))->newInstanceWithoutConstructor();
		$run->source = ['uuid' => 'src-1'];
		$this->assertSame(['uuid' => 'src-1'], $this->call('filePickupSource', ['run' => $run]));
	}//end testFilePickupSourcePrefersTheRunSource()

	/**
	 * Releasing unsettled slots frees their bytes, clamps the total at zero and removes the temp files.
	 *
	 * @return void
	 */
	public function testReleaseUnsettledFileFetches(): void {
		$sink = tempnam(sys_get_temp_dir(), 'iq-slot-');
		$run = (new ReflectionClass(FileFetchRun::class))->newInstanceWithoutConstructor();
		$run->inFlightBytes = 5;
		$run->inFlightSize = [0 => 10, 1 => 3];
		$run->released = [0 => ['sinkPath' => $sink]];

		$this->call('releaseUnsettledFileFetches', ['run' => $run]);

		$this->assertSame(0, $run->inFlightBytes);
		$this->assertSame([], $run->released);
		$this->assertSame([1 => 3], $run->inFlightSize);
		$this->assertFileDoesNotExist($sink);

		// A slot that never reserved a file is a no-op.
		$this->call('releaseFetchSlot', ['run' => $run, 'slot' => 7]);
		$this->assertSame([1 => 3], $run->inFlightSize);
	}//end testReleaseUnsettledFileFetches()
}//end class
