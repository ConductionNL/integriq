<?php

/**
 * The package fixes the local Jira, Tempo, CRM and GitHub runs needed.
 *
 * Each test pins one fix the dry and real runs on the local integration found,
 * so a later package edit cannot undo it unnoticed: note and assignee authors
 * resolve to an existing account or stay empty, a replace write keeps the fields
 * the target app owns, the CRM SLA policy lives in pipelinq, the comment notes can
 * be switched off, and GitHub reads its issues through the search from 2000 on.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Configuration
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @spec openspec/specs/jira-tempo-sync/spec.md
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Configuration;

use JWadhams\JsonLogic;
use OCA\Integriq\Service\MappingService;
use OCA\Integriq\Tests\Support\OpenRegisterMappingEngine;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Tests for the package fixes of the local integration runs.
 */
final class PackageSyncFindingsTest extends TestCase {
	/**
	 * The configurations folder.
	 *
	 * @var string
	 */
	private const ROOT = __DIR__.'/../../../configurations';

	/**
	 * The accounts `resolveUser` knows in these tests.
	 *
	 * @var array<string, string>
	 */
	private const ACCOUNTS = [
		'ruth'              => 'ruth',
		'piet@example.test' => 'piet',
		'Anna Smit'         => 'anna',
	];

	/**
	 * Fields a template sets only on a transition; keeping them would freeze them.
	 *
	 * @var list<string>
	 */
	private const SET_ON_TRANSITION = ['closedAt', 'wonAt', 'resolvedAt'];

	/**
	 * The engine, built once per test.
	 *
	 * @var MappingService
	 */
	private MappingService $engine;

	/**
	 * Build the engine.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();
		$this->engine = OpenRegisterMappingEngine::mappingService(test: $this, accounts: self::ACCOUNTS);
	}//end setUp()

	/**
	 * A package file, decoded.
	 *
	 * @param string $path The path under configurations/.
	 *
	 * @return array<string, mixed>
	 */
	private static function json(string $path): array {
		return json_decode((string) file_get_contents(self::ROOT.'/'.$path), true, 512, JSON_THROW_ON_ERROR);
	}//end json()

	/**
	 * One node of a package flow.
	 *
	 * @param string $flow The flow path under configurations/.
	 * @param string $id   The node id.
	 *
	 * @return array<string, mixed>
	 */
	private static function node(string $flow, string $id): array {
		$nodes = array_column(self::json(path: $flow)['nodes'], null, 'id');
		self::assertArrayHasKey($id, $nodes, $flow);

		return $nodes[$id];
	}//end node()

	/**
	 * A Jira comment note for an author.
	 *
	 * @param array<string, string> $author The Jira author.
	 *
	 * @return array<string, mixed>
	 */
	private function note(array $author): array {
		$settings = $this->engine->executeMapping(self::json(path: 'atlassian-jira-tempo/mappings/jira-tempo-settings.json'), ['trigger' => true]);
		$settings['userMap'] = ['acc-1' => 'ruth'];
		$item = ['comment' => ['id' => '7', 'body' => 'Done.', 'author' => $author, 'created' => '2026-03-01T10:00:00.000+0100'], 'facts' => ['caseUuid' => 'c'], 'settings' => $settings];

		return $this->engine->executeMapping(self::json(path: 'atlassian-jira-tempo/mappings/jira-comment-to-note.json'), $item);
	}//end note()

	/**
	 * Authors that resolve: the user map, a unique email, a unique display name.
	 *
	 * @return array<string, array{array<string, string>, string}>
	 */
	public static function resolvedAuthors(): array {
		return [
			'user map'     => [['accountId' => 'acc-1', 'displayName' => 'Ruth'], 'ruth'],
			'email'        => [['accountId' => 'acc-2', 'emailAddress' => 'piet@example.test', 'displayName' => 'Piet'], 'piet'],
			'display name' => [['accountId' => 'acc-3', 'displayName' => 'Anna Smit'], 'anna'],
		];
	}//end resolvedAuthors()

	/**
	 * A Jira author with an account writes the note under that account, with the text untouched.
	 *
	 * @param array<string, string> $author  The Jira author.
	 * @param string                $account The account it resolves to.
	 *
	 * @return void
	 */
	#[DataProvider('resolvedAuthors')]
	public function testAResolvedAuthorWritesTheNote(array $author, string $account): void {
		$note = $this->note(author: $author);

		self::assertSame($account, $note['author']);
		self::assertSame([['message' => 'Done.', 'externalId' => '7']], $note['parts']);
		self::assertSame($author['accountId'], $note['originalAuthorId']);
	}//end testAResolvedAuthorWritesTheNote()

	/**
	 * An unknown Jira author creates no account: the note step files it as an external
	 * author named by the Jira display name, and the text stays the comment's own.
	 *
	 * @return void
	 */
	public function testAnUnknownAuthorIsAnExternalAuthor(): void {
		$note = $this->note(author: ['accountId' => 'acc-9', 'displayName' => 'Kees Klant']);

		self::assertSame('jira:acc-9', $note['author'], 'no account is invented; an external author id');
		self::assertSame('Kees Klant', $note['authorName']);
		self::assertSame([['message' => 'Done.', 'externalId' => '7']], $note['parts'], 'no "via Jira" prefix: the text matches the loaded note');
		self::assertSame('Kees Klant', $note['originalAuthor']);
		self::assertSame('acc-9', $note['originalAuthorId']);
		self::assertSame('2026-03-01T10:00:00.000+0100', $note['createdAt']);
		self::assertSame('2026-03-01T10:00:00.000+0100', $note['sourceVersion'], 'an unedited comment versions by its creation time');
	}//end testAnUnknownAuthorIsAnExternalAuthor()

	/**
	 * Each part of a long comment carries its own source id, so dedupe and adopt see each part.
	 *
	 * @return void
	 */
	public function testEachPartOfALongCommentHasItsOwnSourceId(): void {
		$settings = $this->engine->executeMapping(self::json(path: 'atlassian-jira-tempo/mappings/jira-tempo-settings.json'), ['trigger' => true]);
		$settings['comments']['maxChars'] = 10;
		$settings['comments']['chunk'] = 10;
		$item = ['comment' => ['id' => '8', 'body' => str_repeat('abcde ', 8)], 'facts' => ['caseUuid' => 'c'], 'settings' => $settings];

		$note = $this->engine->executeMapping(self::json(path: 'atlassian-jira-tempo/mappings/jira-comment-to-note.json'), $item);

		self::assertGreaterThan(1, count($note['parts']));
		self::assertSame(
			array_map(static fn (int $n): string => '8#'.$n, range(1, count($note['parts']))),
			array_column($note['parts'], 'externalId')
		);
		self::assertSame(trim(str_repeat('abcde ', 8)), $note['parts'][0]['adoptText'], 'part 1 adopts a note an earlier load cut off');
		self::assertSame([''], array_values(array_unique(array_column(array_slice($note['parts'], 1), 'adoptText'))));
	}//end testEachPartOfALongCommentHasItsOwnSourceId()

	/**
	 * The note step keeps the comment as a synced note: dedupe on the note id the comment's
	 * `jira-comments` contract names (the note itself holds no Jira id),
	 * adopt the note an earlier load wrote with the same text (stamping it, text and author
	 * untouched) or cut off (matched on `adoptText`, then rewritten to part 1), and file an
	 * unknown author as an external author. Embedded and fetched comments meet at one join
	 * step before it, so the steps exist once.
	 *
	 * @return void
	 */
	public function testTheNoteStepsDedupeOnTheContractsNoteAndAdoptLoadedNotes(): void {
		foreach (['note'] as $id) {
			$config = self::node(flow: 'atlassian-jira-tempo/flows/jira-issue-children.json', id: $id)['config'];

			self::assertSame(expected: 'noteId', actual: $config['dedupe'], message: $id);
			self::assertSame(expected: '{{noteContract.targetId}}', actual: $config['noteId'], message: $id);
			self::assertArrayNotHasKey(key: 'externalId', array: $config, message: $id.': the comment id lives on the contract');
			self::assertSame('{{part.message}}', $config['message'], $id);
			self::assertTrue($config['adopt'], $id);
			self::assertSame('{{part.adoptText}}', $config['adoptText'], $id.': part 1 is matched on the whole comment');
			self::assertArrayNotHasKey('adoptAuthor', $config, $id.': an adopted note keeps its author');
			self::assertArrayNotHasKey('sync', $config, $id.': an adopted note keeps its text');
			self::assertSame('external', $config['unknownAuthor'], $id);
			self::assertSame('jira', $config['sourceSystem'], $id);
		}

		foreach (['note-parts'] as $id) {
			$config = self::node(flow: 'atlassian-jira-tempo/flows/jira-issue-children.json', id: $id)['config'];
			self::assertSame(['note.parts', 'part'], [$config['path'], $config['as']], $id);
		}
	}//end testTheNoteStepsDedupeOnTheContractsNoteAndAdoptLoadedNotes()

	/**
	 * A CRM assignee is an existing account, else empty.
	 *
	 * @return void
	 */
	public function testACrmAssigneeIsAnExistingAccountOrEmpty(): void {
		$mapping  = self::json(path: 'atlassian-jira-tempo/mappings/crm-assignee.json');
		$settings = ['userMap' => []];

		$known   = $this->engine->executeMapping($mapping, ['issue' => ['fields' => ['assignee' => ['accountId' => 'a', 'emailAddress' => 'piet@example.test']]], 'settings' => $settings]);
		$unknown = $this->engine->executeMapping($mapping, ['issue' => ['fields' => ['assignee' => ['accountId' => 'b', 'displayName' => 'Kees Klant']]], 'settings' => $settings]);

		self::assertSame('piet', $known['assignee']);
		self::assertNull($unknown['assignee']);
	}//end testACrmAssigneeIsAnExistingAccountOrEmpty()

	/**
	 * A closing Jira issue hands its result type to dossiq's closing move as a
	 * transition input of case-write, not as a payload field the case schema lacks.
	 *
	 * @return void
	 */
	public function testAClosingCaseCarriesItsResultType(): void {
		$mapping = self::json(path: 'atlassian-jira-tempo/mappings/jira-issue-to-case.json');
		$write   = self::node(flow: 'atlassian-jira-tempo/flows/jira-issue-upsert.json', id: 'case-write');

		self::assertArrayNotHasKey('resultType', $mapping['mapping'], 'the case payload carries no result type');
		self::assertArrayNotHasKey('resultType', $mapping['cast']);
		self::assertSame(['resultType' => '{{result.resultType}}'], $write['config']['inputs']);
	}//end testAClosingCaseCarriesItsResultType()

	/**
	 * The writes that replace an object the target app also edits: the mapping that feeds
	 * the write, fields the target app owns, and the fields kept frozen by name.
	 *
	 * @return array<string, array{string, string, ?string, list<string>, list<string>}>
	 */
	public static function ownedFieldWrites(): array {
		$jira = 'atlassian-jira-tempo/flows/';

		return [
			'time entry' => [$jira.'tempo-worklog-upsert.json', 'entry-write', 'tempo-worklog-to-time-entry', ['sourceStatus', 'approvalState', 'timesheetId', 'breakMinutes', 'overtime', 'userId'], ['sourceStatus', 'userId']],
			'case'       => [$jira.'jira-issue-upsert.json', 'case-write', 'jira-issue-to-case', ['parentCase', 'handler'], ['identifier', 'parentCase', 'blockingCases', 'associatedCases', 'relatedCases']],
			'lead'       => [$jira.'crm-issue-upsert.json', 'lead-write', null, [], []],
			'ticket'     => [$jira.'crm-issue-upsert.json', 'ticket-write', null, [], ['agreement']],
		];
	}//end ownedFieldWrites()

	/**
	 * A replace write keeps every field its mapping does not write (keep.unmapped), and freezes
	 * only the fields it names; a field the target app owns is never written by the mapping.
	 *
	 * @param string       $flow    The flow.
	 * @param string       $id      The write step.
	 * @param string|null  $mapping The mapping that feeds the write, when its keys are static.
	 * @param list<string> $owned   Fields the target app owns.
	 * @param list<string> $frozen  Fields kept by name.
	 *
	 * @return void
	 */
	#[DataProvider('ownedFieldWrites')]
	public function testAReplaceWriteKeepsTheFieldsTheAppOwns(string $flow, string $id, ?string $mapping, array $owned, array $frozen): void {
		$config = self::node(flow: $flow, id: $id)['config'];
		$kept   = (array) ($config['keep']['fields'] ?? []);

		self::assertTrue($config['replace']);
		self::assertTrue($config['keep']['unmapped'] ?? false, $id.' would reset every field the target app set');
		self::assertSame($frozen, $kept, $id.' freezes only its named fields');
		self::assertSame([], array_values(array_intersect(self::SET_ON_TRANSITION, $kept)), $id);
		if ($mapping !== null) {
			$written = array_keys(self::json(path: 'atlassian-jira-tempo/mappings/'.$mapping.'.json')['mapping']);
			self::assertSame([], array_values(array_diff(array_intersect($owned, $written), $frozen)), $id.' writes a field the app owns');
		}
	}//end testAReplaceWriteKeepsTheFieldsTheAppOwns()

	/**
	 * A synced worklog counts for its worker: the mapping writes `userId` from the user map,
	 * as null for an author outside it, and casts it so an empty value is stored as null.
	 *
	 * @return void
	 */
	public function testAWorklogEntryCarriesTheUserTheAuthorMapsTo(): void {
		$mapping = self::json(path: 'atlassian-jira-tempo/mappings/tempo-worklog-to-time-entry.json');

		self::assertStringContainsString('settings.userMap[_a]', $mapping['mapping']['userId']);
		self::assertSame('setNullIfValue==', $mapping['cast']['userId']);
	}//end testAWorklogEntryCarriesTheUserTheAuthorMapsTo()

	/**
	 * The leave request write keeps humaniq's approval fields by name.
	 *
	 * @return void
	 */
	public function testALeaveRequestKeepsItsApproval(): void {
		$config = self::node(flow: 'atlassian-jira-tempo/flows/tempo-leave.json', id: 'request-write')['config'];
		$kept   = (array) ($config['keep']['fields'] ?? []);

		self::assertTrue($config['replace']);
		self::assertSame([], array_values(array_diff(['approvedBy', 'approvedAt', 'decisions', 'submittedAt'], $kept)));
	}//end testALeaveRequestKeepsItsApproval()

	/**
	 * Issues with and without a status changelog.
	 *
	 * @return array<string, array{array<string, mixed>, list<array<string, mixed>>, ?string}>
	 */
	public static function caseHistories(): array {
		$entry = ['status' => 'open', 'enteredAt' => '2026-03-01T10:00:00.123+01:00'];

		return [
			'no changelog' => [[], [], null],
			'a changelog'  => [[$entry], [$entry], '2026-03-01T09:00:00+00:00'],
		];
	}//end caseHistories()

	/**
	 * A case's status history is the JSON text of a list, also of an empty one, because dossiq
	 * declares `statusHistory` a string; its status time is whole seconds in UTC.
	 *
	 * @param list<array<string, mixed>> $history  The facts' status history.
	 * @param list<array<string, mixed>> $expected The case's status history.
	 * @param string|null                $entered  The case's status time, or null when absent.
	 *
	 * @return void
	 */
	#[DataProvider('caseHistories')]
	public function testACaseStatusHistoryHasTheStoredShape(array $history, array $expected, ?string $entered): void {
		$settings = $this->engine->executeMapping(self::json(path: 'atlassian-jira-tempo/mappings/jira-tempo-settings.json'), ['trigger' => true]);
		$item     = ['issue' => ['key' => 'X-1', 'fields' => ['summary' => 'S']], 'facts' => ['key' => 'X-1', 'history' => $history, 'done' => false, 'route' => []], 'settings' => $settings];
		$case     = $this->engine->executeMapping(self::json(path: 'atlassian-jira-tempo/mappings/jira-issue-to-case.json'), $item);

		self::assertIsString($case['statusHistory']);
		self::assertSame($expected, json_decode($case['statusHistory'], true, 512, JSON_THROW_ON_ERROR));
		self::assertSame($entered, $case['currentStatusEnteredAt'] ?? null);
	}//end testACaseStatusHistoryHasTheStoredShape()

	/**
	 * Leads and tickets are written with lifecycle import, so a won lead or a closed ticket keeps its state.
	 *
	 * @return void
	 */
	public function testCrmWritesImportTheirState(): void {
		foreach (['lead-write', 'ticket-write'] as $id) {
			self::assertSame('import', self::node(flow: 'atlassian-jira-tempo/flows/crm-issue-upsert.json', id: $id)['config']['lifecycle'], $id);
		}
	}//end testCrmWritesImportTheirState()

	/**
	 * The CRM SLA policy is read and written in the register the tickets link it in.
	 *
	 * @return void
	 */
	public function testTheSlaPolicyLivesInPipelinq(): void {
		foreach (['sla-read', 'sla-write'] as $id) {
			self::assertSame('pipelinq', self::node(flow: 'atlassian-jira-tempo/flows/crm-poll.json', id: $id)['config']['register'], $id);
		}
	}//end testTheSlaPolicyLivesInPipelinq()

	/**
	 * Comment notes are on by default and switch off before any comment is read.
	 *
	 * @return void
	 */
	public function testCommentsCanBeSwitchedOff(): void {
		$flow  = 'atlassian-jira-tempo/flows/jira-issue-children.json';
		$edges = array_map(static fn (array $e): string => $e['from'].'>'.$e['to'], self::json(path: $flow)['edges']);

		self::assertContains('trigger>comments-enabled', $edges);
		self::assertContains('comments-enabled>comments-route', $edges);
		self::assertNotContains('trigger>comments-route', $edges);
		self::assertSame(['!=' => [['var' => 'json.settings.comments.enabled'], false]], self::node(flow: $flow, id: 'comments-enabled')['config']['condition']);
	}//end testCommentsCanBeSwitchedOff()

	/**
	 * A watchers read that still fails after its retries is recorded as the issue contract's lastError.
	 *
	 * The read continues on error (one optional read never stops the case or
	 * the backfill); a contract with a lastError is never skipped as unchanged,
	 * so the next run reads the issue again.
	 *
	 * @spec openspec/changes/integrations-as-flow-configuration/specs/flow-sync-steps/spec.md#scenario-a-failed-optional-read-is-recorded-on-the-contract
	 *
	 * @return void
	 */
	public function testAFailedWatchersReadIsRecordedOnTheContract(): void {
		$flow   = 'atlassian-jira-tempo/flows/jira-issue-children.json';
		$edges  = array_map(static fn (array $e): string => $e['from'].'>'.$e['to'], self::json(path: $flow)['edges']);
		$filter = self::node(flow: $flow, id: 'watchers-failed');
		$commit = self::node(flow: $flow, id: 'watchers-error-commit');
		$upsert = self::node(flow: 'atlassian-jira-tempo/flows/jira-issue-upsert.json', id: 'commit')['config'];

		self::assertSame('continue', self::node(flow: $flow, id: 'watchers-call')['onError']);
		self::assertContains('watchers-call>watchers-failed', $edges);
		self::assertContains('watchers-failed>watchers-error-commit', $edges);
		self::assertSame('openconnector.contract-commit', $commit['type']);
		self::assertSame($upsert['synchronization'], $commit['config']['synchronization']);
		self::assertSame($upsert['contractPosition'], $commit['config']['contractPosition']);
		self::assertTrue($commit['exit']);

		$condition = $filter['config']['condition'];
		$failed    = ['contract' => ['outcome' => 'update'], '__error' => ['step' => 'watchers-call', 'status' => 503]];
		self::assertTrue((bool) JsonLogic::apply($condition, ['json' => $failed]));
		self::assertFalse((bool) JsonLogic::apply($condition, ['json' => ['contract' => ['outcome' => 'update']]]), 'a watchers read that answered is not an error');
		self::assertFalse((bool) JsonLogic::apply($condition, ['json' => ['__error' => ['step' => 'case-write']]]), 'an earlier step\'s failure is recorded by the upsert commit');
	}//end testAFailedWatchersReadIsRecordedOnTheContract()

	/**
	 * GitHub issues come from the search: no pull requests, a 2000 floor, a complete read per run.
	 *
	 * @return void
	 */
	public function testGitHubReadsTheIssueSearch(): void {
		$config = self::json(path: 'github-issues/synchronizations/github-issues.json')['sourceConfig'];

		self::assertSame('/search/issues', $config['endpoint']);
		self::assertStringContainsString('repo:{{ variables.repository }} is:issue', $config['query']['q']);
		self::assertStringContainsString("'2000-01-01'", $config['query']['q'], 'GitHub ignores since=epoch and refuses an empty date');
		self::assertStringContainsString("variables.backfillClosed == 'true'", $config['query']['q']);
		self::assertLessThanOrEqual(10, $config['maxPages'], 'the search answers 1,000 issues per query; more pages would be a capped, incomplete read');
		self::assertSame('items', $config['resultsPosition']);
	}//end testGitHubReadsTheIssueSearch()

	/**
	 * A first GitHub read takes closed issues too, unless the organisation says otherwise.
	 *
	 * @return void
	 */
	public function testGitHubBackfillsClosedIssuesByDefault(): void {
		$settings = $this->engine->executeMapping(self::json(path: 'github-issues/mappings/github-issues-settings.json'), ['trigger' => true]);
		$read     = self::node(flow: 'github-issues/flows/github-issues-poll.json', id: 'pages')['config']['source']['config'];

		self::assertTrue($settings['backfillClosed']);
		self::assertSame('{{ settings.backfillClosed }}', $read['variables']['backfillClosed'], 'step variables are placeholders, not Twig');
	}//end testGitHubBackfillsClosedIssuesByDefault()

	/**
	 * The poll explodes a copy of the repository list, so the settings keep it for the scope check.
	 *
	 * @return void
	 */
	public function testGitHubExplodesACopyOfTheRepositories(): void {
		$flow   = 'github-issues/flows/github-issues-poll.json';
		$edges  = array_map(static fn (array $e): string => $e['from'].'>'.$e['to'], self::json(path: $flow)['edges']);
		$scope  = self::node(flow: $flow, id: 'scope')['config'];
		$repos  = self::node(flow: $flow, id: 'repositories')['config'];

		self::assertSame(['var' => 'json.settings.repositories'], $scope['compute']['repositoryList']);
		self::assertSame('repositoryList', $repos['path']);
		self::assertContains('settings>scope', $edges);
		self::assertContains('scope>repositories', $edges);
	}//end testGitHubExplodesACopyOfTheRepositories()
}//end class
