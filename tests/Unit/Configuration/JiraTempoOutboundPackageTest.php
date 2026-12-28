<?php

/**
 * The outbound mappings of the atlassian-jira-tempo package: note, fields and transition.
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @category Tests
 * @package  OCA\Integriq\Tests\Unit\Configuration
 *
 * @author    Conduction Development Team <dev@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://integriq.app
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Configuration;

use JWadhams\JsonLogic;
use OCA\Integriq\Service\MappingService;
use OCA\Integriq\Tests\Support\OpenRegisterMappingEngine;
use PHPUnit\Framework\TestCase;

/**
 * A change on a Jira-linked case becomes the matching Jira request; any other case gives no target.
 *
 * @spec openspec/changes/jira-tempo-write-back/specs/jira-tempo-sync/spec.md#requirement-a-public-note-becomes-a-jira-comment-req-jts-023
 * @spec openspec/changes/jira-tempo-write-back/specs/jira-tempo-sync/spec.md#requirement-a-case-change-is-written-to-its-jira-issue-req-jts-022
 */
final class JiraTempoOutboundPackageTest extends TestCase {

	private const PACKAGE = __DIR__ . '/../../../configurations/atlassian-jira-tempo';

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
		$this->engine = OpenRegisterMappingEngine::mappingService(test: $this, emails: ['anna' => 'anna@example.com']);
	}//end setUp()

	/**
	 * Run the mapping on a note and a case.
	 *
	 * @param array<string, mixed> $note The note the trigger reports.
	 * @param array<string, mixed> $case The case.
	 *
	 * @return array<string, mixed>
	 */
	private function map(array $note, array $case): array {
		return $this->mapWith(slug: 'note-to-jira-comment', input: ['note' => $note, 'case' => $case]);
	}//end map()

	/**
	 * Run a package mapping by slug.
	 *
	 * @param string               $slug  The mapping slug.
	 * @param array<string, mixed> $input The mapping input.
	 *
	 * @return array<string, mixed>
	 */
	private function mapWith(string $slug, array $input): array {
		$path    = self::PACKAGE . '/mappings/' . $slug . '.json';
		$mapping = json_decode((string)file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);

		return $this->engine->executeMapping($mapping, $input);
	}//end mapWith()

	/**
	 * A note on a Jira-linked case is a comment request with one paragraph per block and the author line.
	 *
	 * @return void
	 */
	public function testNoteBecomesCommentRequest(): void {
		$out = $this->map(
			note: ['message' => "  First block.\n\nSecond block. \n", 'actorDisplayName' => 'Anna de Vries'],
			case: ['originSystem' => 'jira-cloud', 'originIdentifier' => 'CON-42']
		);

		$this->assertSame(expected: 'CON-42', actual: $out['target']);
		$this->assertSame(expected: "First block.\n\nSecond block.", actual: $out['message']);
		$this->assertSame(expected: 'Anna de Vries', actual: $out['author']);
		$this->assertSame(
			expected: [
				'body' => [
					'version' => 1,
					'type'    => 'doc',
					'content' => [
						['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'First block.']]],
						['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'Second block.']]],
						['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'Written in cloud by Anna de Vries', 'marks' => [['type' => 'em']]]]],
					],
				],
			],
			actual: $out['payload']
		);
	}//end testNoteBecomesCommentRequest()

	/**
	 * A case that is not linked to a Jira issue gives no target, so the flow posts nothing.
	 *
	 * @return void
	 */
	public function testUnlinkedCaseHasNoTarget(): void {
		$cases = [
			'github case'  => ['originSystem' => 'github', 'originIdentifier' => 'CON-42'],
			'no key'       => ['originSystem' => 'jira-cloud', 'originIdentifier' => ''],
			'not a key'    => ['originSystem' => 'jira-cloud', 'originIdentifier' => 'con 42'],
			'no origin'    => [],
		];
		foreach ($cases as $name => $case) {
			$out = $this->map(note: ['message' => 'hello'], case: $case);
			$this->assertNull(actual: $out['target'], message: $name);
		}
	}//end testUnlinkedCaseHasNoTarget()

	/**
	 * A changed title becomes the issue summary; an unchanged title writes nothing.
	 *
	 * @return void
	 */
	public function testTitleBecomesSummary(): void {
		$case = ['originSystem' => 'jira-cloud', 'originIdentifier' => 'CON-42', 'title' => ' New title '];

		$out = $this->mapWith(slug: 'case-to-jira-issue-fields', input: ['case' => $case, 'changedFields' => ['title']]);
		$this->assertSame(expected: 'CON-42', actual: $out['target']);
		$this->assertSame(expected: ['fields' => ['summary' => 'New title']], actual: $out['fields']);

		$out = $this->mapWith(slug: 'case-to-jira-issue-fields', input: ['case' => $case, 'changedFields' => ['status']]);
		$this->assertNull(actual: $out['fields']);
	}//end testTitleBecomesSummary()

	/**
	 * Every outbound flow ignores the writes of the inbound Jira flows and its own,
	 * so an inbound change is never echoed back (REQ-JTS-025).
	 *
	 * @return void
	 */
	public function testOutboundFlowsIgnoreInboundWrites(): void {
		$inbound = ['jira-issue-upsert', 'jira-issue-children', 'jira-webhook'];
		foreach (['jira-case-outbound', 'jira-case-transition', 'jira-case-assignee', 'jira-note-outbound'] as $name) {
			$flow    = json_decode((string)file_get_contents(self::PACKAGE . '/flows/' . $name . '.json'), true, 512, JSON_THROW_ON_ERROR);
			$trigger = array_values(array_filter($flow['nodes'], static fn (array $node): bool => $node['type'] === 'openregister.trigger-object'));
			$ignored = ($trigger[0]['config']['ignoreWritesFrom'] ?? []);

			$this->assertSame(expected: [], actual: array_values(array_diff([...$inbound, $name], $ignored)), message: $name);
		}
	}//end testOutboundFlowsIgnoreInboundWrites()

	/**
	 * A linked case's `assignee` account becomes the e-mail address Jira's user search needs;
	 * a case without an assignee names no user (the flow unassigns the issue), and an unlinked
	 * case writes nothing (REQ-JTS-022, REQ-JTS-036).
	 *
	 * @return void
	 */
	public function testAssigneeIsLookedUpByEmail(): void {
		$linked = ['originSystem' => 'jira-cloud', 'originIdentifier' => 'CON-42'];
		$props  = [['name' => 'behandelaar', 'value' => 'kees'], ['name' => 'type', 'value' => 'issue']];

		$out = $this->mapWith(slug: 'case-to-jira-assignee', input: ['case' => $linked + ['assignee' => 'anna', 'properties' => $props]]);
		$this->assertSame(expected: 'CON-42', actual: $out['target']);
		$this->assertSame(expected: 'anna', actual: $out['user'], message: 'the assignee field, not the behandelaar property');
		$this->assertSame(expected: 'anna@example.com', actual: $out['email']);

		$out = $this->mapWith(slug: 'case-to-jira-assignee', input: ['case' => $linked + ['assignee' => null, 'properties' => $props]]);
		$this->assertSame(expected: '', actual: $out['user']);
		$this->assertSame(expected: '', actual: $out['email']);

		$github = ['originSystem' => 'github', 'originIdentifier' => 'CON-42', 'assignee' => 'anna'];
		$out    = $this->mapWith(slug: 'case-to-jira-assignee', input: ['case' => $github]);
		$this->assertNull(actual: $out['target']);
	}//end testAssigneeIsLookedUpByEmail()

	/**
	 * The assignee flow starts on a changed `assignee`, and an emptied one unassigns the issue
	 * (`accountId: null`) through its own call, with its own note when Jira refuses (REQ-JTS-036).
	 *
	 * @return void
	 */
	public function testAnEmptiedAssigneeUnassignsTheIssue(): void {
		$flow  = $this->flow(name: 'jira-case-assignee');
		$nodes = array_column($flow['nodes'], null, 'id');
		$edges = array_map(static fn (array $edge): string => $edge['from'] . '>' . $edge['to'] . ($edge['fromExit'] ?? ''), $flow['edges']);

		$this->assertSame(expected: ['assignee'], actual: $nodes['trigger']['config']['changedFields']);
		$this->assertSame(expected: ['!!' => [['var' => 'json.out.target']]], actual: $nodes['linked']['config']['condition']);
		$this->assertSame(expected: ['!' => [['var' => 'json.out.user']]], actual: $nodes['has-email']['config']['rules'][0]['condition']);
		$this->assertSame(expected: 'unassign', actual: $nodes['has-email']['config']['rules'][0]['output']);
		$this->assertSame(expected: ['request' => ['accountId' => null]], actual: $nodes['unassign']['config']['set']);
		$this->assertSame(expected: '/rest/api/3/issue/{{out.target}}/assignee', actual: $nodes['unassign-send']['config']['endpoint']);
		$this->assertSame(expected: 'PUT', actual: $nodes['unassign-send']['config']['method']);
		$this->assertSame(expected: 'request', actual: $nodes['unassign-send']['config']['bodyFrom']);
		$this->assertContains(needle: 'has-email>unassign', haystack: $edges);
		$this->assertContains(needle: 'unassign>unassign-send', haystack: $edges);
		$this->assertContains(needle: 'unassign-send>unassign-refusederror', haystack: $edges);
	}//end testAnEmptiedAssigneeUnassignsTheIssue()

	/**
	 * The assignee flow finds the Jira account by e-mail, sets it on the issue, and records an
	 * unmatched user or a missing e-mail address as a note instead of failing (REQ-JTS-022).
	 *
	 * @return void
	 */
	public function testAssigneeFlowWritesOrRecordsTheUnmatchedUser(): void {
		$flow  = $this->flow(name: 'jira-case-assignee');
		$nodes = array_column($flow['nodes'], null, 'id');
		$edges = array_map(static fn (array $edge): string => $edge['from'] . '>' . $edge['to'] . ($edge['fromExit'] ?? ''), $flow['edges']);

		$this->assertSame(expected: '/rest/api/3/user/search', actual: $nodes['find']['config']['endpoint']);
		$this->assertSame(expected: '{{out.email}}', actual: $nodes['find']['config']['query']['query']);
		$this->assertSame(expected: '/rest/api/3/issue/{{out.target}}/assignee', actual: $nodes['send']['config']['endpoint']);
		$this->assertSame(expected: 'PUT', actual: $nodes['send']['config']['method']);
		$this->assertSame(expected: ['request' => ['accountId' => ['var' => 'json.found.0.accountId']]], actual: ['request' => $nodes['request']['config']['compute']['request']]);
		$match = $nodes['matched']['config']['rules'][0]['condition'];
		$this->assertTrue(condition: (bool) JsonLogic::apply($match, ['json' => ['found' => [['accountId' => 'a1']]]]), message: 'one match is written');
		$this->assertFalse(condition: (bool) JsonLogic::apply($match, ['json' => ['found' => []]]), message: 'no match is recorded');
		$this->assertFalse(condition: (bool) JsonLogic::apply($match, ['json' => ['found' => [['accountId' => 'a1'], ['accountId' => 'a2']]]]), message: 'a search that matches two accounts never picks one');
		$this->assertContains(needle: 'matched>unmatched', haystack: $edges);
		$this->assertContains(needle: 'has-email>no-email', haystack: $edges);
		$this->assertContains(needle: 'send>refusederror', haystack: $edges);
		$this->assertStringContainsString(needle: 'has the e-mail address of the assignee', haystack: $nodes['unmatched']['config']['message']);
		$this->assertSame(expected: 'internal', actual: $nodes['unmatched']['config']['visibility']);
	}//end testAssigneeFlowWritesOrRecordsTheUnmatchedUser()

	/**
	 * A changed description is sent as Atlassian Document Format; an emptied one clears the issue's.
	 *
	 * @return void
	 */
	public function testDescriptionBecomesAdf(): void {
		$case = [
			'originSystem'     => 'jira-cloud',
			'originIdentifier' => 'CON-42',
			'description'      => "## Wat\n\n- **een**\n- twee",
		];

		$out    = $this->mapWith(slug: 'case-to-jira-issue-fields', input: ['case' => $case, 'changedFields' => ['description']]);
		$strong = [['type' => 'text', 'text' => 'een', 'marks' => [['type' => 'strong']]]];
		$this->assertSame(expected: ['description'], actual: array_keys($out['fields']['fields']));
		$this->assertSame(
			expected: [
				'type'    => 'doc',
				'version' => 1,
				'content' => [
					['type' => 'heading', 'attrs' => ['level' => 2], 'content' => [['type' => 'text', 'text' => 'Wat']]],
					[
						'type'    => 'bulletList',
						'content' => [
							['type' => 'listItem', 'content' => [['type' => 'paragraph', 'content' => $strong]]],
							['type' => 'listItem', 'content' => [['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'twee']]]]],
						],
					],
				],
			],
			actual: $out['fields']['fields']['description']
		);

		$case['description'] = '  ';
		$out = $this->mapWith(slug: 'case-to-jira-issue-fields', input: ['case' => $case, 'changedFields' => ['description']]);
		$this->assertSame(expected: ['fields' => ['description' => null]], actual: $out['fields']);
	}//end testDescriptionBecomesAdf()

	/**
	 * A status runs the project's transition, else the one for every project, else none with a reason.
	 *
	 * @return void
	 */
	public function testStatusRunsTheMappedTransition(): void {
		$settings = ['transitions' => ['*' => ['Afgehandeld' => '31'], 'CON' => ['In behandeling' => '21']]];
		$case     = ['originSystem' => 'jira-cloud', 'originIdentifier' => 'CON-42'];

		foreach (['In behandeling' => '21', 'Afgehandeld' => '31'] as $status => $id) {
			$out = $this->mapWith(
				slug: 'case-to-jira-transition',
				input: ['case' => $case + ['status' => $status], 'changedFields' => ['status'], 'settings' => $settings]
			);
			$this->assertSame(expected: 'CON-42', actual: $out['target'], message: $status);
			$this->assertSame(expected: ['transition' => ['id' => $id]], actual: $out['request'], message: $status);
			$this->assertSame(expected: '', actual: $out['missing'], message: $status);
		}

		$out = $this->mapWith(
			slug: 'case-to-jira-transition',
			input: ['case' => $case + ['status' => 'Nieuw'], 'changedFields' => ['status'], 'settings' => $settings]
		);
		$this->assertNull(actual: $out['request']);
		$this->assertStringContainsString(needle: 'Nieuw', haystack: $out['missing']);

		$out = $this->mapWith(
			slug: 'case-to-jira-transition',
			input: ['case' => $case + ['status' => 'Afgehandeld'], 'changedFields' => ['title'], 'settings' => $settings]
		);
		$this->assertNull(actual: $out['target']);
	}//end testStatusRunsTheMappedTransition()

	/**
	 * A Jira edit newer than the case change keeps Jira's value and logs the case value it overwrites;
	 * an older Jira edit, or a missing update time, lets the write go ahead (REQ-JTS-026).
	 *
	 * @return void
	 */
	public function testNewerJiraEditWins(): void {
		$case = [
			'originSystem'     => 'jira-cloud',
			'originIdentifier' => 'CON-42',
			'title'            => 'Case title',
			'@self'            => ['updated' => '2026-12-25T10:00:00+00:00'],
		];
		$out  = $this->mapWith(slug: 'case-to-jira-issue-fields', input: ['case' => $case, 'changedFields' => ['title']]);

		$jira   = ['fields' => ['updated' => '2026-12-25T11:30:00.000+0100']];
		$result = $this->mapWith(slug: 'case-jira-conflict', input: ['case' => $case, 'jira' => $jira, 'out' => $out]);
		$this->assertStringContainsString(needle: 'Jira changed CON-42 at 2026-12-25 10:30 UTC', haystack: (string)$result['note']);
		$this->assertStringContainsString(needle: 'title "Case title"', haystack: (string)$result['note']);

		$jira   = ['fields' => ['updated' => '2026-12-25T10:30:00.000+0100']];
		$result = $this->mapWith(slug: 'case-jira-conflict', input: ['case' => $case, 'jira' => $jira, 'out' => $out]);
		$this->assertSame(expected: '', actual: trim((string)($result['note'] ?? '')));

		$result = $this->mapWith(slug: 'case-jira-conflict', input: ['case' => $case, 'jira' => [], 'out' => $out]);
		$this->assertSame(expected: '', actual: trim((string)($result['note'] ?? '')));
		$status = ['target' => 'CON-42', 'request' => ['transition' => ['id' => '31']]];
		$jira   = ['fields' => ['updated' => '2026-12-25T11:30:00.000+0100']];
		$result = $this->mapWith(slug: 'case-jira-conflict', input: ['case' => $case + ['status' => 'Afgehandeld'], 'jira' => $jira, 'out' => $status]);
		$this->assertStringContainsString(needle: 'status "Afgehandeld"', haystack: (string)$result['note']);
	}//end testNewerJiraEditWins()

	/**
	 * A case change newer than the Jira edit lets the write go ahead and logs each Jira value it replaces;
	 * a Jira value equal to the case's, or a newer Jira edit, leaves `replaced` empty (REQ-JTS-026).
	 *
	 * @return void
	 */
	public function testNewerCaseChangeLogsTheReplacedJiraValue(): void {
		$case = [
			'originSystem'     => 'jira-cloud',
			'originIdentifier' => 'CON-42',
			'title'            => 'Case title',
			'description'      => 'New text',
			'@self'            => ['updated' => '2026-12-25T10:00:00+00:00'],
		];
		$out  = $this->mapWith(slug: 'case-to-jira-issue-fields', input: ['case' => $case, 'changedFields' => ['title', 'description']]);
		$adf  = [
			'type'    => 'doc',
			'version' => 1,
			'content' => [['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'Old text']]]],
		];

		$jira   = ['fields' => ['updated' => '2026-12-25T10:30:00.000+0100', 'summary' => 'Jira title', 'description' => $adf]];
		$result = $this->mapWith(slug: 'case-jira-conflict', input: ['case' => $case, 'jira' => $jira, 'out' => $out]);
		$this->assertSame(expected: '', actual: trim((string)($result['note'] ?? '')));
		$replaced = (string)$result['replaced'];
		$this->assertStringContainsString(needle: 'replaced the Jira title "Jira title" and description "Old text" of CON-42', haystack: $replaced);
		$this->assertStringContainsString(needle: 'which Jira last changed at 2026-12-25 09:30 UTC', haystack: $replaced);

		$jira   = ['fields' => ['updated' => '2026-12-25T10:30:00.000+0100', 'summary' => 'Case title', 'description' => $adf]];
		$result = $this->mapWith(slug: 'case-jira-conflict', input: ['case' => $case, 'jira' => $jira, 'out' => $out]);
		$this->assertStringNotContainsString(needle: 'title', haystack: (string)$result['replaced']);
		$this->assertStringContainsString(needle: 'description "Old text"', haystack: (string)$result['replaced']);

		$jira   = ['fields' => ['updated' => '2026-12-25T10:30:00.000+0100', 'summary' => 'Case title', 'description' => null]];
		$result = $this->mapWith(slug: 'case-jira-conflict', input: ['case' => ['description' => ''] + $case, 'jira' => $jira, 'out' => $out]);
		$this->assertSame(expected: '', actual: trim((string)($result['replaced'] ?? '')));

		$jira   = ['fields' => ['updated' => '2026-12-25T11:30:00.000+0100', 'summary' => 'Jira title']];
		$result = $this->mapWith(slug: 'case-jira-conflict', input: ['case' => $case, 'jira' => $jira, 'out' => $out]);
		$this->assertNotSame(expected: '', actual: trim((string)$result['note']));
		$this->assertSame(expected: '', actual: trim((string)($result['replaced'] ?? '')));

		$status = ['target' => 'CON-42', 'request' => ['transition' => ['id' => '31']]];
		$jira   = ['fields' => ['updated' => '2026-12-25T10:30:00.000+0100', 'status' => ['name' => 'In Progress']]];
		$result = $this->mapWith(slug: 'case-jira-conflict', input: ['case' => $case + ['status' => 'Afgehandeld'], 'jira' => $jira, 'out' => $status]);
		$this->assertStringContainsString(needle: 'replaced the Jira status "In Progress" of CON-42', haystack: (string)$result['replaced']);
	}//end testNewerCaseChangeLogsTheReplacedJiraValue()

	/**
	 * After a successful write, a non-empty `replaced` reaches an internal note on the case, and the
	 * issue read before the write asks Jira for the fields that write touches (REQ-JTS-026).
	 *
	 * @return void
	 */
	public function testReplacedValueIsNotedAfterTheWrite(): void {
		$fields = ['jira-case-outbound' => 'updated,summary,description', 'jira-case-transition' => 'updated,status'];
		foreach ($fields as $name => $query) {
			$flow  = json_decode((string)file_get_contents(self::PACKAGE . '/flows/' . $name . '.json'), true, 512, JSON_THROW_ON_ERROR);
			$nodes = array_column($flow['nodes'], null, 'id');
			$this->assertSame(expected: $query, actual: $nodes['current']['config']['query']['fields'], message: $name);

			$next = array_values(
				array_filter($flow['edges'], static fn (array $edge): bool => $edge['from'] === 'send' && isset($edge['fromExit']) === false)
			);
			$this->assertCount(expectedCount: 1, haystack: $next, message: $name);
			$filter = $nodes[$next[0]['to']];
			$this->assertSame(expected: 'openregister.filter', actual: $filter['type'], message: $name);
			$this->assertSame(expected: ['!!' => [['var' => 'json.conflict.replaced']]], actual: $filter['config']['condition'], message: $name);

			$note = array_values(array_filter($flow['edges'], static fn (array $edge): bool => $edge['from'] === $filter['id']));
			$this->assertCount(expectedCount: 1, haystack: $note, message: $name);
			$this->assertSame(expected: 'openregister.object-note', actual: $nodes[$note[0]['to']]['type'], message: $name);
			$this->assertSame(expected: 'internal', actual: $nodes[$note[0]['to']]['config']['visibility'], message: $name);
			$this->assertSame(expected: '{{conflict.replaced}}', actual: $nodes[$note[0]['to']]['config']['message'], message: $name);
		}
	}//end testReplacedValueIsNotedAfterTheWrite()

	/**
	 * A write Jira refuses takes the send step's error output to an internal note on the case,
	 * so the failure is visible there (REQ-JTS-026).
	 *
	 * @return void
	 */
	public function testRefusedWriteLeavesANote(): void {
		foreach (['jira-case-outbound', 'jira-case-transition', 'jira-note-outbound'] as $name) {
			$flow  = json_decode((string)file_get_contents(self::PACKAGE . '/flows/' . $name . '.json'), true, 512, JSON_THROW_ON_ERROR);
			$nodes = array_column($flow['nodes'], null, 'id');
			$this->assertSame(expected: 'branch', actual: ($nodes['send']['onError'] ?? null), message: $name);

			$error = array_values(
				array_filter($flow['edges'], static fn (array $edge): bool => $edge['from'] === 'send' && ($edge['fromExit'] ?? null) === 'error')
			);
			$this->assertCount(expectedCount: 1, haystack: $error, message: $name);

			$note = $nodes[$error[0]['to']];
			$this->assertSame(expected: 'openregister.object-note', actual: $note['type'], message: $name);
			$this->assertSame(expected: 'internal', actual: $note['config']['visibility'], message: $name);
			$this->assertStringContainsString(needle: '{{error.message}}', haystack: $note['config']['message'], message: $name);
		}
	}//end testRefusedWriteLeavesANote()

	/**
	 * A refused write marks the case with the fields still to send; a write Jira takes clears them,
	 * and the case's other properties stay as they were (REQ-JTS-026).
	 *
	 * @return void
	 */
	public function testRefusedWriteMarksTheCase(): void {
		$case = ['uuid' => 'c-1', 'properties' => [['name' => 'externeSleutel', 'value' => 'CON-42']]];
		$out  = ['target' => 'CON-42', 'fields' => ['fields' => ['summary' => 'New title']]];

		$mark = $this->mapWith(slug: 'jira-write-pending', input: ['case' => $case, 'out' => $out, 'error' => ['message' => 'HTTP 400']]);
		$this->assertSame(expected: ['title'], actual: $mark['pending']);
		$this->assertTrue(condition: $mark['changed']);
		$this->assertSame(expected: 'c-1', actual: $mark['uuid']);
		$this->assertSame(
			expected: [['name' => 'externeSleutel', 'value' => 'CON-42'], ['name' => 'jiraWritePending', 'value' => 'title']],
			actual: $mark['payload']['properties']
		);

		// A refused status on the same case adds to the mark.
		$case['properties'] = $mark['payload']['properties'];
		$status             = ['target' => 'CON-42', 'request' => ['transition' => ['id' => '31']]];
		$mark = $this->mapWith(slug: 'jira-write-pending', input: ['case' => $case, 'out' => $status, 'error' => ['message' => 'HTTP 409']]);
		$this->assertSame(expected: ['title', 'status'], actual: $mark['pending']);

		// Read only: no write was tried.
		$case['properties'] = $mark['payload']['properties'];
		$read = $this->mapWith(slug: 'jira-write-pending', input: ['case' => $case]);
		$this->assertSame(expected: ['title', 'status'], actual: $read['pending']);
		$this->assertFalse(condition: $read['changed']);

		// The retried title is taken: only status stays pending.
		$done = $this->mapWith(slug: 'jira-write-pending', input: ['case' => $case, 'out' => $out]);
		$this->assertSame(expected: ['status'], actual: $done['pending']);
		$this->assertSame(expected: 'status', actual: $done['payload']['properties'][1]['value']);

		// The last pending field taken removes the mark.
		$case['properties'] = $done['payload']['properties'];
		$done = $this->mapWith(slug: 'jira-write-pending', input: ['case' => $case, 'out' => $status]);
		$this->assertSame(expected: [], actual: $done['pending']);
		$this->assertSame(expected: [['name' => 'externeSleutel', 'value' => 'CON-42']], actual: $done['payload']['properties']);
	}//end testRefusedWriteMarksTheCase()

	/**
	 * The refused branch of each Jira case flow writes the mark, and a nightly retry flow per flow
	 * resends the marked fields and clears them only when Jira takes the write (REQ-JTS-026).
	 *
	 * @return void
	 */
	public function testRefusedWriteIsRetriedAtNight(): void {
		foreach (['jira-case-outbound', 'jira-case-transition'] as $name) {
			$flow  = $this->flow(name: $name);
			$nodes = array_column($flow['nodes'], null, 'id');
			$next  = array_column($flow['edges'], 'to', 'from');

			$this->assertSame(expected: 'mark-map', actual: ($next['refused'] ?? null), message: $name);
			$this->assertSame(expected: 'jira-write-pending', actual: $nodes['mark-map']['config']['mapping'], message: $name);
			$this->assertSame(expected: 'mark.payload', actual: $nodes['mark']['config']['payloadFrom'], message: $name);
			$this->assertContains(needle: $name . '-retry', haystack: $nodes['trigger']['config']['ignoreWritesFrom'], message: $name);

			$retry   = $this->flow(name: $name . '-retry');
			$retries = array_column($retry['nodes'], null, 'id');
			$this->assertSame(expected: 'openregister.trigger-schedule', actual: $retries['trigger']['type'], message: $name);
			$this->assertMatchesRegularExpression(pattern: '/^\d+ \d+ \* \* \*$/', string: $retries['trigger']['config']['cron'], message: $name);

			$body = array_column($retries['pages']['config']['body'], null, 'id');
			$ids  = array_keys($body);
			$this->assertSame(expected: $nodes['send']['config']['endpoint'], actual: $body['send']['config']['endpoint'], message: $name);
			$this->assertSame(expected: 'continue', actual: $body['send']['onError'], message: $name);
			$this->assertSame(expected: ['send', 'taken', 'clear-map', 'clear'], actual: array_slice($ids, -4), message: $name);
			$this->assertSame(expected: 'cleared.payload', actual: $body['clear']['config']['payloadFrom'], message: $name);
		}
	}//end testRefusedWriteIsRetriedAtNight()

	/**
	 * A public note Jira refused as a comment is kept on the case, once, in the order Jira refused it;
	 * a post Jira takes removes it, and the case's other properties stay as they were (REQ-JTS-026).
	 *
	 * @return void
	 */
	public function testRefusedNoteIsKeptOnTheCase(): void {
		$case  = [
			'uuid'             => 'c-1',
			'originSystem'     => 'jira-cloud',
			'originIdentifier' => 'CON-42',
			'properties'       => [['name' => 'externeSleutel', 'value' => 'CON-42']],
		];
		$first = $this->map(note: ['message' => 'First note.', 'actorDisplayName' => 'Anna'], case: $case);
		$other = $this->map(note: ['message' => 'Second note.', 'actorDisplayName' => 'Bram'], case: $case);
		$error = ['message' => 'HTTP 400'];

		$mark = $this->mapWith(slug: 'jira-note-pending', input: ['case' => $case, 'comment' => $first, 'error' => $error]);
		$this->assertTrue(condition: $mark['changed']);
		$this->assertSame(expected: 'c-1', actual: $mark['uuid']);
		$this->assertSame(expected: 'CON-42', actual: $mark['target']);
		$this->assertSame(expected: [['message' => 'First note.', 'payload' => $first['payload']]], actual: $mark['pending']);
		$this->assertSame(expected: 'externeSleutel', actual: $mark['payload']['properties'][0]['name']);
		$this->assertSame(expected: 'jiraNotesPending', actual: $mark['payload']['properties'][1]['name']);

		// A second refused note queues behind the first; the same note refused again is not added twice.
		$case['properties'] = $mark['payload']['properties'];
		$mark = $this->mapWith(slug: 'jira-note-pending', input: ['case' => $case, 'comment' => $other, 'error' => $error]);
		$case['properties'] = $mark['payload']['properties'];
		$again = $this->mapWith(slug: 'jira-note-pending', input: ['case' => $case, 'comment' => $first, 'error' => $error]);
		$this->assertFalse(condition: $again['changed']);
		$this->assertSame(expected: ['First note.', 'Second note.'], actual: array_column($again['pending'], 'message'));

		// Read only: the oldest comment is next.
		$read = $this->mapWith(slug: 'jira-note-pending', input: ['case' => $case]);
		$this->assertFalse(condition: $read['changed']);
		$this->assertSame(expected: ['message' => 'First note.', 'payload' => $first['payload'], 'target' => 'CON-42'], actual: $read['next']);

		// The first is taken: only the second stays.
		$done = $this->mapWith(slug: 'jira-note-pending', input: ['case' => $case, 'comment' => $read['next']]);
		$this->assertTrue(condition: $done['changed']);
		$this->assertSame(expected: ['Second note.'], actual: array_column($done['pending'], 'message'));

		// The last one taken removes the mark.
		$case['properties'] = $done['payload']['properties'];
		$done = $this->mapWith(slug: 'jira-note-pending', input: ['case' => $case, 'comment' => $other]);
		$this->assertSame(expected: [], actual: $done['pending']);
		$this->assertNull(actual: $done['next']);
		$this->assertSame(expected: [['name' => 'externeSleutel', 'value' => 'CON-42']], actual: $done['payload']['properties']);
	}//end testRefusedNoteIsKeptOnTheCase()

	/**
	 * The refused branch of `jira-note-outbound` keeps the comment on the case, and the nightly
	 * `jira-note-outbound-retry` posts it again, stamps the note and clears it only when Jira takes it (REQ-JTS-026).
	 *
	 * @return void
	 */
	public function testRefusedNoteIsPostedAgainAtNight(): void {
		$flow  = $this->flow(name: 'jira-note-outbound');
		$nodes = array_column($flow['nodes'], null, 'id');
		$next  = array_column($flow['edges'], 'to', 'from');

		$this->assertSame(expected: 'mark-map', actual: ($next['refused'] ?? null));
		$this->assertSame(expected: 'jira-note-pending', actual: $nodes['mark-map']['config']['mapping']);
		$this->assertSame(expected: 'mark.payload', actual: $nodes['mark']['config']['payloadFrom']);
		$this->assertContains(needle: 'jira-note-outbound-retry', haystack: $nodes['trigger']['config']['ignoreWritesFrom']);

		// The mark is a case update: the case flows do not echo it to Jira.
		foreach (['jira-case-outbound', 'jira-case-transition'] as $name) {
			$case = array_column($this->flow(name: $name)['nodes'], null, 'id');
			$this->assertContains(needle: 'jira-note-outbound', haystack: $case['trigger']['config']['ignoreWritesFrom'], message: $name);
			$this->assertContains(needle: 'jira-note-outbound-retry', haystack: $case['trigger']['config']['ignoreWritesFrom'], message: $name);
		}

		$retry   = $this->flow(name: 'jira-note-outbound-retry');
		$retries = array_column($retry['nodes'], null, 'id');
		$this->assertSame(expected: 'openregister.trigger-schedule', actual: $retries['trigger']['type']);
		$this->assertMatchesRegularExpression(pattern: '/^\d+ \d+ \* \* \*$/', string: $retries['trigger']['config']['cron']);

		$body = array_column($retries['pages']['config']['body'], null, 'id');
		$this->assertSame(expected: $nodes['send']['config']['endpoint'], actual: $body['send']['config']['endpoint']);
		$this->assertSame(expected: 'comment.payload', actual: $body['send']['config']['bodyFrom']);
		$this->assertSame(expected: 'continue', actual: $body['send']['onError']);
		$this->assertSame(expected: $nodes['stamp']['config'], actual: $body['stamp']['config']);
		$this->assertSame(expected: ['send', 'taken', 'sent-contract', 'stamp', 'stamp-commit', 'clear-map', 'clear'], actual: array_slice(array_keys($body), -7));
		$this->assertSame(expected: 'noteId', actual: $body['stamp']['config']['dedupe']);
		$this->assertArrayNotHasKey(key: 'externalId', array: $body['stamp']['config']);
		$this->assertSame(expected: 'jira-comments', actual: $body['sent-contract']['config']['synchronization']);
		$this->assertSame(expected: 'jira-note-pending', actual: $body['clear-map']['config']['mapping']);
		$this->assertSame(expected: 'cleared.payload', actual: $body['clear']['config']['payloadFrom']);

		$package = json_decode((string)file_get_contents(self::PACKAGE . '/integriq-configuration.json'), true, 512, JSON_THROW_ON_ERROR);
		$this->assertContains(needle: 'flows/jira-note-outbound-retry.json', haystack: $package['files']['flows']);
		$this->assertContains(needle: 'mappings/jira-note-pending.json', haystack: $package['files']['mappings']);
	}//end testRefusedNoteIsPostedAgainAtNight()

	/**
	 * Read a package flow.
	 *
	 * @param string $name The flow file name without extension.
	 *
	 * @return array<string, mixed>
	 */
	private function flow(string $name): array {
		$path = self::PACKAGE . '/flows/' . $name . '.json';

		return json_decode((string)file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
	}//end flow()

}//end class
