<?php

/**
 * Unit tests for RepositoryPoll.
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @category Tests
 * @package  OCA\Integriq\Tests\Unit\Service\IssueTrackerSync
 * @author   Conduction B.V. <info@conduction.nl>
 * @license  EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 * @link     https://www.integriq.app
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\IssueTrackerSync;

use OCA\Integriq\Service\IssueTrackerSync\InboundIssueSync;
use OCA\Integriq\Service\IssueTrackerSync\IssueSyncConfig;
use OCA\Integriq\Service\IssueTrackerSync\IssueTrackerAdapter;
use OCA\Integriq\Service\IssueTrackerSync\PollCursors;
use OCA\Integriq\Service\IssueTrackerSync\PollScope;
use OCA\Integriq\Service\IssueTrackerSync\RepositoryPoll;
use OCA\Integriq\Service\IssueTrackerSync\RequestBudgetPaused;
use OCA\Integriq\Service\IssueTrackerSync\TrackerIssue;
use OCP\IAppConfig;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use ReflectionClass;
use RuntimeException;

/**
 * One poll of one repository: what it fetches, how it reports, and where its cursor moves.
 *
 * The issues used here are out of the configured scope, so the real InboundIssueSync answers
 * "out-of-scope" without touching its store; the poll's own bookkeeping is what is under test.
 *
 * @covers \OCA\Integriq\Service\IssueTrackerSync\RepositoryPoll
 */
class RepositoryPollTest extends TestCase {

	private const NOW = 1798761600;

	/**
	 * The stored cursors, as the app config holds them.
	 *
	 * @var array<string, string>
	 */
	private array $stored = [];

	/**
	 * The tracker adapter.
	 *
	 * @var IssueTrackerAdapter&MockObject
	 */
	private IssueTrackerAdapter $adapter;

	/**
	 * The class under test.
	 *
	 * @var RepositoryPoll
	 */
	private RepositoryPoll $poll;

	/**
	 * Build the poll over a cursor store backed by an in-memory app config.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		$appConfig = $this->createMock(IAppConfig::class);
		$appConfig->method('getValueString')->willReturnCallback(
			fn (string $app, string $key, string $default = ''): string => ($this->stored[$key] ?? $default)
		);
		$appConfig->method('setValueString')->willReturnCallback(
			function (string $app, string $key, string $value): bool {
				$this->stored[$key] = $value;
				return true;
			}
		);

		$inbound       = (new ReflectionClass(InboundIssueSync::class))->newInstanceWithoutConstructor();
		$this->adapter = $this->createMock(IssueTrackerAdapter::class);
		$this->poll    = new RepositoryPoll(
			inbound: $inbound,
			cursors: new PollCursors(appConfig: $appConfig),
			logger: $this->createMock(LoggerInterface::class)
		);
	}//end setUp()

	/**
	 * A poll scope over the mocked adapter.
	 *
	 * @param array<string, mixed> $config The configuration values.
	 *
	 * @return PollScope
	 */
	private function scope(array $config=[]): PollScope {
		return new PollScope(adapter: $this->adapter, config: new IssueSyncConfig(values: $config), now: self::NOW);
	}//end scope()

	/**
	 * An issue of another repository, so it is out of scope.
	 *
	 * @param int    $number    The issue number.
	 * @param string $updatedAt When it last changed.
	 *
	 * @return TrackerIssue
	 */
	private function issue(int $number, string $updatedAt): TrackerIssue {
		return new TrackerIssue(values: ['repository' => 'acme/app', 'number' => $number, 'updatedAt' => $updatedAt]);
	}//end issue()

	/**
	 * The cursor stored for a repository.
	 *
	 * @param string $repository The repository.
	 *
	 * @return string|null
	 */
	private function cursorOf(string $repository): ?string {
		$cursors = new PollCursors(appConfig: $this->createConfiguredMock(IAppConfig::class, ['getValueString' => ($this->stored[PollCursors::APP_CONFIG_KEY] ?? '{}')]));
		return $cursors->get(repository: $repository);
	}//end cursorOf()

	/**
	 * Every fetched issue is counted by outcome and the cursor moves to the newest change.
	 *
	 * @return void
	 */
	public function testThePollCountsOutcomesAndMovesTheCursorToTheNewestChange(): void {
		$this->adapter->expects($this->once())->method('listChangedSince')->with('acme/app', null)->willReturn(
			[$this->issue(1, '2026-12-01T10:00:00Z'), $this->issue(2, '2026-12-03T10:00:00Z'), $this->issue(3, '2026-12-02T10:00:00Z')]
		);

		$report = $this->poll->run(scope: $this->scope(), repository: 'acme/app');

		$this->assertSame(RepositoryPoll::POLLED, $report['result']);
		$this->assertSame(3, $report['fetched']);
		$this->assertSame(['out-of-scope' => 3], $report['outcomes']);
		$this->assertSame('2026-12-03T10:00:00Z', $report['cursor']);
		$this->assertNull($report['reason']);
		$this->assertSame('2026-12-03T10:00:00Z', $this->cursorOf('acme/app'));
	}//end testThePollCountsOutcomesAndMovesTheCursorToTheNewestChange()

	/**
	 * A later poll asks only for changes since the stored cursor.
	 *
	 * @return void
	 */
	public function testALaterPollAsksSinceTheStoredCursor(): void {
		$this->stored[PollCursors::APP_CONFIG_KEY] = json_encode(['acme/app' => '2026-11-30T00:00:00Z']);
		$this->adapter->expects($this->once())->method('listChangedSince')->with('acme/app', '2026-11-30T00:00:00Z')->willReturn([]);
		$this->adapter->expects($this->never())->method('listAll');

		$report = $this->poll->run(scope: $this->scope(['backfillClosed' => true]), repository: 'acme/app');

		$this->assertSame(0, $report['fetched']);
		$this->assertSame('2026-11-30T00:00:00Z', $report['cursor']);
	}//end testALaterPollAsksSinceTheStoredCursor()

	/**
	 * A first poll that finds nothing starts the cursor at the poll's own time.
	 *
	 * @return void
	 */
	public function testAnEmptyFirstPollStartsTheCursorNow(): void {
		$this->adapter->method('listChangedSince')->willReturn([]);

		$report = $this->poll->run(scope: $this->scope(), repository: 'acme/app');

		$this->assertSame(gmdate('Y-m-d\TH:i:s\Z', self::NOW), $report['cursor']);
		$this->assertSame(gmdate('Y-m-d\TH:i:s\Z', self::NOW), $this->cursorOf('acme/app'));
	}//end testAnEmptyFirstPollStartsTheCursorNow()

	/**
	 * The first poll of a backfilling configuration lists every issue, closed ones included.
	 *
	 * @return void
	 */
	public function testTheFirstBackfillPollListsEverything(): void {
		$this->adapter->expects($this->once())->method('listAll')->with('acme/app')->willReturn([$this->issue(1, '2026-10-01T00:00:00Z')]);
		$this->adapter->expects($this->never())->method('listChangedSince');

		$report = $this->poll->run(scope: $this->scope(['backfillClosed' => true]), repository: 'acme/app');

		$this->assertSame(1, $report['fetched']);
		$this->assertSame('2026-10-01T00:00:00Z', $report['cursor']);
	}//end testTheFirstBackfillPollListsEverything()

	/**
	 * A dry run keeps the cursor where it was.
	 *
	 * @return void
	 */
	public function testADryRunLeavesTheCursorAlone(): void {
		$this->adapter->method('listChangedSince')->willReturn([$this->issue(1, '2026-12-05T00:00:00Z')]);

		$report = $this->poll->run(scope: $this->scope(['dryRun' => true]), repository: 'acme/app');

		$this->assertSame(RepositoryPoll::POLLED, $report['result']);
		$this->assertNull($report['cursor']);
		$this->assertNull($this->cursorOf('acme/app'));
	}//end testADryRunLeavesTheCursorAlone()

	/**
	 * A spent request budget pauses the poll and keeps the cursor.
	 *
	 * @return void
	 */
	public function testASpentBudgetPausesThePoll(): void {
		$this->stored[PollCursors::APP_CONFIG_KEY] = json_encode(['acme/app' => '2026-11-30T00:00:00Z']);
		$this->adapter->method('listChangedSince')->willThrowException(new RequestBudgetPaused('rate limit reached'));

		$report = $this->poll->run(scope: $this->scope(), repository: 'acme/app');

		$this->assertSame(RepositoryPoll::PAUSED, $report['result']);
		$this->assertSame('rate limit reached', $report['reason']);
		$this->assertSame('2026-11-30T00:00:00Z', $report['cursor']);
		$this->assertSame(0, $report['fetched']);
		$this->assertSame([], $report['outcomes']);
	}//end testASpentBudgetPausesThePoll()

	/**
	 * A listing that fails reports the failure by class and moves nothing.
	 *
	 * @return void
	 */
	public function testAFailedListingIsReportedByClass(): void {
		$this->adapter->method('listChangedSince')->willThrowException(new RuntimeException('secret detail'));

		$report = $this->poll->run(scope: $this->scope(), repository: 'acme/app');

		$this->assertSame(RepositoryPoll::FAILED, $report['result']);
		$this->assertSame(RuntimeException::class, $report['reason']);
		$this->assertNull($report['cursor']);
		$this->assertNull($this->cursorOf('acme/app'));
	}//end testAFailedListingIsReportedByClass()
}//end class
