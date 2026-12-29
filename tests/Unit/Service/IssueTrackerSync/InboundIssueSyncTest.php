<?php

/**
 * Tests for the inbound leg of the issue-tracker sync: scope, case type, user map and dry run.
 *
 * @category Tests
 * @package  OCA\Integriq\Tests\Unit\Service\IssueTrackerSync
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

namespace OCA\Integriq\Tests\Unit\Service\IssueTrackerSync;

use GuzzleHttp\ClientInterface;
use OCA\Integriq\Service\IssueTrackerSync\GitHubIssueAdapter;
use OCA\Integriq\Service\IssueTrackerSync\InboundIssueSync;
use OCA\Integriq\Service\IssueTrackerSync\InboundOutcome;
use OCA\Integriq\Service\IssueTrackerSync\IssueCaseMapper;
use OCA\Integriq\Service\IssueTrackerSync\IssueCaseStore;
use OCA\Integriq\Service\IssueTrackerSync\IssueSyncConfig;
use OCA\Integriq\Service\IssueTrackerSync\ProcessedDeliveries;
use OCA\Integriq\Service\IssueTrackerSync\TrackerEvent;
use OCP\ICache;
use OCP\ICacheFactory;
use PHPUnit\Framework\TestCase;

/**
 * Inbound events against an in-memory case store, with the recorded GitHub payloads.
 *
 * @spec openspec/changes/archive/2026-12-20-issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-an-administrator-configures-which-issues-sync-to-which-cases-req-its-001
 * @spec openspec/changes/archive/2026-12-20-issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-github-events-update-the-case-req-its-003
 */
final class InboundIssueSyncTest extends TestCase {
	use SyncStateDoubles;

	/**
	 * The in-memory cases, keyed on id.
	 *
	 * @var array<string, array<string, mixed>>
	 */
	private array $cases = [];

	/**
	 * The filed notes: case id, message and user.
	 *
	 * @var list<array{0: string, 1: string, 2: string|null}>
	 */
	private array $notes = [];

	/**
	 * The delivery cache, shared by every sync a test builds.
	 *
	 * @var array<string, mixed>
	 */
	private array $cache = [];

	/**
	 * The sync state's app-config values, shared by every sync a test builds.
	 *
	 * @var array<string, string>
	 */
	private array $stateValues = [];

	/**
	 * Parse one recorded payload.
	 *
	 * @param string $event    The X-GitHub-Event header.
	 * @param string $fixture  The fixture file name.
	 * @param string $delivery The X-GitHub-Delivery header.
	 *
	 * @return TrackerEvent
	 */
	private function event(string $event, string $fixture, string $delivery=''): TrackerEvent {
		$adapter = new GitHubIssueAdapter(client: $this->createMock(originalClassName: ClientInterface::class), tokenProvider: static fn (): string => 't');
		$parsed  = $adapter->parseEvent(
			headers: ['X-GitHub-Event' => $event, 'X-GitHub-Delivery' => $delivery],
			body: (string) file_get_contents(filename: __DIR__.'/../../../fixtures/github-issues/'.$fixture)
		);
		$this->assertNotNull(actual: $parsed);

		return $parsed;
	}//end event()

	/**
	 * A configuration with the example repository in scope.
	 *
	 * @param array<string, mixed> $overrides Values to replace.
	 *
	 * @return IssueSyncConfig
	 */
	private function config(array $overrides=[]): IssueSyncConfig {
		return IssueSyncConfig::fromArray(
			data: array_merge(
				[
					'repositories' => ['Example-Org/Example-Repo'],
					'labelCaseTypes' => ['Bug' => 'conduction-issue'],
					'userMap' => ['hubot' => 'admin'],
				],
				$overrides
			)
		);
	}//end config()

	/**
	 * A sync over an in-memory store.
	 *
	 * @return InboundIssueSync
	 */
	private function sync(): InboundIssueSync {
		$store = $this->createMock(originalClassName: IssueCaseStore::class);
		$store->method('findByReference')->willReturnCallback(
			function (IssueSyncConfig $config, string $reference): ?array {
				foreach ($this->cases as $id => $case) {
					if ($case['externalReference'] === $reference) {
						return array_merge($case, ['id' => $id]);
					}
				}

				return null;
			}
		);
		$store->method('save')->willReturnCallback(
			function (IssueSyncConfig $config, array $case): string {
				[$fields, $id] = [$case['fields'], $case['id']];
				$id = ($id ?? 'case-'.(count($this->cases) + 1));
				$this->cases[$id] = $fields;
				return $id;
			}
		);

		$store->method('addNote')->willReturnCallback(
			function (string $caseId, array $note): void {
				[$message, $userId] = [$note['message'], $note['userId']];
				$this->notes[] = [$caseId, $message, $userId];
			}
		);

		$cache = $this->createMock(originalClassName: ICache::class);
		$cache->method('get')->willReturnCallback(fn (string $key): mixed => ($this->cache[$key] ?? null));
		$cache->method('set')->willReturnCallback(
			function (string $key, mixed $value): bool {
				$this->cache[$key] = $value;
				return true;
			}
		);
		$factory = $this->createMock(originalClassName: ICacheFactory::class);
		$factory->method('createDistributed')->willReturn($cache);

		return new InboundIssueSync(store: $store, mapper: new IssueCaseMapper(), deliveries: new ProcessedDeliveries(cacheFactory: $factory), state: $this->syncState(values: $this->stateValues));
	}//end sync()

	/**
	 * The value of one entry of a case's `properties`.
	 *
	 * @param array<string, mixed> $case The case fields.
	 * @param string               $name The property name.
	 *
	 * @return string|null
	 */
	private function property(array $case, string $name): ?string {
		foreach (($case['properties'] ?? []) as $entry) {
			if (($entry['name'] ?? null) === $name) {
				return $entry['value'];
			}
		}

		return null;
	}//end property()

	/**
	 * An issue in scope becomes a case of the mapped case type.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/issue-tracker-sync/spec.md#scenario-an-issue-in-scope-becomes-a-case-of-the-mapped-case-type
	 */
	public function testAnIssueInScopeBecomesACase(): void {
		$outcome = $this->sync()->apply(event: $this->event(event: 'issues', fixture: 'issues.opened.json'), config: $this->config());

		$this->assertSame(expected: InboundOutcome::CREATED, actual: $outcome->result);
		$case = $this->cases[$outcome->caseId];
		$this->assertSame(expected: 'conduction-issue', actual: $case['caseType']);
		$this->assertSame(expected: 'github:example-org/example-repo#42', actual: $case['externalReference']);
		foreach (['externeSleutel', 'repository', 'issueNummer', 'issueUrl'] as $moved) {
			$this->assertNull(actual: $this->property(case: $case, name: $moved), message: $moved . ' lives on the contract');
		}
		$this->assertSame(expected: '["admin"]', actual: $this->property(case: $case, name: 'toegewezen'));
		$this->assertSame(expected: 'open', actual: $this->property(case: $case, name: 'trackerStatus'));
		$this->assertSame(expected: [], actual: $outcome->unmapped);
	}//end testAnIssueInScopeBecomesACase()

	/**
	 * A later event updates the same case, keeping its case type.
	 *
	 * @return void
	 */
	public function testALaterEventUpdatesTheSameCase(): void {
		$sync  = $this->sync();
		$first = $sync->apply(event: $this->event(event: 'issues', fixture: 'issues.opened.json'), config: $this->config());
		$this->cases[$first->caseId]['caseType'] = 'kept-type';
		$this->cases[$first->caseId]['properties'][] = ['name' => 'prioriteit', 'value' => 'hoog'];

		$closed = $sync->apply(event: $this->event(event: 'issues', fixture: 'issues.closed.json'), config: $this->config());

		$this->assertSame(expected: InboundOutcome::UPDATED, actual: $closed->result);
		$this->assertSame(expected: $first->caseId, actual: $closed->caseId);
		$this->assertCount(expectedCount: 1, haystack: $this->cases);
		$this->assertSame(expected: 'kept-type', actual: $this->cases[$first->caseId]['caseType']);
		$kept = $this->property(case: $this->cases[$first->caseId], name: 'prioriteit');
		$this->assertSame(expected: 'hoog', actual: $kept, message: 'the case keeps its own properties');
		$this->assertCount(expectedCount: 5, haystack: $this->cases[$first->caseId]['properties']);
		$this->assertSame(expected: 'gesloten', actual: $this->property(case: $this->cases[$first->caseId], name: 'trackerStatus'));
	}//end testALaterEventUpdatesTheSameCase()

	/**
	 * The `opened` webhook of an issue the sync just published, replayed between the create and
	 * the save of the case's link, creates no second case; once the link is saved the next event
	 * updates that one case (REQ-ITS-010, race between create and save).
	 *
	 * @return void
	 *
	 * @spec openspec/specs/issue-tracker-sync/spec.md#scenario-the-webhook-of-a-just-published-issue-creates-no-second-case
	 */
	public function testTheWebhookOfAJustPublishedIssueCreatesNoSecondCase(): void {
		$sync = $this->sync();
		// What CasePublisher records the moment GitHub answers the create.
		$this->syncState(values: $this->stateValues)->published()->record(caseId: 'case-published', issue: ['reference' => 'github:example-org/example-repo#42']);

		$opened = $sync->apply(event: $this->event(event: 'issues', fixture: 'issues.opened.json', delivery: 'd-opened'), config: $this->config());

		$this->assertSame(expected: InboundOutcome::SKIPPED, actual: $opened->result);
		$this->assertSame(expected: 'case-published', actual: $opened->caseId);
		$this->assertSame(expected: [], actual: $this->cases, message: 'no second case');

		// The runner's save lands: the case carries the link.
		$this->cases['case-published'] = ['caseType' => 'conduction-issue', 'externalReference' => 'github:example-org/example-repo#42', 'properties' => []];
		$closed = $sync->apply(event: $this->event(event: 'issues', fixture: 'issues.closed.json', delivery: 'd-closed'), config: $this->config());

		$this->assertSame(expected: InboundOutcome::UPDATED, actual: $closed->result);
		$this->assertSame(expected: 'case-published', actual: $closed->caseId);
		$this->assertCount(expectedCount: 1, haystack: $this->cases);
	}//end testTheWebhookOfAJustPublishedIssueCreatesNoSecondCase()

	/**
	 * An issue the sync did not publish still becomes a case: the marker is per issue.
	 *
	 * @return void
	 */
	public function testAnotherIssueIsNotHeldByAPublishedOne(): void {
		$sync = $this->sync();
		$this->syncState(values: $this->stateValues)->published()->record(caseId: 'case-published', issue: ['reference' => 'github:example-org/example-repo#7']);

		$outcome = $sync->apply(event: $this->event(event: 'issues', fixture: 'issues.opened.json'), config: $this->config());

		$this->assertSame(expected: InboundOutcome::CREATED, actual: $outcome->result);
	}//end testAnotherIssueIsNotHeldByAPublishedOne()

	/**
	 * An issue outside the scope is left alone.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/issue-tracker-sync/spec.md#scenario-an-issue-outside-the-scope-is-left-alone
	 */
	public function testAnIssueOutsideTheScopeIsLeftAlone(): void {
		$outcome = $this->sync()->apply(
			event: $this->event(event: 'issues', fixture: 'issues.opened.json'),
			config: $this->config(overrides: ['repositories' => ['example-org/other-repo']])
		);

		$this->assertSame(expected: InboundOutcome::OUT_OF_SCOPE, actual: $outcome->result);
		$this->assertSame(expected: [], actual: $this->cases);
	}//end testAnIssueOutsideTheScopeIsLeftAlone()

	/**
	 * An issue no label maps is skipped without a default, and takes the default when there is one.
	 *
	 * @return void
	 */
	public function testAnUnmappedLabelUsesTheDefaultOrIsSkipped(): void {
		$skipped = $this->sync()->apply(
			event: $this->event(event: 'issues', fixture: 'issues.opened.json'),
			config: $this->config(overrides: ['labelCaseTypes' => []])
		);
		$this->assertSame(expected: InboundOutcome::SKIPPED, actual: $skipped->result);
		$this->assertSame(expected: [], actual: $this->cases);

		$defaulted = $this->sync()->apply(
			event: $this->event(event: 'issues', fixture: 'issues.opened.json'),
			config: $this->config(overrides: ['labelCaseTypes' => [], 'defaultCaseType' => 'fallback'])
		);
		$this->assertSame(expected: 'fallback', actual: $this->cases[$defaulted->caseId]['caseType']);
	}//end testAnUnmappedLabelUsesTheDefaultOrIsSkipped()

	/**
	 * An unmapped login is kept as the login and reported.
	 *
	 * @return void
	 */
	public function testAnUnmappedLoginIsKeptAndReported(): void {
		$outcome = $this->sync()->apply(
			event: $this->event(event: 'issues', fixture: 'issues.opened.json'),
			config: $this->config(overrides: ['userMap' => []])
		);

		$this->assertSame(expected: ['hubot'], actual: $outcome->unmapped);
		$this->assertSame(expected: '["hubot"]', actual: $this->property(case: $this->cases[$outcome->caseId], name: 'toegewezen'));
	}//end testAnUnmappedLoginIsKeptAndReported()

	/**
	 * A dry run plans the write and makes none.
	 *
	 * @spec openspec/changes/archive/2026-12-20-issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-a-dry-run-writes-nothing-req-its-008
	 *
	 * @return void
	 */
	public function testADryRunPlansAndWritesNothing(): void {
		$outcome = $this->sync()->apply(
			event: $this->event(event: 'issues', fixture: 'issues.opened.json'),
			config: $this->config(overrides: ['dryRun' => true])
		);

		$this->assertSame(expected: InboundOutcome::PLANNED, actual: $outcome->result);
		$this->assertSame(expected: 'Example milestone', actual: $this->property(case: $outcome->fields, name: 'mijlpaal'));
		$this->assertSame(expected: [], actual: $this->cases);
	}//end testADryRunPlansAndWritesNothing()

	/**
	 * An event about a label definition carries no issue and changes no case.
	 *
	 * @return void
	 */
	public function testALabelDefinitionEventChangesNoCase(): void {
		$outcome = $this->sync()->apply(event: $this->event(event: 'label', fixture: 'label.created.json'), config: $this->config());

		$this->assertSame(expected: InboundOutcome::SKIPPED, actual: $outcome->result);
		$this->assertSame(expected: [], actual: $this->cases);
	}//end testALabelDefinitionEventChangesNoCase()

	/**
	 * A comment from a mapped user becomes a case note authored by that user, with the link.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/issue-tracker-sync/spec.md#scenario-a-comment-becomes-a-case-note
	 */
	public function testACommentBecomesACaseNote(): void {
		$outcome = $this->sync()->apply(
			event: $this->event(event: 'issue_comment', fixture: 'issue_comment.created.json'),
			config: $this->config(overrides: ['userMap' => ['hubot' => 'admin', 'octocat' => 'alice']])
		);

		$this->assertSame(expected: InboundOutcome::NOTED, actual: $outcome->result);
		$this->assertCount(expectedCount: 1, haystack: $this->notes);
		[$caseId, $message, $userId] = $this->notes[0];
		$this->assertSame(expected: $outcome->caseId, actual: $caseId);
		$this->assertSame(expected: 'alice', actual: $userId);
		$this->assertStringContainsString(needle: 'Example comment text.', haystack: $message);
		$this->assertStringContainsString(needle: 'https://github.com/example-org/example-repo/issues/42#issuecomment-5001', haystack: $message);
		$this->assertSame(expected: [], actual: $outcome->unmapped);
	}//end testACommentBecomesACaseNote()

	/**
	 * A comment from an unmapped login is filed under the acting account, names the login and is reported.
	 *
	 * @return void
	 */
	public function testACommentFromAnUnmappedLoginIsKeptAndReported(): void {
		$outcome = $this->sync()->apply(event: $this->event(event: 'issue_comment', fixture: 'issue_comment.created.json'), config: $this->config());

		$this->assertNull(actual: $this->notes[0][2]);
		$this->assertStringContainsString(needle: 'octocat on GitHub', haystack: $this->notes[0][1]);
		$this->assertSame(expected: ['octocat'], actual: $outcome->unmapped);
	}//end testACommentFromAnUnmappedLoginIsKeptAndReported()

	/**
	 * A dry run files no note.
	 *
	 * @return void
	 */
	public function testADryRunFilesNoNote(): void {
		$outcome = $this->sync()->apply(
			event: $this->event(event: 'issue_comment', fixture: 'issue_comment.created.json'),
			config: $this->config(overrides: ['dryRun' => true])
		);

		$this->assertSame(expected: InboundOutcome::PLANNED, actual: $outcome->result);
		$this->assertSame(expected: [], actual: $this->notes);
	}//end testADryRunFilesNoNote()

	/**
	 * A broken stored configuration is an empty scope.
	 *
	 * @return void
	 */
	public function testABrokenConfigurationSyncsNothing(): void {
		$config = IssueSyncConfig::fromJson(json: '{not json');

		$this->assertSame(expected: [], actual: $config->repositories);
		$this->assertFalse(condition: $config->inScope(repository: 'example-org/example-repo'));
		$this->assertNull(actual: $config->caseTypeFor(labels: ['bug']));
		$this->assertSame(expected: 'dossiq', actual: $config->register);
	}//end testABrokenConfigurationSyncsNothing()

	/**
	 * A known property definition id is written beside the name.
	 *
	 * @return void
	 */
	public function testAKnownPropertyDefinitionIsWritten(): void {
		$outcome = $this->sync()->apply(
			event: $this->event(event: 'issues', fixture: 'issues.opened.json'),
			config: $this->config(overrides: ['propertyDefinitions' => ['trackerStatus' => 'def-1']])
		);

		$entries = array_values(
			array_filter($this->cases[$outcome->caseId]['properties'], static fn (array $entry): bool => $entry['name'] === 'trackerStatus')
		);
		$this->assertSame(expected: [['propertyDefinition' => 'def-1', 'name' => 'trackerStatus', 'value' => 'open']], actual: $entries);
	}//end testAKnownPropertyDefinitionIsWritten()

	/**
	 * A repeated delivery changes nothing; a dry run does not use up its delivery id.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/issue-tracker-sync/spec.md#scenario-a-repeated-delivery-is-ignored
	 */
	public function testARepeatedDeliveryIsIgnored(): void {
		$sync = $this->sync();
		$planned = $this->event(event: 'issues', fixture: 'issues.opened.json', delivery: 'd-0');
		$sync->apply(event: $planned, config: $this->config(overrides: ['dryRun' => true]));
		$first = $sync->apply(event: $this->event(event: 'issues', fixture: 'issues.opened.json', delivery: 'd-0'), config: $this->config());
		$again = $sync->apply(event: $this->event(event: 'issue_comment', fixture: 'issue_comment.created.json', delivery: 'd-0'), config: $this->config());

		$this->assertSame(expected: InboundOutcome::CREATED, actual: $first->result);
		$this->assertSame(expected: InboundOutcome::DUPLICATE, actual: $again->result);
		$this->assertSame(expected: [], actual: $this->notes);
		$this->assertCount(expectedCount: 1, haystack: $this->cases);
	}//end testARepeatedDeliveryIsIgnored()

	/**
	 * A backfilled issue lands in its mapped status; a second run updates the
	 * same case, writes no status while nothing changed, and a close moves it.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/conduction-issues-import/specs/issue-tracker-sync/spec.md#scenario-an-issue-is-imported-onto-the-packages-fields
	 * @spec openspec/changes/conduction-issues-import/specs/issue-tracker-sync/spec.md#scenario-a-second-run-updates-instead-of-duplicating
	 */
	public function testAnImportedIssueLandsInItsMappedStatusAndARerunUpdates(): void {
		$sync   = $this->sync();
		$config = $this->config(overrides: ['inboundStatusMap' => ['conduction-issue' => ['state:open' => 'Nieuw', 'state:closed' => 'Gesloten']]]);

		$first = $sync->apply(event: $this->event(event: 'issues', fixture: 'issues.opened.json', delivery: 'd-1'), config: $config);
		$this->assertSame('Nieuw', $this->cases[$first->caseId]['status']);
		$this->assertNotNull($this->property(case: $this->cases[$first->caseId], name: 'trackerStatus'));

		$again = $sync->apply(event: $this->event(event: 'issues', fixture: 'issues.opened.json', delivery: 'd-2'), config: $config);
		$this->assertSame($first->caseId, $again->caseId);
		$this->assertCount(1, $this->cases);
		$this->assertSame('Nieuw', $this->cases[$first->caseId]['status']);

		$closed = $sync->apply(event: $this->event(event: 'issues', fixture: 'issues.closed.json', delivery: 'd-3'), config: $config);
		$this->assertSame($first->caseId, $closed->caseId);
		$this->assertCount(1, $this->cases);
		$this->assertSame('Gesloten', $this->cases[$first->caseId]['status']);
	}//end testAnImportedIssueLandsInItsMappedStatusAndARerunUpdates()
}//end class
