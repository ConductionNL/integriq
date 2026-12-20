<?php

/**
 * Hashes, reconciliation and echoes across both legs of the issue-tracker sync.
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\IssueTrackerSync;

use OCA\Integriq\Service\IssueTrackerSync\FieldReconciler;
use OCA\Integriq\Service\IssueTrackerSync\InboundIssueSync;
use OCA\Integriq\Service\IssueTrackerSync\InboundOutcome;
use OCA\Integriq\Service\IssueTrackerSync\IssueCaseFields;
use OCA\Integriq\Service\IssueTrackerSync\IssueCaseMapper;
use OCA\Integriq\Service\IssueTrackerSync\IssueCaseStore;
use OCA\Integriq\Service\IssueTrackerSync\IssueSyncConfig;
use OCA\Integriq\Service\IssueTrackerSync\IssueSyncState;
use OCA\Integriq\Service\IssueTrackerSync\IssueTrackerAdapter;
use OCA\Integriq\Service\IssueTrackerSync\OutboundIssueSync;
use OCA\Integriq\Service\IssueTrackerSync\OutboundTarget;
use OCA\Integriq\Service\IssueTrackerSync\ProcessedDeliveries;
use OCA\Integriq\Service\IssueTrackerSync\TrackerIssue;
use OCP\ICacheFactory;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * One case and one issue, synced once at 09:00, then changed on either or both sides.
 *
 * @spec openspec/changes/archive/2026-12-20-issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-the-later-write-wins-per-field-and-the-loser-is-kept-req-its-006
 * @spec openspec/changes/archive/2026-12-20-issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-the-sync-never-answers-its-own-writes-req-its-007
 */
final class IssueSyncStateTest extends TestCase {
	use SyncStateDoubles;

	private const REFERENCE = 'github:example-org/example-repo#42';

	/**
	 * The stored case, or null before the first sync.
	 *
	 * @var array<string, mixed>|null
	 */
	private ?array $case = null;

	/**
	 * How often the store saved.
	 *
	 * @var integer
	 */
	private int $saves = 0;

	/**
	 * The app-config values of the state.
	 *
	 * @var array<string, string>
	 */
	private array $values = [];

	/**
	 * The audit entries written.
	 *
	 * @var array<int, array<string, mixed>>
	 */
	private array $audits = [];

	/**
	 * The configuration.
	 *
	 * @param boolean $dryRun Whether to plan only.
	 *
	 * @return IssueSyncConfig
	 */
	private function config(bool $dryRun=false): IssueSyncConfig {
		return IssueSyncConfig::fromArray(data: ['repositories' => ['example-org/example-repo'], 'defaultCaseType' => 'conduction-issue', 'dryRun' => $dryRun]);
	}//end config()

	/**
	 * The issue with the given title, changed at the given time of 19 Dec 2026 (UTC).
	 *
	 * @param string $title The title.
	 * @param string $time  The time, `HH:MM`.
	 *
	 * @return TrackerIssue
	 */
	private function issue(string $title, string $time): TrackerIssue {
		return new TrackerIssue(
			values: [
				'repository' => 'example-org/example-repo',
				'number' => 42,
				'title' => $title,
				'body' => 'Body.',
				'state' => 'open',
				'labels' => ['bug'],
				'updatedAt' => '2026-12-19T'.$time.':00Z',
			]
		);
	}//end issue()

	/**
	 * The epoch of a time of 19 Dec 2026 (UTC).
	 *
	 * @param string $time `HH:MM`.
	 *
	 * @return integer
	 */
	private static function at(string $time): int {
		return (int) strtotime('2026-12-19T'.$time.':00Z');
	}//end at()

	/**
	 * The state over this test's in-memory values.
	 *
	 * @return IssueSyncState
	 */
	private function state(): IssueSyncState {
		return $this->syncState(values: $this->values, audits: $this->audits);
	}//end state()

	/**
	 * An inbound sync over the one stored case.
	 *
	 * @return InboundIssueSync
	 */
	private function inbound(): InboundIssueSync {
		$store = $this->createMock(originalClassName: IssueCaseStore::class);
		$store->method('findByReference')->willReturnCallback(fn (): ?array => $this->case);
		$store->method('save')->willReturnCallback(
			function (IssueSyncConfig $config, array $case): string {
				$this->saves++;
				$this->case = $case['fields'] + ['id' => 'case-1', '_updated' => 0];
				return 'case-1';
			}
		);

		return new InboundIssueSync(
			store: $store,
			mapper: new IssueCaseMapper(),
			deliveries: new ProcessedDeliveries(cacheFactory: $this->createMock(originalClassName: ICacheFactory::class)),
			state: $this->state()
		);
	}//end inbound()

	/**
	 * Sync the issue in at 09:00, then edit the case's title at the given time.
	 *
	 * @param string|null $caseTitle The case's new title, or null to leave the case alone.
	 * @param string      $time      When the case changed.
	 *
	 * @return void
	 */
	private function syncedAtNine(?string $caseTitle, string $time='09:00'): void {
		$this->inbound()->applyIssue(issue: $this->issue(title: 'Original', time: '09:00'), config: $this->config());
		$this->saves = 0;
		if ($caseTitle !== null) {
			$this->case['title'] = $caseTitle;
		}

		$this->case['_updated'] = self::at(time: $time);
	}//end syncedAtNine()

	/**
	 * Every app-config key the sync writes, a prefix and a sha1, fits Nextcloud's key limit: a
	 * longer one throws on the real AppConfig (the in-memory doubles do not check it).
	 *
	 * @return void
	 */
	public function testEveryAppConfigKeyFitsNextcloudsLimit(): void {
		foreach ([IssueSyncState::APP_CONFIG_PREFIX, IssueSyncState::PUBLISHED_CASE_PREFIX, IssueSyncState::CASE_ISSUE_PREFIX] as $prefix) {
			$key = $prefix.sha1('example-org/example-repo#42');
			$this->assertLessThanOrEqual(expected: IssueSyncState::MAX_KEY_LENGTH, actual: strlen($key), message: $prefix);
		}
	}//end testEveryAppConfigKeyFitsNextcloudsLimit()

	/**
	 * Scenario "Both sides edit the title": the later issue title wins on both, and the case's
	 * 10:00 title is on its audit trail.
	 *
	 * @return void
	 */
	public function testBothSidesEditTheTitleAndTheLaterIssueWins(): void {
		$this->syncedAtNine(caseTitle: 'Case title', time: '10:00');

		$outcome = $this->inbound()->applyIssue(issue: $this->issue(title: 'Issue title', time: '10:05'), config: $this->config());

		$this->assertSame(expected: InboundOutcome::UPDATED, actual: $outcome->result);
		$this->assertSame(expected: 'Issue title', actual: $this->case['title']);
		$this->assertCount(expectedCount: 1, haystack: $this->audits);
		$this->assertSame(expected: 'case-1', actual: $this->audits[0]['objectUuid']);
		$this->assertSame(expected: IssueSyncState::CONFLICT_ACTION, actual: $this->audits[0]['action']);
		$conflict = $this->audits[0]['context'];
		$this->assertSame(expected: 'title', actual: $conflict['field']);
		$this->assertSame(expected: 'case', actual: $conflict['lost']);
		$this->assertSame(expected: ['value' => 'Case title', 'at' => self::at(time: '10:00')], actual: $conflict['case']);
		$this->assertSame(expected: ['value' => 'Issue title', 'at' => self::at(time: '10:05')], actual: $conflict['issue']);
	}//end testBothSidesEditTheTitleAndTheLaterIssueWins()

	/**
	 * Both sides edited, the case later: the case keeps its title and the issue's is on the audit trail.
	 *
	 * @return void
	 */
	public function testALaterCaseEditKeepsTheCaseTitle(): void {
		$this->syncedAtNine(caseTitle: 'Case title', time: '10:10');

		$this->inbound()->applyIssue(issue: $this->issue(title: 'Issue title', time: '10:05'), config: $this->config());

		$this->assertSame(expected: 'Case title', actual: $this->case['title']);
		$this->assertSame(expected: 'issue', actual: $this->audits[0]['context']['lost']);
		$this->assertSame(expected: 'Issue title', actual: $this->audits[0]['context']['issue']['value']);
	}//end testALaterCaseEditKeepsTheCaseTitle()

	/**
	 * Only the case changed: an issue event (say a new label) does not put the old title back.
	 *
	 * @return void
	 */
	public function testAFieldOnlyTheCaseChangedIsKept(): void {
		$this->syncedAtNine(caseTitle: 'Case title', time: '10:00');
		$issue = new TrackerIssue(values: ['repository' => 'example-org/example-repo', 'number' => 42, 'title' => 'Original', 'body' => 'Body.', 'labels' => ['bug', 'urgent'], 'updatedAt' => '2026-12-19T10:05:00Z']);

		$this->inbound()->applyIssue(issue: $issue, config: $this->config());

		$this->assertSame(expected: 'Case title', actual: $this->case['title']);
		$this->assertSame(expected: ['bug', 'urgent'], actual: (new IssueCaseFields())->ofCase(stored: $this->case)['labels']);
		$this->assertSame(expected: [], actual: $this->audits, message: 'one side changed is no conflict');
	}//end testAFieldOnlyTheCaseChangedIsKept()

	/**
	 * Scenario "The echo of an outbound write is ignored": the case's new title is written to the
	 * issue, GitHub's `issues.edited` brings it back, and nothing is saved or audited.
	 *
	 * @return void
	 */
	public function testTheEchoOfAnOutboundWriteChangesNothing(): void {
		$this->syncedAtNine(caseTitle: 'Case title', time: '10:00');
		$adapter = $this->createMock(originalClassName: IssueTrackerAdapter::class);
		$adapter->expects($this->once())->method('update');
		$outbound = new OutboundIssueSync(logger: $this->createMock(originalClassName: LoggerInterface::class), state: $this->state());
		$outbound->writeBack(target: new OutboundTarget(adapter: $adapter, config: $this->config()), change: ['repository' => 'example-org/example-repo', 'number' => 42, 'changed' => ['title' => 'Case title']]);

		$outcome = $this->inbound()->applyIssue(issue: $this->issue(title: 'Case title', time: '10:01'), config: $this->config());

		$this->assertSame(expected: InboundOutcome::SKIPPED, actual: $outcome->result);
		$this->assertSame(expected: 'case-1', actual: $outcome->caseId);
		$this->assertSame(expected: 0, actual: $this->saves);
		$this->assertSame(expected: [], actual: $this->audits);
	}//end testTheEchoOfAnOutboundWriteChangesNothing()

	/**
	 * The outbound leg records what it writes before it calls the tracker; a dry run records nothing.
	 *
	 * @return void
	 */
	public function testTheOutboundLegRecordsBeforeTheWriteAndNotInADryRun(): void {
		$change  = ['repository' => 'Example-Org/Example-Repo', 'number' => 42, 'changed' => ['title' => 'New']];
		$adapter = $this->createMock(originalClassName: IssueTrackerAdapter::class);
		$adapter->method('update')->willReturnCallback(
			function (): array {
				$this->assertNotSame(expected: [], actual: $this->values, message: 'hashes are recorded before the call');
				return [];
			}
		);
		$outbound = new OutboundIssueSync(logger: $this->createMock(originalClassName: LoggerInterface::class), state: $this->state());

		$outbound->writeBack(target: new OutboundTarget(adapter: $adapter, config: $this->config(dryRun: true)), change: $change);
		$this->assertSame(expected: [], actual: $this->values);

		$outbound->writeBack(target: new OutboundTarget(adapter: $adapter, config: $this->config()), change: $change);
		$stored = json_decode((string) $this->values[IssueSyncState::APP_CONFIG_PREFIX.sha1(self::REFERENCE)], true);
		$this->assertSame(expected: ['title' => FieldReconciler::hash(value: 'New')], actual: $stored, message: 'only the fields written');
	}//end testTheOutboundLegRecordsBeforeTheWriteAndNotInADryRun()

	/**
	 * A pair synced before hashes were kept is not known: the issue is taken as it is, then recorded.
	 *
	 * @return void
	 */
	public function testAPairWithoutHashesTakesTheIssue(): void {
		$state = $this->state();
		$this->assertFalse(condition: $state->known(reference: self::REFERENCE));
		$state->record(reference: self::REFERENCE, values: ['title' => 'Only the title']);
		$this->assertFalse(condition: $state->known(reference: self::REFERENCE), message: 'a partial record is not a synced pair');
		$state->record(reference: self::REFERENCE, values: []);
		$this->values[IssueSyncState::APP_CONFIG_PREFIX.sha1(self::REFERENCE)] = 'not json';
		$this->assertFalse(condition: $state->known(reference: self::REFERENCE));

		$this->case = ['id' => 'case-1', 'title' => 'Old case title', 'externalReference' => self::REFERENCE, 'caseType' => 'conduction-issue', '_updated' => self::at(time: '12:00')];
		$this->inbound()->applyIssue(issue: $this->issue(title: 'Issue title', time: '10:00'), config: $this->config());

		$this->assertSame(expected: 'Issue title', actual: $this->case['title']);
		$this->assertTrue(condition: $state->known(reference: self::REFERENCE));
		$this->assertSame(expected: [], actual: $this->audits);
	}//end testAPairWithoutHashesTakesTheIssue()

	/**
	 * A dry run neither records hashes nor writes conflicts.
	 *
	 * @return void
	 */
	public function testADryRunRecordsNothing(): void {
		$this->inbound()->applyIssue(issue: $this->issue(title: 'Original', time: '09:00'), config: $this->config(dryRun: true));

		$this->assertSame(expected: [], actual: $this->values);
		$this->assertNull(actual: $this->case);
	}//end testADryRunRecordsNothing()

	/**
	 * A dry run over an unchanged case plans nothing and keeps no conflict on the audit trail.
	 *
	 * @return void
	 */
	public function testADryRunOverAnUnchangedCaseKeepsNothing(): void {
		$this->syncedAtNine(caseTitle: 'Case title', time: '10:10');
		$values = $this->values;

		$outcome = $this->inbound()->applyIssue(issue: $this->issue(title: 'Issue title', time: '10:05'), config: $this->config(dryRun: true));

		$this->assertSame(expected: InboundOutcome::SKIPPED, actual: $outcome->result);
		$this->assertSame(expected: $values, actual: $this->values);
		$this->assertSame(expected: [], actual: $this->audits);
	}//end testADryRunOverAnUnchangedCaseKeepsNothing()
}//end class
