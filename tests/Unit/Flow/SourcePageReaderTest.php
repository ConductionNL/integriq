<?php

/**
 * Tests for SourcePageReader, the page loop of a source-paginate step.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Flow
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * @link https://www.integriq.nl
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Flow;

use OCA\Integriq\Flow\FlowNodeException;
use OCA\Integriq\Flow\SourcePageReader;
use OCA\Integriq\Flow\SourcePaginateRead;
use OCA\Integriq\Service\SynchronizationServiceInterface;
use OCA\OpenRegister\Service\Flow\FlowPageCursor;
use OCA\OpenRegister\Service\Flow\FlowSuspension;
use OCP\IL10N;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;

/**
 * Reading every page follows the source's next cursor up to the page limit and says whether
 * the read was whole; reading one page moves the flow's page cursor and turns a failed page,
 * a failed fetch or a rate limit into the step's error or suspension.
 *
 * @spec openspec/specs/flow-sync-steps/spec.md#requirement-a-flow-advances-the-incremental-cursor-only-after-a-successful-run-req-fng-001
 */
final class SourcePageReaderTest extends TestCase {
	/**
	 * The synchronization lookup.
	 *
	 * @var SynchronizationServiceInterface&MockObject
	 */
	private SynchronizationServiceInterface&MockObject $service;

	/**
	 * The logger.
	 *
	 * @var LoggerInterface&MockObject
	 */
	private LoggerInterface&MockObject $logger;

	/**
	 * The reader under test.
	 *
	 * @var SourcePageReader
	 */
	private SourcePageReader $reader;

	/**
	 * Build the reader over mocked collaborators.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		$this->service = $this->createMock(SynchronizationServiceInterface::class);
		$this->logger  = $this->createMock(LoggerInterface::class);
		$l10n          = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnCallback(
			static fn (string $text, array $parameters=[]): string => vsprintf(preg_replace('/%\d\$s/', '%s', $text), $parameters)
		);

		$this->reader = new SourcePageReader(service: $this->service, l10n: $l10n, logger: $this->logger);
	}//end setUp()

	/**
	 * A read of the synchronization `sync-1`, with an optional page cursor.
	 *
	 * @param FlowPageCursor|null $cursor The flow's page cursor.
	 *
	 * @return SourcePaginateRead
	 */
	private static function read(?FlowPageCursor $cursor=null): SourcePaginateRead {
		return new SourcePaginateRead(
			reference: 'sync-1',
			pageSize: 50,
			maxPages: 10,
			outputKey: 'records',
			stepId: 'step-1',
			context: [],
			cursor: $cursor
		);
	}//end read()

	/**
	 * Every page follows the next cursor until the source has none, and the read is whole.
	 *
	 * @return void
	 */
	public function testEveryPageFollowsTheNextCursorUntilTheEnd(): void {
		$this->service->expects(self::exactly(2))
			->method('fetchSourcePage')
			->willReturnCallback(
				static function (array $synchronization, ?array $cursor): array {
					if ($cursor === null) {
						return ['objects' => [['id' => 1], ['id' => 2]], 'page' => 1, 'next' => ['page' => 2]];
					}

					self::assertSame(['page' => 2], $cursor);

					return ['objects' => [['id' => 3]], 'page' => 2, 'next' => []];
				}
			);

		$result = $this->reader->readEveryPage(synchronization: [], read: self::read());

		self::assertSame(
			[
				['objects' => [['id' => 1], ['id' => 2]], 'page' => 1],
				['objects' => [['id' => 3]], 'page' => 2],
			],
			$result['pages']
		);
		self::assertSame(['complete' => true, 'pagesFetched' => 2, 'failureReason' => null], $result['fetchInfo']);
	}//end testEveryPageFollowsTheNextCursorUntilTheEnd()

	/**
	 * A next page past the source's page limit leaves the read incomplete.
	 *
	 * @return void
	 */
	public function testANextPagePastThePageLimitLeavesTheReadIncomplete(): void {
		$this->service->expects(self::once())
			->method('fetchSourcePage')
			->willReturn(['objects' => [['id' => 1]], 'page' => 1, 'next' => ['page' => 2]]);

		$result = $this->reader->readEveryPage(synchronization: ['sourceConfig' => ['maxPages' => 1]], read: self::read());

		self::assertCount(1, $result['pages']);
		self::assertSame(['complete' => false, 'pagesFetched' => 1, 'failureReason' => 'max_pages_reached'], $result['fetchInfo']);
	}//end testANextPagePastThePageLimitLeavesTheReadIncomplete()

	/**
	 * A failed page stops the read, is left out of the pages, and records its status.
	 *
	 * @return void
	 */
	public function testAFailedPageStopsTheReadAndRecordsItsStatus(): void {
		$this->service->expects(self::exactly(2))
			->method('fetchSourcePage')
			->willReturnOnConsecutiveCalls(
				['objects' => [['id' => 1]], 'page' => 1, 'next' => ['page' => 2]],
				['objects' => [], 'page' => 2, 'failed' => true, 'status' => 503, 'next' => ['page' => 3]]
			);

		$result = $this->reader->readEveryPage(synchronization: [], read: self::read());

		self::assertSame([['objects' => [['id' => 1]], 'page' => 1]], $result['pages']);
		self::assertSame(
			['complete' => false, 'pagesFetched' => 2, 'failureReason' => 'page_fetch_failed', 'failureStatus' => 503],
			$result['fetchInfo']
		);
	}//end testAFailedPageStopsTheReadAndRecordsItsStatus()

	/**
	 * A page the source marks with a failure reason keeps its objects and makes the read incomplete.
	 *
	 * @return void
	 */
	public function testAPageWithAFailureReasonMakesTheReadIncomplete(): void {
		$this->service->method('fetchSourcePage')
			->willReturn(['objects' => [['id' => 1]], 'page' => 1, 'failureReason' => 'invalid_json']);

		$result = $this->reader->readEveryPage(synchronization: [], read: self::read());

		self::assertCount(1, $result['pages']);
		self::assertSame(['complete' => false, 'pagesFetched' => 1, 'failureReason' => 'invalid_json'], $result['fetchInfo']);
	}//end testAPageWithAFailureReasonMakesTheReadIncomplete()

	/**
	 * A source whose results are one object is read as a list of that object.
	 *
	 * @return void
	 */
	public function testASingleObjectResultIsReadAsAList(): void {
		$this->service->method('fetchSourcePage')
			->willReturn(['objects' => ['id' => 7, 'name' => 'Eén'], 'page' => 1]);

		$result = $this->reader->readEveryPage(
			synchronization: ['sourceConfig' => ['resultsPosition' => '_object']],
			read: self::read()
		);

		self::assertSame([['id' => 7, 'name' => 'Eén']], $result['pages'][0]['objects']);
	}//end testASingleObjectResultIsReadAsAList()

	/**
	 * Without a page cursor, one-page reading reads nothing.
	 *
	 * @return void
	 */
	public function testOnePageWithoutACursorReadsNothing(): void {
		$this->service->expects(self::never())->method('fetchSourcePage');

		self::assertSame(
			['pages' => [], 'fetchInfo' => ['pagesFetched' => 0]],
			$this->reader->readOnePage(synchronization: [], read: self::read())
		);
	}//end testOnePageWithoutACursorReadsNothing()

	/**
	 * A page with a next page moves the cursor on and says the read continues.
	 *
	 * @return void
	 */
	public function testOnePageWithANextPageContinues(): void {
		$cursor = new FlowPageCursor(current: ['page' => 3]);
		$this->service->expects(self::once())
			->method('fetchSourcePage')
			->with([], ['page' => 3])
			->willReturn(['objects' => [['id' => 9]], 'page' => 3, 'next' => ['page' => 4]]);

		$result = $this->reader->readOnePage(synchronization: [], read: self::read(cursor: $cursor));

		self::assertSame([['objects' => [['id' => 9]], 'page' => 3]], $result['pages']);
		self::assertSame(['complete' => false, 'pagesFetched' => 1, 'failureReason' => 'read_continues'], $result['fetchInfo']);
		self::assertSame(['page' => 4], $cursor->nextCursor());
	}//end testOnePageWithANextPageContinues()

	/**
	 * The last page completes the read and ends the cursor.
	 *
	 * @return void
	 */
	public function testTheLastPageCompletesTheRead(): void {
		$cursor = new FlowPageCursor(current: ['page' => 4]);
		$this->service->method('fetchSourcePage')->willReturn(['objects' => [], 'page' => 4]);

		$result = $this->reader->readOnePage(synchronization: [], read: self::read(cursor: $cursor));

		self::assertSame(['complete' => true, 'pagesFetched' => 1, 'failureReason' => null], $result['fetchInfo']);
		self::assertTrue($cursor->answered());
		self::assertFalse($cursor->hasNext());
	}//end testTheLastPageCompletesTheRead()

	/**
	 * A failed page ends the cursor and fails the step with a page error.
	 *
	 * @return void
	 */
	public function testAFailedOnePageEndsTheCursorAndFails(): void {
		$cursor = new FlowPageCursor(current: ['page' => 2]);
		$this->service->method('fetchSourcePage')
			->willReturn(['objects' => [], 'page' => 2, 'failed' => true, 'status' => 500, 'next' => ['page' => 3]]);

		try {
			$this->reader->readOnePage(synchronization: [], read: self::read(cursor: $cursor));
			self::fail('A failed page must fail the step.');
		} catch (FlowNodeException $exception) {
			self::assertSame(
				['kind' => 'page', 'synchronization' => 'sync-1', 'page' => 2, 'status' => 500],
				$exception->getDetails()
			);
			self::assertStringContainsString('status 500', $exception->getMessage());
		}

		self::assertTrue($cursor->answered());
		self::assertFalse($cursor->hasNext());
	}//end testAFailedOnePageEndsTheCursorAndFails()

	/**
	 * A fetch that throws ends the cursor and fails the step with a fetch error.
	 *
	 * @return void
	 */
	public function testAThrowingFetchEndsTheCursorAndFails(): void {
		$cursor = new FlowPageCursor(current: ['page' => 1]);
		$this->service->method('fetchSourcePage')->willThrowException(new RuntimeException('connection refused'));

		try {
			$this->reader->readOnePage(synchronization: [], read: self::read(cursor: $cursor));
			self::fail('A throwing fetch must fail the step.');
		} catch (FlowNodeException $exception) {
			self::assertSame(['kind' => 'fetch', 'synchronization' => 'sync-1'], $exception->getDetails());
			self::assertStringContainsString('connection refused', $exception->getMessage());
			self::assertInstanceOf(RuntimeException::class, $exception->getPrevious());
		}

		self::assertTrue($cursor->answered());
		self::assertFalse($cursor->hasNext());
	}//end testAThrowingFetchEndsTheCursorAndFails()

	/**
	 * A rate-limited fetch suspends the run instead of failing the step, and logs it.
	 *
	 * @return void
	 */
	public function testARateLimitedFetchSuspendsTheRun(): void {
		$this->service->method('fetchSourcePage')->willThrowException(new TooManyRequestsHttpException(retryAfter: 30));
		$this->logger->expects(self::once())->method('info');

		$this->expectException(FlowSuspension::class);

		$this->reader->readEveryPage(synchronization: [], read: self::read());
	}//end testARateLimitedFetchSuspendsTheRun()
}//end class
