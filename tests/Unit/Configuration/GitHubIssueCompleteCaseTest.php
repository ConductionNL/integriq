<?php

/**
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Configuration
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git_id>
 *
 * @link https://www.Integriq.nl
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Configuration;

use OCA\Integriq\Service\MappingService;
use OCA\Integriq\Tests\Support\OpenRegisterMappingEngine;
use PHPUnit\Framework\TestCase;

/**
 * A GitHub issue lands as a complete case: assignee, tags, dates, initiator, result and comments.
 *
 * Runs the package mappings through OpenRegister's real mapping engine, in the order
 * `github-issue-inbound` runs them, on synthetic issues and settings.
 *
 * @spec openspec/changes/github-issues-complete-cases/specs/issue-tracker-sync/spec.md
 */
final class GitHubIssueCompleteCaseTest extends TestCase {

	private const PACKAGE = __DIR__ . '/../../../configurations/github-issues';

	private const CASE_TYPE = 'ct-issue';

	private const RESULT_DONE = 'rt-done';

	private const RESULT_DROPPED = 'rt-dropped';

	/**
	 * The engine.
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
		$this->engine = OpenRegisterMappingEngine::mappingService(test: $this);
	}//end setUp()

	/**
	 * A package file.
	 *
	 * @param string $path The path inside the package.
	 *
	 * @return array<string, mixed>
	 */
	private static function packageFile(string $path): array {
		$file = self::PACKAGE . '/' . $path;
		self::assertFileExists($file);

		return json_decode((string)file_get_contents($file), true, 512, JSON_THROW_ON_ERROR);
	}//end packageFile()

	/**
	 * Run a package mapping.
	 *
	 * @param string               $slug The mapping slug.
	 * @param array<string, mixed> $item The item.
	 *
	 * @return array<string, mixed>
	 */
	private function map(string $slug, array $item): array {
		return $this->engine->executeMapping(self::packageFile('mappings/' . $slug . '.json'), $item);
	}//end map()

	/**
	 * The shipped settings with a repository, a user map, a case type and its result types.
	 *
	 * @return array<string, mixed>
	 */
	private function settings(): array {
		$settings = $this->map('github-issues-settings', ['trigger' => true]);
		$this->assertSame([], $settings['resultTypes'], 'the package ships no result types');
		$this->assertSame([], $settings['propertyDefinitions'], 'the package ships no property definitions');
		$this->assertTrue($settings['pollComments']);
		$this->assertSame('integriq-sync', $settings['unassignedOwner'], 'the service account integriq provides');

		return array_replace(
			$settings,
			[
				'repositories'        => ['example-org/example-repo'],
				'defaultCaseType'     => self::CASE_TYPE,
				'userMap'             => ['octocat' => 'octo-nc', 'hubot' => 'hubot-nc'],
				'resultTypes'         => [self::CASE_TYPE => ['completed' => self::RESULT_DONE, 'not_planned' => self::RESULT_DROPPED]],
				'propertyDefinitions' => [self::CASE_TYPE => ['trackerStatus' => 'pd-number'], 'mijlpaal' => 'pd-flat'],
			]
		);
	}//end settings()

	/**
	 * A GitHub issue as the search and the webhook give it.
	 *
	 * @param array<string, mixed> $extra Fields to set.
	 *
	 * @return array<string, mixed>
	 */
	private static function issue(array $extra=[]): array {
		return $extra + [
			'number'         => 12,
			'title'          => 'A bug',
			'body'           => 'It breaks.',
			'state'          => 'open',
			'state_reason'   => null,
			'html_url'       => 'https://github.com/example-org/example-repo/issues/12',
			'repository_url' => 'https://api.github.com/repos/Example-Org/Example-Repo',
			'user'           => ['login' => 'Octocat'],
			'labels'         => [['name' => 'bug'], ['name' => 'wens']],
			'assignees'      => [['login' => 'stranger'], ['login' => 'Hubot']],
			'milestone'      => null,
			'created_at'     => '2026-03-01T09:30:00Z',
			'closed_at'      => null,
			'updated_at'     => '2026-03-05T10:00:00Z',
		];
	}//end issue()

	/**
	 * The case `github-issue-inbound` writes for an issue: facts, case, merge result and story structure.
	 *
	 * @param array<string, mixed>      $issue  The issue.
	 * @param array<string, mixed>|null $stored The stored case, or null.
	 *
	 * @return array{facts: array<string, mixed>, case: array<string, mixed>}
	 */
	private function inbound(array $issue, ?array $stored=null): array {
		$item          = ['issue' => $issue, 'stored' => $stored, 'settings' => $this->settings()];
		$item['facts'] = $this->map('github-issue-facts', $item);
		$item['case']  = $this->map('github-issue-to-case', $item);
		$item['sides'] = $this->map('github-merge-sides', $item);
		$item['_merge'] = ['toTarget' => ['title' => true, 'body' => true, 'labels' => true]];
		$item['case']  = $this->map('github-merge-apply', $item);
		$item['parentList'] = [];

		return ['facts' => $item['facts'], 'case' => $this->map('github-story-to-case', $item)];
	}//end inbound()

	/**
	 * The names of a case's property entries.
	 *
	 * @param array<string, mixed> $case The case.
	 *
	 * @return list<string>
	 */
	private static function propertyNames(array $case): array {
		return array_column($case['properties'], 'name');
	}//end propertyNames()

	/**
	 * The first mapped assignee is the case's assignee; an unmapped login is reported, never written.
	 *
	 * @return void
	 */
	public function testTheFirstMappedAssigneeIsTheAssignee(): void {
		$out = $this->inbound(issue: self::issue());

		$this->assertSame('hubot-nc', $out['case']['assignee']);
		$this->assertSame(['stranger'], $out['facts']['unmapped']);
		$this->assertNotContains('toegewezen', self::propertyNames($out['case']));
		$this->assertStringNotContainsString('stranger', (string)json_encode($out['case']));
	}//end testTheFirstMappedAssigneeIsTheAssignee()

	/**
	 * An issue nobody mapped is assigned to is an unassigned case.
	 *
	 * @return void
	 */
	public function testAnUnassignedIssueIsAnUnassignedCase(): void {
		foreach ([[], [['login' => 'stranger']]] as $assignees) {
			$out = $this->inbound(issue: self::issue(['assignees' => $assignees]), stored: ['assignee' => 'hubot-nc', 'tags' => [], 'properties' => []]);
			$this->assertSame('', $out['case']['assignee']);
		}
	}//end testAnUnassignedIssueIsAnUnassignedCase()

	/**
	 * The case write is an import owned by the assignee, else the configured owner, else the run identity.
	 *
	 * @return void
	 */
	public function testTheWriteIsAnImportOwnedByTheAssignee(): void {
		$flow  = self::packageFile('flows/github-issue-inbound.json');
		$write = array_column($flow['nodes'], null, 'id')['write']['config'];

		$this->assertSame('import', $write['lifecycle']);
		$this->assertSame(['{{case.assignee}}', '{{settings.unassignedOwner}}'], $write['owner']);
		$this->assertSame('case', $write['payloadFrom']);
	}//end testTheWriteIsAnImportOwnedByTheAssignee()

	/**
	 * The labels are the case's tags for every issue, and the publication tag stays.
	 *
	 * @return void
	 */
	public function testLabelsAreTagsAndThePublicationTagStays(): void {
		$stored = ['title' => 'A bug', 'description' => 'It breaks.', 'tags' => ['publicatie:klaar', 'old'], 'properties' => [['name' => 'labels', 'value' => '["old"]'], ['name' => 'eigen', 'value' => 'x']]];
		$out    = $this->inbound(issue: self::issue(['labels' => [['name' => 'bug']]]), stored: $stored);

		$this->assertSame(['bug', 'publicatie:klaar'], $out['case']['tags']);
		$this->assertNotContains('labels', self::propertyNames($out['case']));
		$this->assertContains('eigen', self::propertyNames($out['case']));
	}//end testLabelsAreTagsAndThePublicationTagStays()

	/**
	 * Tags the issue did not change are the stored case's.
	 *
	 * @return void
	 */
	public function testUnchangedLabelsKeepTheStoredTags(): void {
		$settings = $this->settings();
		$item     = [
			'issue'    => self::issue(),
			'stored'   => ['title' => 'A bug', 'description' => 'It breaks.', 'tags' => ['bug', 'set-in-dossiq'], 'properties' => []],
			'settings' => $settings,
		];
		$item['facts']  = $this->map('github-issue-facts', $item);
		$item['case']   = $this->map('github-issue-to-case', $item);
		$item['sides']  = $this->map('github-merge-sides', $item);
		$item['_merge'] = ['toTarget' => []];

		$this->assertSame(['bug', 'set-in-dossiq'], $item['sides']['target']['labels']);
		$this->assertSame(['bug', 'set-in-dossiq'], $this->map('github-merge-apply', $item)['tags']);
	}//end testUnchangedLabelsKeepTheStoredTags()

	/**
	 * A property definition is read per case type, else from the flat map.
	 *
	 * @return void
	 */
	public function testPropertyDefinitionsArePerCaseType(): void {
		$byName = array_column($this->inbound(issue: self::issue())['case']['properties'], null, 'name');

		$this->assertSame('pd-number', $byName['trackerStatus']['propertyDefinition']);
		$this->assertSame('pd-flat', $byName['mijlpaal']['propertyDefinition']);
		foreach (['externeSleutel', 'repository', 'issueNummer', 'issueUrl'] as $moved) {
			$this->assertArrayNotHasKey($moved, $byName);
		}
	}//end testPropertyDefinitionsArePerCaseType()

	/**
	 * A closed issue lands with its dates and the result its state reason maps to.
	 *
	 * @return void
	 */
	public function testAClosedIssueLandsWithItsDatesAndResult(): void {
		$issue = self::issue(['state' => 'closed', 'state_reason' => 'not_planned', 'closed_at' => '2026-04-02T23:10:00Z', 'milestone' => ['title' => 'v2', 'due_on' => '2026-05-01T07:00:00Z']]);
		$out   = $this->inbound(issue: $issue);
		$case  = $out['case'];

		$this->assertSame('2026-03-01', $case['startDate']);
		$this->assertSame('2026-04-02', $case['endDate']);
		$this->assertSame('2026-05-01', $case['plannedEndDate']);
		$this->assertMatchesRegularExpression('/^[0-9a-f-]{36}$/', $out['facts']['resultUuid']);
		$this->assertSame($out['facts']['resultUuid'], $case['result']);
		$this->assertSame('v2', array_column($case['properties'], 'value', 'name')['mijlpaal']);

		$result = $this->map('github-issue-to-result', ['issue' => $issue, 'facts' => $out['facts'], 'written' => ['uuid' => 'case-1'], 'settings' => $this->settings()]);
		$this->assertFalse($result['skip']);
		$this->assertSame('case-1', $result['result']['case']);
		$this->assertSame(self::RESULT_DROPPED, $result['result']['resultType']);

		$completed = $this->map('github-issue-to-result', ['issue' => ['state' => 'closed', 'state_reason' => null] + $issue, 'facts' => $out['facts'], 'written' => ['uuid' => 'case-1'], 'settings' => $this->settings()]);
		$this->assertSame(self::RESULT_DONE, $completed['result']['resultType'], 'a close without a reason is completed');
	}//end testAClosedIssueLandsWithItsDatesAndResult()

	/**
	 * An open issue has no end date or result, and a case type without result types gets none.
	 *
	 * @return void
	 */
	public function testAnOpenIssueHasNoEndOrResult(): void {
		$case = $this->inbound(issue: self::issue())['case'];
		$this->assertArrayNotHasKey('endDate', $case);
		$this->assertArrayNotHasKey('result', $case);
		$this->assertArrayNotHasKey('plannedEndDate', $case);

		$settings                = $this->settings();
		$settings['resultTypes'] = [];
		$facts                   = ['caseType' => self::CASE_TYPE];
		$closed                  = self::issue(['state' => 'closed', 'state_reason' => 'completed']);
		$this->assertTrue($this->map('github-issue-to-result', ['issue' => $closed, 'facts' => $facts, 'written' => ['uuid' => 'case-1'], 'settings' => $settings])['skip']);
	}//end testAnOpenIssueHasNoEndOrResult()

	/**
	 * A reopened issue clears its end date and its own result, and a planned end date of the case's own is kept.
	 *
	 * @return void
	 */
	public function testAReopenedIssueClearsItsEndAndResult(): void {
		$issue  = self::issue(['milestone' => ['title' => 'v2', 'due_on' => '2026-05-01T07:00:00Z']]);
		$facts  = $this->inbound(issue: $issue)['facts'];
		$stored = ['title' => 'A bug', 'description' => 'It breaks.', 'tags' => [], 'properties' => [], 'endDate' => '2026-04-02', 'result' => $facts['resultUuid'], 'plannedEndDate' => '2026-06-30'];
		$case   = $this->inbound(issue: $issue, stored: $stored)['case'];

		$this->assertArrayHasKey('endDate', $case);
		$this->assertNull($case['endDate']);
		$this->assertArrayHasKey('result', $case);
		$this->assertNull($case['result']);
		$this->assertArrayNotHasKey('plannedEndDate', $case, 'the case keeps its own planned end date');

		$stored['result'] = 'a-result-set-in-dossiq';
		$this->assertArrayNotHasKey('result', $this->inbound(issue: $issue, stored: $stored)['case'], 'a result set in dossiq is kept');
	}//end testAReopenedIssueClearsItsEndAndResult()

	/**
	 * The mapped author is the case's initiator; an unmapped author gets no role and is reported.
	 *
	 * @return void
	 */
	public function testTheAuthorIsTheInitiator(): void {
		$facts = $this->inbound(issue: self::issue())['facts'];
		$this->assertSame('octo-nc', $facts['author']);
		$this->assertSame('', $facts['unmappedAuthor']);

		$types = [['uuid' => 'role-type-initiator', 'name' => 'Melder', 'genericRole' => 'initiator']];
		$role  = $this->map('github-initiator-role', ['facts' => $facts, 'written' => ['uuid' => 'case-1'], 'roleTypes' => $types]);
		$this->assertFalse($role['skip']);
		$this->assertSame(['case' => 'case-1', 'roleType' => 'role-type-initiator', 'participant' => 'octo-nc', 'name' => 'Melder'], $role['role']);

		$this->assertTrue($this->map('github-initiator-role', ['facts' => $facts, 'written' => ['uuid' => 'case-1'], 'roleTypes' => []])['skip'], 'no initiator role type');

		$stranger = $this->inbound(issue: self::issue(['user' => ['login' => 'Stranger']]))['facts'];
		$this->assertSame('', $stranger['author']);
		$this->assertSame('Stranger', $stranger['unmappedAuthor']);
		$this->assertTrue($this->map('github-initiator-role', ['facts' => $stranger, 'written' => ['uuid' => 'case-1'], 'roleTypes' => $types])['skip']);
	}//end testTheAuthorIsTheInitiator()

	/**
	 * The inbound flow writes the initiator and the result after the case, then moves a story's status.
	 *
	 * @return void
	 */
	public function testTheInboundFlowWritesInitiatorAndResult(): void {
		$flow  = self::packageFile('flows/github-issue-inbound.json');
		$nodes = array_column($flow['nodes'], null, 'id');
		$edges = array_map(static fn (array $edge): string => $edge['from'] . '>' . $edge['to'], $flow['edges']);

		foreach (['commit>initiator-type', 'initiator-type>initiator-map', 'initiator-map>initiator-write', 'initiator-write>result-map', 'result-map>result-write', 'result-write>story-status'] as $edge) {
			$this->assertContains($edge, $edges);
		}

		$this->assertSame(['caseType' => '{{written.caseType}}', 'genericRole' => 'initiator'], $nodes['initiator-type']['config']['filters']);
		$this->assertSame('roleType', $nodes['initiator-type']['config']['schema']);
		$this->assertSame('initiator.skip', $nodes['initiator-write']['config']['skipWhen']);
		$this->assertSame([['property' => '@self.uuid', 'value' => '{{facts.initiatorUuid}}']], $nodes['initiator-write']['config']['match']);
		$this->assertSame('outcome.skip', $nodes['result-write']['config']['skipWhen']);
		$this->assertSame([['property' => '@self.uuid', 'value' => '{{facts.resultUuid}}']], $nodes['result-write']['config']['match']);

		$mappings = self::packageFile('integriq-configuration.json')['files']['mappings'];
		$this->assertContains('mappings/github-initiator-role.json', $mappings);
		$this->assertContains('mappings/github-issue-to-result.json', $mappings);
	}//end testTheInboundFlowWritesInitiatorAndResult()

	/**
	 * A tag change on the case is the issue's label patch, without the publication tags.
	 *
	 * @return void
	 */
	public function testATagChangeIsTheLabelPatch(): void {
		$case    = ['externalReference' => 'github:example-org/example-repo#12', 'tags' => ['bug', 'publicatie:klaar', 'wens'], 'properties' => []];
		$changes = $this->map('github-case-changes', ['case' => $case, 'changedFields' => ['tags'], 'settings' => $this->settings()]);
		$this->assertSame('["bug","wens"]', $changes['changed']['labels']);

		$patch = $this->map('case-to-github-issue-patch', ['changed' => $changes['changed'], 'case' => $case, 'settings' => $this->settings()]);
		$this->assertSame(['labels' => ['bug', 'wens']], $patch['patch']);

		$trigger = array_column(self::packageFile('flows/github-case-outbound.json')['nodes'], null, 'id')['trigger']['config'];
		$this->assertContains('tags', $trigger['changedFields']);
	}//end testATagChangeIsTheLabelPatch()

	/**
	 * A comment read on the poll is a note with its own time and no link, its author in the metadata.
	 *
	 * @return void
	 */
	public function testABackfilledCommentKeepsItsTimeAndCarriesNoLink(): void {
		$comment = [
			'id'         => 700002,
			'body'       => 'Seen it too.',
			'user'       => ['login' => 'Stranger'],
			'html_url'   => 'https://github.com/example-org/example-repo/issues/12#issuecomment-700002',
			'created_at' => '2026-02-03T08:00:00Z',
			'updated_at' => '2026-02-04T08:00:00Z',
		];
		$note    = $this->map('github-comment-to-note', ['comment' => $comment, 'settings' => $this->settings()]);

		$this->assertSame('Seen it too.', $note['message']);
		$this->assertArrayNotHasKey('author', $note, 'an unmapped author files under the run identity');
		$this->assertSame('Stranger', $note['login']);
		$this->assertSame('2026-02-03T08:00:00Z', $note['createdAt']);
		$this->assertSame('2026-02-04T08:00:00Z', $note['sourceVersion']);
		$this->assertSame($comment['html_url'], $note['url']);
		$this->assertFalse($note['own']);

		$comment['user']['login'] = 'Octocat';
		$this->assertSame('octo-nc', $this->map('github-comment-to-note', ['comment' => $comment, 'settings' => $this->settings()])['author']);
	}//end testABackfilledCommentKeepsItsTimeAndCarriesNoLink()

	/**
	 * The poll's inbound run reads the comments of an issue that has any, and both note steps file them alike.
	 *
	 * @return void
	 */
	public function testThePollBackfillsComments(): void {
		$flow  = self::packageFile('flows/github-issue-inbound.json');
		$nodes = array_column($flow['nodes'], null, 'id');
		$edges = array_map(static fn (array $edge): string => $edge['from'] . '>' . $edge['to'], $flow['edges']);

		$path = [
			'commit>comments-wanted',
			'comments-wanted>comments-call',
			'comments-call>comments-read',
			'comments-read>comment-each',
			'comment-each>comment-note-map',
			'comment-note-map>comment-not-own',
			'comment-not-own>comment-note-contract',
			'comment-note-contract>comment-note',
			'comment-note>comment-note-commit',
		];
		foreach ($path as $edge) {
			$this->assertContains($edge, $edges);
		}

		$wanted = (string)json_encode($nodes['comments-wanted']['config']['condition']);
		foreach (['json.commentsBackfill', 'json.settings.pollComments', 'json.issue.comments'] as $var) {
			$this->assertStringContainsString($var, $wanted);
		}

		$call = $nodes['comments-call'];
		$this->assertSame('continue', $call['onError']);
		$this->assertSame('/repos/{{facts.repository}}/issues/{{issue.number}}/comments', $call['config']['endpoint']);
		$this->assertSame('github-api', $call['config']['source']);
		$this->assertSame('linkHeader', $call['config']['paginate']['mode']);
		$this->assertTrue(condition: $nodes['comment-note-commit']['exit']);

		$webhookNodes = array_column(self::packageFile(path: 'flows/github-webhook.json')['nodes'], null, 'id');
		$webhook      = $webhookNodes['note']['config'];
		$backfill     = $nodes['comment-note']['config'];
		foreach ([$webhook, $backfill] as $step) {
			$this->assertSame('{{note.createdAt}}', $step['createdAt']);
			$this->assertArrayNotHasKey(key: 'metadata', array: $step, message: 'the login is the github-comments contract originKey');
			$this->assertArrayNotHasKey(key: 'externalId', array: $step, message: 'the comment id lives on the github-comments contract');
			$this->assertSame('{{note.url}}', $step['sourceUrl']);
			$this->assertSame(expected: 'noteId', actual: $step['dedupe']);
			$this->assertSame(expected: '{{noteContract.targetId}}', actual: $step['noteId']);
		}

		$pairs = [
			[$webhookNodes['note-contract']['config'], $webhookNodes['note-commit']['config']],
			[$nodes['comment-note-contract']['config'], $nodes['comment-note-commit']['config']],
		];
		foreach ($pairs as [$contract, $commit]) {
			$this->assertSame(
				expected: ['github-comments', 'note.externalId'],
				actual: [$contract['synchronization'], $contract['idPosition']]
			);
			$this->assertSame(
				expected: ['noteContract', '_note.noteId', 'note.login'],
				actual: [$commit['contractPosition'], $commit['targetIdPosition'], $commit['originKeyPosition']]
			);
		}

		$this->assertSame('{{written.uuid}}', $backfill['uuid']);
		$this->assertSame('{{caseUuid}}', $webhook['uuid']);
	}//end testThePollBackfillsComments()

	/**
	 * A case to publish names its tags without the publication tags as the new issue's labels.
	 *
	 * @return void
	 */
	public function testThePublishLabelsAreTheTags(): void {
		$case = ['title' => 'T', 'description' => 'B', 'tags' => ['publicatie:klaar', 'bug', true], 'properties' => []];
		$out  = $this->map('case-to-github-issue', ['case' => $case, 'notes' => [], 'settings' => $this->settings()]);

		$this->assertSame(['bug'], $out['labels']);
	}//end testThePublishLabelsAreTheTags()
}//end class
