<?php

/**
 * A source that refused a page closes the run as failed, never as a 'Success' that found nothing.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service
 *
 * @author    Conduction Development Team <dev@conductio.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git-id>
 *
 * @link https://conduction.nl
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service;

use OCA\Integriq\Service\Synchronization\ExternSyncRun;
use OCA\Integriq\Service\SynchronizationLogService;
use OCA\Integriq\Service\SynchronizationRunLog;
use OCA\Integriq\Service\SynchronizationRunProgressService;
use OCA\Integriq\Service\SynchronizationService;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;

/**
 * Live (6 Dec 2026): a WooCommerce fetch answered 400 and the run closed as 'Success', found 0.
 *
 * @spec openspec/specs/synchronization-engine/spec.md#requirement-fetch-completeness-tracking-during-source-pagination-req-009
 */
class SynchronizationRefusedFetchTest extends TestCase {

	/**
	 * The terminal status the progress record was given.
	 *
	 * @var array<int, array{status: string, message: ?string}>
	 */
	private array $finished = [];

	/**
	 * Close a run whose fetch ended with the given completeness.
	 *
	 * @param array $fetchInfo The run's fetch completeness.
	 *
	 * @return array{0: string, 1: SynchronizationRunLog} The trace status and the closed log.
	 */
	private function close(array $fetchInfo): array {
		$engine = (new ReflectionClass(SynchronizationService::class))->newInstanceWithoutConstructor();

		$logs = $this->createMock(originalClassName: SynchronizationLogService::class);
		$logs->method('update')->willReturnArgument(0);

		$progress = $this->createMock(originalClassName: SynchronizationRunProgressService::class);
		$progress->method('finish')->willReturnCallback(
			function (string $status, array $counters=[], ?string $message=null): void {
				$this->finished[] = ['status' => $status, 'message' => $message];
			}
		);

		(function (SynchronizationLogService $logs, SynchronizationRunProgressService $progress): void {
			$this->synchronizationLogService = $logs;
			$this->runProgressService = $progress;
			$this->successRetention = 3600;
		})->call($engine, $logs, $progress);

		$run = new ExternSyncRun();
		$run->log = (new SynchronizationRunLog())->hydrate(
			object: ['result' => ['objects' => ['found' => 0, 'created' => 0, 'updated' => 0, 'deleted' => 0, 'invalid' => 0]]]
		);
		$run->fetchInfo = $fetchInfo;

		$status = (new ReflectionMethod(SynchronizationService::class, 'closeExternRun'))->invoke($engine, $run, microtime(true));

		return [$status, $run->log];
	}//end close()

	/**
	 * A first page answered 400: the run fails and says what the source answered.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/synchronization-engine/spec.md#scenario-a-refused-page-closes-the-run-as-failed-not-as-a-success-that-found-nothing
	 */
	public function testARefusedFirstPageFailsTheRun(): void {
		[$status, $log] = $this->close(
			fetchInfo: ['complete' => false, 'pagesFetched' => 1, 'failureReason' => 'page_fetch_failed', 'failureStatus' => 400]
		);

		$this->assertSame(expected: 'failed', actual: $status);
		$this->assertSame(expected: 'Source fetch failed: the source answered HTTP 400. Nothing was read.', actual: $log->getMessage());
		$this->assertSame(expected: 400, actual: $log->getResult()['fetch']['status']);
		$this->assertFalse(condition: $log->getResult()['fetch']['complete']);
		$this->assertSame(expected: [['status' => 'failed', 'message' => $log->getMessage()]], actual: $this->finished);
	}//end testARefusedFirstPageFailsTheRun()

	/**
	 * A later page that got no answer: the run fails and names the pages read before it.
	 *
	 * @return void
	 */
	public function testAPageWithoutAnswerAfterTwoPagesFailsTheRun(): void {
		[$status, $log] = $this->close(
			fetchInfo: ['complete' => false, 'pagesFetched' => 3, 'failureReason' => 'page_fetch_failed', 'failureStatus' => null]
		);

		$this->assertSame(expected: 'failed', actual: $status);
		$this->assertSame(
			expected: 'Source fetch failed: the source did not answer after 2 pages. The objects read before it were synchronized; nothing was deleted.',
			actual: $log->getMessage()
		);
	}//end testAPageWithoutAnswerAfterTwoPagesFailsTheRun()

	/**
	 * A complete fetch, or one stopped by a page cap, still closes as a success.
	 *
	 * @return void
	 */
	public function testACompleteOrCappedFetchStillSucceeds(): void {
		foreach ([null, 'max_pages_reached'] as $reason) {
			[$status, $log] = $this->close(
				fetchInfo: ['complete' => ($reason === null), 'pagesFetched' => 2, 'failureReason' => $reason]
			);

			$this->assertSame(expected: 'success', actual: $status);
			$this->assertSame(expected: 'Success', actual: $log->getMessage());
			$this->assertArrayNotHasKey(key: 'fetch', array: $log->getResult());
		}
	}//end testACompleteOrCappedFetchStillSucceeds()
}//end class
