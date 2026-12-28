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
 * A Jira CRM issue lands complete in its pipelinq lead or ticket.
 *
 * Runs the package's CRM mappings (crm-issue-facts, crm-issue-text, crm-assignee, crm-client,
 * crm-issue-to-lead, crm-issue-to-ticket and crm-comment-to-note) through OpenRegister's real
 * mapping engine, and reads the crm-issue-upsert, crm-issue-notes and crm-issue-attachments flows.
 *
 * @spec openspec/changes/crm-issues-complete/specs/jira-tempo-sync/spec.md
 */
final class CrmIssueCompleteTest extends TestCase {

	private const PACKAGE = __DIR__ . '/../../../configurations/atlassian-jira-tempo';

	private const SETTINGS = __DIR__ . '/../../fixtures/parity/crm-settings.json';

	private const CLIENT = '0b6f3c1e-1111-4222-8333-444455556666';

	/**
	 * The engine, built once per test.
	 *
	 * @var MappingService
	 */
	private MappingService $engine;

	/**
	 * Build the engine; ruth and kees have accounts, kees is found by his e-mail address.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();
		$this->engine = OpenRegisterMappingEngine::mappingService(
			test: $this,
			accounts: ['ruth' => 'ruth', 'kees@example.org' => 'kees', 'piet' => 'piet']
		);
	}//end setUp()

	/**
	 * A JSON file decoded.
	 *
	 * @param string $path The path.
	 *
	 * @return array<string, mixed>
	 */
	private static function json(string $path): array {
		return json_decode((string)file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
	}//end json()

	/**
	 * A package mapping applied.
	 *
	 * @param string               $slug  The mapping slug.
	 * @param array<string, mixed> $input The item.
	 *
	 * @return array<string, mixed>
	 */
	private function mapped(string $slug, array $input): array {
		return $this->engine->executeMapping(mapping: self::json(path: self::PACKAGE . '/mappings/' . $slug . '.json'), input: $input);
	}//end mapped()

	/**
	 * The package's settings with the frozen CRM values over them.
	 *
	 * @return array<string, mixed>
	 */
	private function settings(): array {
		$frozen              = self::json(path: self::SETTINGS);
		$settings            = $this->mapped(slug: 'jira-tempo-settings', input: ['trigger' => true]);
		$settings['userMap'] = ['acc-ruth' => 'ruth'];
		$crm                 = $frozen['crm'];
		$crm['sla']          = array_replace($settings['crm']['sla'], $crm['sla']);
		$settings['crm']     = array_replace($settings['crm'], $crm, ['enabled' => true]);

		return $settings;
	}//end settings()

	/**
	 * The run context: the pipelines and the customer of Tempo account 11.
	 *
	 * @return array<string, mixed>
	 */
	private static function context(): array {
		return [
			'salesPipeline'   => '<pipeline:Sales>',
			'servicePipeline' => '<pipeline:Service>',
			'customers'       => ['11' => ['key' => 'GEMX', 'name' => 'Gemeente X']],
			'channels'        => [],
			'epics'           => ['BEHEER' => ['BEHEER-1' => 'Onderhoud']],
		];
	}//end context()

	/**
	 * A synthetic CRM issue.
	 *
	 * @param string               $key    The issue key.
	 * @param string               $type   The issue type.
	 * @param string               $status The Jira status.
	 * @param array<string, mixed> $fields Fields over the defaults.
	 *
	 * @return array<string, mixed>
	 */
	private static function issue(string $key, string $type, string $status, array $fields = []): array {
		return [
			'id'        => '20' . preg_replace('/\D/', '', $key),
			'key'       => $key,
			'fields'    => array_replace(
				[
					'summary'           => 'Titel ' . $key,
					'issuetype'         => ['name' => $type],
					'status'            => ['name' => $status],
					'priority'          => ['name' => 'Medium'],
					'created'           => '2026-01-05T09:30:00.000+0100',
					'reporter'          => ['accountId' => 'acc-ruth', 'displayName' => 'Ruth Jansen', 'emailAddress' => 'ruth@example.org'],
					'assignee'          => null,
					'customfield_10028' => ['id' => 11],
					'watches'           => ['watchCount' => 0],
				],
				$fields
			),
			'changelog' => ['histories' => []],
		];
	}//end issue()

	/**
	 * What the flow writes for one issue, through its chain of mappings.
	 *
	 * @param array<string, mixed>      $issue    The issue.
	 * @param list<array<string, mixed>> $comments The comment endpoint's comments.
	 * @param array<string, mixed>|null $watchers The watchers answer, or null when not read.
	 * @param list<array<string, mixed>> $clients  The clients the object-read found.
	 *
	 * @return array<string, mixed> The item, with `out` the lead or ticket payload.
	 */
	private function sync(array $issue, array $comments = [], ?array $watchers = null, array $clients = []): array {
		$item             = ['issue' => $issue, 'settings' => $this->settings(), 'crmContext' => self::context()];
		$item['crmFacts'] = $this->mapped(slug: 'crm-issue-facts', input: $item);
		$item['commentPage'] = ['comments' => $comments];
		$item['crmText']     = $this->mapped(slug: 'crm-issue-text', input: $item);
		if ($watchers !== null) {
			$item['watchers'] = $watchers;
		}

		$item['people']     = $this->mapped(slug: 'crm-assignee', input: $item);
		$item['clientHits'] = $clients;
		$item['crmClient']  = $this->mapped(slug: 'crm-client', input: $item);
		$item['out']        = $this->mapped(slug: 'crm-issue-to-' . $item['crmFacts']['kind'], input: $item);

		return $item;
	}//end run()

	/**
	 * The config of a node of a package flow.
	 *
	 * @param string $flow The flow slug.
	 * @param string $id   The node id.
	 *
	 * @return array<string, mixed>
	 */
	private static function node(string $flow, string $id): array {
		foreach (self::json(path: self::PACKAGE . '/flows/' . $flow . '.json')['nodes'] as $node) {
			if ($node['id'] === $id) {
				return $node;
			}
		}

		self::fail(message: $flow . ' has no node ' . $id);
	}//end node()

	/**
	 * A customer that is exactly one client links the lead and ticket to it.
	 *
	 * @return void
	 */
	public function testACustomerThatIsOneClientIsLinked(): void {
		$clients = [
			['@self' => ['id' => self::CLIENT], 'name' => ' gemeente x '],
			['@self' => ['id' => 'other'], 'name' => 'Gemeente Xanten'],
		];
		$lead    = $this->sync(issue: self::issue(key: 'AQ-7', type: 'Lead', status: 'Leads'), clients: $clients);
		$ticket  = $this->sync(issue: self::issue(key: 'BEHEER-5', type: 'Bug', status: 'Actief'), clients: $clients);

		self::assertSame(expected: ['uuid' => self::CLIENT, 'match' => 'one'], actual: $lead['crmClient']);
		self::assertSame(expected: self::CLIENT, actual: $lead['out']['client']);
		self::assertSame(expected: 'Gemeente X', actual: $lead['out']['submitterOrganisation']);
		self::assertSame(expected: self::CLIENT, actual: $ticket['out']['client']);
		self::assertSame(expected: 'Gemeente X', actual: $ticket['out']['reporterOrganisation']);
	}//end testACustomerThatIsOneClientIsLinked()

	/**
	 * No client, two clients or a merged one: no link, only the name, and the match says why.
	 *
	 * @return void
	 */
	public function testWithoutExactlyOneClientOnlyTheNameStays(): void {
		$issue = self::issue(key: 'AQ-7', type: 'Lead', status: 'Leads');
		$cases = [
			'none'            => [[['@self' => ['id' => 'a'], 'name' => 'Gemeente Y']], $issue],
			'several'         => [[['@self' => ['id' => 'a'], 'name' => 'Gemeente X'], ['@self' => ['id' => 'b'], 'name' => 'gemeente x']], $issue],
			'no-organisation' => [[['@self' => ['id' => 'a'], 'name' => 'Gemeente X']], self::issue(key: 'AQ-8', type: 'Lead', status: 'Leads', fields: ['customfield_10028' => null])],
		];
		foreach ($cases as $match => [$clients, $case]) {
			$item = $this->sync(issue: $case, clients: $clients);
			self::assertSame(expected: ['uuid' => null, 'match' => $match], actual: $item['crmClient'], message: $match);
			self::assertArrayNotHasKey(key: 'client', array: $item['out'], message: $match);
		}

		$merged = $this->sync(issue: $issue, clients: [['@self' => ['id' => 'a'], 'name' => 'Gemeente X', 'mergedInto' => 'b']]);
		self::assertSame(expected: 'none', actual: $merged['crmClient']['match']);
		self::assertSame(expected: 'Gemeente X', actual: $merged['out']['submitterOrganisation']);
	}//end testWithoutExactlyOneClientOnlyTheNameStays()

	/**
	 * The reporter is the lead's submitter, created is the submission, and no Jira key reaches the notes.
	 *
	 * @return void
	 */
	public function testTheReporterIsTheSubmitter(): void {
		$comments = [['id' => '501', 'created' => '2026-01-06T10:00:00.000+0100', 'author' => ['accountId' => 'acc-ruth', 'displayName' => 'Ruth Jansen'], 'body' => 'Eerste gesprek gehad.']];
		$lead     = $this->sync(issue: self::issue(key: 'AQ-7', type: 'Lead', status: 'Leads'), comments: $comments)['out'];

		self::assertSame(expected: 'Ruth Jansen', actual: $lead['submitterName']);
		self::assertSame(expected: 'ruth@example.org', actual: $lead['submitterEmail']);
		self::assertSame(expected: '2026-01-05T09:30:00.000+01:00', actual: $lead['submittedAt']);
		self::assertNull(actual: $lead['notes']);
		self::assertArrayNotHasKey(key: 'externalKey', array: $lead);
		self::assertArrayNotHasKey(key: 'externalSystem', array: $lead);
	}//end testTheReporterIsTheSubmitter()

	/**
	 * The facts carry the browse address, and the upsert keeps key and address on the issue's contract.
	 *
	 * @return void
	 */
	public function testTheContractKeepsTheKeyAndTheBrowseAddress(): void {
		$settings         = $this->settings();
		$settings['site'] = 'https://example.atlassian.net/';
		$facts            = $this->mapped(
			slug: 'crm-issue-facts',
			input: ['issue' => self::issue(key: 'AQ-7', type: 'Lead', status: 'Leads'), 'settings' => $settings, 'crmContext' => self::context()]
		);
		self::assertSame(expected: 'AQ-7', actual: $facts['key']);
		self::assertSame(expected: 'https://example.atlassian.net/browse/AQ-7', actual: $facts['url']);

		$noSite = $this->mapped(
			slug: 'crm-issue-facts',
			input: ['issue' => self::issue(key: 'AQ-7', type: 'Lead', status: 'Leads'), 'settings' => $this->settings(), 'crmContext' => self::context()]
		);
		self::assertSame(expected: '', actual: $noSite['url'], message: 'no site, no address');

		$contract = self::node(flow: 'crm-issue-upsert', id: 'contract')['config'];
		$commit   = self::node(flow: 'crm-issue-upsert', id: 'commit')['config'];
		self::assertSame(expected: 'crm-issues', actual: $contract['synchronization']);
		self::assertSame(expected: 'issue.id', actual: $contract['idPosition']);
		self::assertSame(expected: 'crm-issues', actual: $commit['synchronization']);
		self::assertSame(expected: 'crmFacts.key', actual: $commit['originKeyPosition']);
		self::assertSame(expected: 'crmFacts.url', actual: $commit['originUrlPosition']);
		self::assertSame(expected: 'written.uuid', actual: $commit['targetIdPosition']);

		$ticket = $this->sync(issue: self::issue(key: 'BKISS-3', type: 'Bug', status: 'Actief'))['out'];
		self::assertArrayNotHasKey(key: 'externalKey', array: $ticket);
		self::assertArrayNotHasKey(key: 'externalSystem', array: $ticket);
		self::assertStringNotContainsString(needle: 'BKISS-3', haystack: json_encode($ticket['channelMetadata']));
	}//end testTheContractKeepsTheKeyAndTheBrowseAddress()

	/**
	 * A second end date is the only thing a lead's notes hold.
	 *
	 * @return void
	 */
	public function testASecondEndDateIsTheOnlyNote(): void {
		$fields = ['customfield_10033' => '2026-03-01', 'customfield_10052' => '2026-04-15'];
		$lead   = $this->sync(issue: self::issue(key: 'AQ-7', type: 'Lead', status: 'Leads', fields: $fields))['out'];

		self::assertSame(expected: '2026-03-01', actual: $lead['expectedCloseDate']);
		self::assertSame(expected: 'Andere einddatum in Jira: 2026-04-15.', actual: $lead['notes']);
		self::assertStringNotContainsString(needle: 'AQ-7', haystack: $lead['notes']);
	}//end testASecondEndDateIsTheOnlyNote()

	/**
	 * Comments become notes of the object, not text in `notes`, with the author resolved and the date kept.
	 *
	 * @return void
	 */
	public function testCommentsBecomeNotes(): void {
		$comments = [
			['id' => '501', 'created' => '2026-01-06T10:00:00.000+0100', 'author' => ['accountId' => 'acc-ruth', 'displayName' => 'Ruth Jansen'], 'body' => 'Eerste gesprek gehad.'],
			['id' => '502', 'created' => '2026-01-07T11:00:00.000+0100', 'updated' => '2026-01-08T08:00:00.000+0100', 'author' => ['accountId' => 'acc-k', 'displayName' => 'Kees', 'emailAddress' => 'kees@example.org'], 'body' => 'Offerte gestuurd.'],
			['id' => '503', 'created' => '2026-01-09T12:00:00.000+0100', 'author' => ['accountId' => 'acc-gone', 'displayName' => 'Ex Collega'], 'body' => 'Opgevolgd.'],
			['id' => '504', 'created' => '2026-01-09T13:00:00.000+0100', 'author' => ['accountId' => 'acc-ruth'], 'body' => '   '],
		];
		$ticket   = $this->sync(issue: self::issue(key: 'BEHEER-5', type: 'Bug', status: 'Actief'), comments: $comments);

		self::assertNull(actual: $ticket['out']['notes']);
		self::assertCount(expectedCount: 3, haystack: $ticket['crmText']['comments'], message: 'a comment without text is no note');

		$notes = array_map(
			fn (array $comment): array => $this->mapped(slug: 'crm-comment-to-note', input: ['comment' => $comment, 'settings' => $this->settings()]),
			$ticket['crmText']['comments']
		);
		self::assertSame(expected: 'ruth', actual: $notes[0]['author']);
		self::assertSame(expected: '2026-01-06T10:00:00.000+0100', actual: $notes[0]['createdAt']);
		self::assertSame(expected: [['message' => 'Eerste gesprek gehad.', 'externalId' => '501']], actual: $notes[0]['parts']);
		self::assertSame(expected: 'kees', actual: $notes[1]['author'], message: 'found by the e-mail address');
		self::assertSame(expected: '2026-01-08T08:00:00.000+0100', actual: $notes[1]['sourceVersion']);
		self::assertSame(expected: 'jira:acc-gone', actual: $notes[2]['author'], message: 'an author without an account is external');
		self::assertSame(expected: 'Ex Collega', actual: $notes[2]['authorName']);

		$note = self::node(flow: 'crm-issue-notes', id: 'note')['config'];
		self::assertSame(expected: '{{crmFacts.uuid}}', actual: $note['uuid']);
		self::assertSame(expected: 'noteId', actual: $note['dedupe']);
		self::assertSame(expected: '{{noteContract.targetId}}', actual: $note['noteId']);
		self::assertArrayNotHasKey(key: 'externalId', array: $note, message: 'the comment id lives on the jira-comments contract');
		self::assertArrayNotHasKey(key: 'originalAuthorId', array: $note['metadata'], message: 'the Jira account id is the contract originKey');
		self::assertSame(expected: '{{note.createdAt}}', actual: $note['createdAt']);

		$contract = self::node(flow: 'crm-issue-notes', id: 'note-contract')['config'];
		self::assertSame(
			expected: ['jira-comments', 'part.externalId'],
			actual: [$contract['synchronization'], $contract['idPosition']]
		);
		$commit = self::node(flow: 'crm-issue-notes', id: 'note-commit')['config'];
		self::assertSame(
			expected: ['noteContract', '_note.noteId', 'note.originalAuthorId'],
			actual: [$commit['contractPosition'], $commit['targetIdPosition'], $commit['originKeyPosition']]
		);
		self::assertSame(expected: 'crmText.comments', actual: self::node(flow: 'crm-issue-notes', id: 'each')['config']['path'], message: 'the notes are the scrubbed comments');
	}//end testCommentsBecomeNotes()

	/**
	 * A long comment is cut into parts, each with its own source id, so nothing is lost.
	 *
	 * @return void
	 */
	public function testALongCommentIsCutIntoParts(): void {
		$settings = $this->settings();
		$body     = str_repeat('woord ', 400);
		$note     = $this->mapped(slug: 'crm-comment-to-note', input: ['comment' => ['id' => '9', 'body' => $body, 'author' => 'ruth'], 'settings' => $settings]);

		self::assertGreaterThan(expected: 1, actual: count($note['parts']));
		self::assertSame(expected: '9#1', actual: $note['parts'][0]['externalId']);
		self::assertStringStartsWith(prefix: '(1/' . count($note['parts']) . ') ', string: $note['parts'][0]['message']);
		$text = implode('', array_map(static fn (array $part): string => (string)preg_replace('/^\(\d+\/\d+\) /', '', $part['message']), $note['parts']));
		self::assertSame(expected: str_replace(' ', '', $body), actual: str_replace(' ', '', $text), message: 'every word is kept');
	}//end testALongCommentIsCutIntoParts()

	/**
	 * The mapped watchers work on the lead or ticket with the assignee, each once.
	 *
	 * @return void
	 */
	public function testWatchersAreCollaborators(): void {
		$watchers = ['watchers' => [
			['accountId' => 'acc-ruth', 'displayName' => 'Ruth Jansen'],
			['accountId' => 'acc-k', 'displayName' => 'Kees', 'emailAddress' => 'kees@example.org'],
			['accountId' => 'acc-ruth', 'displayName' => 'Ruth Jansen'],
			['accountId' => 'acc-gone', 'displayName' => 'Ex Collega'],
			['accountId' => 'acc-p', 'displayName' => 'piet'],
		]];
		$fields   = ['assignee' => ['accountId' => 'acc-p', 'displayName' => 'piet'], 'watches' => ['watchCount' => 4]];
		$lead     = $this->sync(issue: self::issue(key: 'AQ-7', type: 'Lead', status: 'Leads', fields: $fields), watchers: $watchers);
		$ticket   = $this->sync(issue: self::issue(key: 'BEHEER-5', type: 'Bug', status: 'Actief', fields: $fields), watchers: $watchers);

		self::assertTrue(condition: $lead['crmFacts']['watched']);
		self::assertSame(expected: ['ruth', 'kees'], actual: $lead['out']['collaborators']);
		self::assertSame(expected: ['ruth', 'kees'], actual: $ticket['out']['collaborators']);

		$unread = $this->sync(issue: self::issue(key: 'AQ-7', type: 'Lead', status: 'Leads'));
		self::assertFalse(condition: $unread['crmFacts']['watched']);
		self::assertArrayNotHasKey(key: 'collaborators', array: $unread['out'], message: 'unread watchers leave the stored colleagues as they are');

		$route = self::node(flow: 'crm-issue-upsert', id: 'watch-route')['config'];
		self::assertSame(expected: 'watchers-call', actual: $route['rules'][0]['output']);
		self::assertSame(expected: '/rest/api/3/issue/{{issue.id}}/watchers', actual: self::node(flow: 'crm-issue-upsert', id: 'watchers-call')['config']['endpoint']);
	}//end testWatchersAreCollaborators()

	/**
	 * The assignee assigns and owns the object; nobody assigned in Jira is nobody assigned in pipelinq.
	 *
	 * @return void
	 */
	public function testTheAssigneeAssignsAndOwns(): void {
		$assigned = $this->sync(issue: self::issue(key: 'AQ-7', type: 'Lead', status: 'Leads', fields: ['assignee' => ['accountId' => 'acc-ruth']]));
		self::assertSame(expected: 'ruth', actual: $assigned['out']['assignee']);

		foreach ([null, ['accountId' => 'acc-gone', 'displayName' => 'Ex Collega']] as $assignee) {
			foreach (['AQ-7' => ['Lead', 'Leads'], 'BEHEER-5' => ['Bug', 'Actief']] as $key => [$type, $status]) {
				$out = $this->sync(issue: self::issue(key: $key, type: $type, status: $status, fields: ['assignee' => $assignee]))['out'];
				self::assertArrayHasKey(key: 'assignee', array: $out, message: $key . ': an empty assignee is written, so a stored one is cleared');
				self::assertNull(actual: $out['assignee'], message: $key);
			}
		}

		foreach (['lead-write', 'ticket-write'] as $write) {
			self::assertSame(expected: ['{{people.assignee}}'], actual: self::node(flow: 'crm-issue-upsert', id: $write)['config']['owner'], message: $write);
		}
	}//end testTheAssigneeAssignsAndOwns()

	/**
	 * The due date is the SLA deadline at the end of that day, in the configured time zone.
	 *
	 * @return void
	 */
	public function testTheDueDateIsTheSlaDeadline(): void {
		$winter = $this->sync(issue: self::issue(key: 'BEHEER-5', type: 'Bug', status: 'Actief', fields: ['duedate' => '2026-02-10']))['out'];
		$summer = $this->sync(issue: self::issue(key: 'BEHEER-6', type: 'Bug', status: 'Actief', fields: ['duedate' => '2026-07-10']))['out'];
		$none   = $this->sync(issue: self::issue(key: 'BEHEER-7', type: 'Bug', status: 'Actief'))['out'];

		self::assertSame(expected: '2026-02-10T23:59:59+01:00', actual: $winter['slaDeadline']);
		self::assertSame(expected: '2026-07-10T23:59:59+02:00', actual: $summer['slaDeadline']);
		self::assertArrayNotHasKey(key: 'slaDeadline', array: $none);
	}//end testTheDueDateIsTheSlaDeadline()

	/**
	 * The changelog gives a ticket its status changes and a lead the moment it entered its stage.
	 *
	 * @return void
	 */
	public function testTheChangelogGivesTheStatusHistory(): void {
		$histories = [
			['created' => '2026-01-08T10:00:00.000+0100', 'items' => [['field' => 'status', 'fromString' => 'Actief', 'toString' => 'Gereed']]],
			['created' => '2026-01-06T10:00:00.000+0100', 'items' => [['field' => 'assignee'], ['field' => 'status', 'fromString' => 'Nog doen', 'toString' => 'Actief']]],
			['created' => '2026-01-07T10:00:00.000+0100', 'items' => [['field' => 'status', 'fromString' => 'Actief', 'toString' => 'Onbekend']]],
		];
		$issue     = self::issue(key: 'BEHEER-5', type: 'Bug', status: 'Gereed');
		$issue['changelog']['histories'] = $histories;
		$ticket    = $this->sync(issue: $issue)['out'];

		self::assertSame(
			expected: [
				['status' => 'new', 'at' => '2026-01-05T09:30:00.000+01:00'],
				['status' => 'in_progress', 'at' => '2026-01-06T10:00:00.000+01:00'],
				['status' => 'resolved', 'at' => '2026-01-08T10:00:00.000+01:00'],
			],
			actual: $ticket['statusChanges'],
			message: 'oldest first, from the creation on; a Jira status without a stage is left out'
		);

		$lead = self::issue(key: 'AQ-7', type: 'Lead', status: 'Offertes');
		$lead['changelog']['histories'] = [
			['created' => '2026-02-01T10:00:00.000+0100', 'items' => [['field' => 'status', 'fromString' => 'Leads', 'toString' => 'Offertes']]],
			['created' => '2026-01-20T10:00:00.000+0100', 'items' => [['field' => 'status', 'fromString' => 'Start', 'toString' => 'Leads']]],
		];
		self::assertSame(expected: '2026-02-01T10:00:00.000+01:00', actual: $this->sync(issue: $lead)['out']['stageEnteredAt']);
		self::assertSame(
			expected: '2026-01-05T09:30:00.000+01:00',
			actual: $this->sync(issue: self::issue(key: 'AQ-8', type: 'Lead', status: 'Leads'))['out']['stageEnteredAt'],
			message: 'a lead that never moved entered its stage when it was created'
		);
	}//end testTheChangelogGivesTheStatusHistory()

	/**
	 * The channel metadata keeps only what pipelinq has no field for.
	 *
	 * @return void
	 */
	public function testChannelMetadataKeepsOnlyWhatHasNoField(): void {
		$fields = ['labels' => ['spoed'], 'parent' => ['key' => 'BEHEER-1'], 'customfield_10038' => ['value' => 'Ja']];
		$ticket = $this->sync(issue: self::issue(key: 'BKISS-3', type: 'Bug', status: 'Actief', fields: $fields))['out'];

		self::assertSame(expected: ['project' => 'BKISS', 'wbso' => 'Ja', 'labels' => ['spoed']], actual: $ticket['channelMetadata']);
		self::assertSame(expected: ['kind' => 'resolution', 'state' => 'on-track'], actual: $ticket['agreement']);

		$beheer = $this->sync(issue: self::issue(key: 'BEHEER-5', type: 'Bug', status: 'Actief', fields: $fields))['out'];
		self::assertSame(expected: ['spoed', 'Onderhoud'], actual: $beheer['channelMetadata']['labels'], message: 'Jira labels and the epic');
		foreach (['externalKey', 'issueType', 'slaPolicy'] as $gone) {
			self::assertArrayNotHasKey(key: $gone, array: $beheer['channelMetadata'], message: $gone);
		}

		self::assertSame(expected: 'bug', actual: $beheer['category'], message: 'the issue type lives on as the category');
	}//end testChannelMetadataKeepsOnlyWhatHasNoField()

	/**
	 * The attachments are stored as files of the lead or ticket, with contracts on their own synchronization.
	 *
	 * @return void
	 */
	public function testAttachmentsAreFilesOfTheObject(): void {
		$fetch  = self::node(flow: 'crm-issue-attachments', id: 'fetch')['config'];
		$commit = self::node(flow: 'crm-issue-attachments', id: 'commit')['config'];
		$sync   = self::json(path: self::PACKAGE . '/synchronizations/crm-attachments.json');

		self::assertSame(expected: 'crmFacts.uuid', actual: $fetch['objectIdPath']);
		self::assertSame(expected: 'crm-attachments', actual: $fetch['synchronization']);
		self::assertTrue(condition: $fetch['requireSaved']);
		self::assertSame(expected: 'crmFacts.uuid', actual: $commit['targetIdPosition']);
		self::assertSame(expected: 'crm-attachments', actual: $sync['slug']);
		self::assertSame(
			expected: ['create', 'update'],
			actual: self::node(flow: 'crm-issue-attachments', id: 'not-stored')['config']['condition']['in'][1],
			message: 'a committed attachment is not fetched again'
		);

		$upsert = self::json(path: self::PACKAGE . '/flows/crm-issue-upsert.json');
		$flows  = [];
		foreach ($upsert['nodes'] as $node) {
			if ($node['type'] === 'openregister.sub-flow') {
				$flows[] = $node['config']['flow'];
			}
		}

		self::assertSame(expected: ['crm-issue-notes', 'crm-issue-attachments'], actual: $flows);
	}//end testAttachmentsAreFilesOfTheObject()

	/**
	 * Every file the CRM flows use ships in the package.
	 *
	 * @return void
	 */
	public function testThePackageShipsTheNewFiles(): void {
		$files = self::json(path: self::PACKAGE . '/integriq-configuration.json')['files'];
		foreach (['flows/crm-issue-notes.json', 'flows/crm-issue-attachments.json'] as $flow) {
			self::assertContains(needle: $flow, haystack: $files['flows']);
		}

		foreach (['mappings/crm-client.json', 'mappings/crm-comment-to-note.json'] as $mapping) {
			self::assertContains(needle: $mapping, haystack: $files['mappings']);
		}

		self::assertContains(needle: 'synchronizations/crm-attachments.json', haystack: $files['synchronizations']);
		self::assertSame(
			expected: 'changelog',
			actual: self::json(path: self::PACKAGE . '/synchronizations/crm-issues.json')['sourceConfig']['query']['expand']
		);
	}//end testThePackageShipsTheNewFiles()
}//end class
