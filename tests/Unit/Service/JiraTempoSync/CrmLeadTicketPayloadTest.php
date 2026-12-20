<?php

/**
 * The CRM lead and ticket payloads match the importer.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service\JiraTempoSync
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

namespace OCA\Integriq\Tests\Unit\Service\JiraTempoSync;

use InvalidArgumentException;
use OCA\Integriq\Service\JiraTempoSync\CrmAssignees;
use OCA\Integriq\Service\JiraTempoSync\CrmLeadPayload;
use OCA\Integriq\Service\JiraTempoSync\CrmTicketPayload;
use OCA\Integriq\Service\JiraTempoSync\CrmValues;
use PHPUnit\Framework\TestCase;

/**
 * Expected values in fixtures/crm-lead-ticket.json were computed with jira-migration
 * `importer/pipelines/crm.py` (lead_payload, ticket_payload, Assignees) on the same
 * synthetic input (20 Dec 2026), both with and without the instance's accounts.
 *
 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-ids-are-identical-to-the-python-importers-req-jts-003
 */
class CrmLeadTicketPayloadTest extends TestCase {
	/**
	 * The fixture.
	 *
	 * @var array<string, mixed>
	 */
	private array $fixture;

	/**
	 * Load the fixture.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		$this->fixture = json_decode((string)file_get_contents(__DIR__ . '/fixtures/crm-lead-ticket.json'), true);
	}//end setUp()

	/**
	 * The user map equals `build_user_map`.
	 *
	 * @return void
	 */
	public function testTheUserMapIsTheImporters(): void {
		$assignees = new CrmAssignees(jiraUsers: $this->fixture['jiraUsers'], instanceUsers: null);

		self::assertSame(expected: $this->fixture['userMap'], actual: $assignees->userMap());
	}//end testTheUserMapIsTheImporters()

	/**
	 * Every lead equals the importer's, verified and unverified, and the counts match.
	 *
	 * @return void
	 */
	public function testLeadsAndTicketsAreTheImporters(): void {
		foreach ([false, true] as $round => $verified) {
			$instance = null;
			if ($verified === true) {
				$instance = $this->fixture['instanceUsers'];
			}

			$assignees = new CrmAssignees(jiraUsers: $this->fixture['jiraUsers'], instanceUsers: $instance);
			$leads     = new CrmLeadPayload(
				pipeline: 'pipe-sales',
				channels: $this->fixture['channels'],
				epics: $this->fixture['epics'],
				userMap: $this->fixture['userMap'],
				assignees: $assignees
			);
			$tickets   = new CrmTicketPayload(
				pipeline: 'pipe-service',
				epics: $this->fixture['epics'],
				userMap: $this->fixture['userMap'],
				assignees: $assignees
			);

			foreach ($this->fixture['leads'] as $case) {
				if ($case['verified'] !== $verified) {
					continue;
				}

				$organisation = null;
				if ($case['issue']['key'] === 'AQ-12') {
					$organisation = 'Gemeente X';
				}

				$text   = $this->fixture['text'];
				$actual = $leads->payload(issue: $case['issue'], prepared: ['text' => $text, 'authors' => ['anna', null], 'organisation' => $organisation]);
				self::assertSame(expected: $case['expected'], actual: $actual, message: $case['issue']['key']);
			}

			foreach ($this->fixture['tickets'] as $case) {
				if ($case['verified'] !== $verified) {
					continue;
				}

				[$organisation, $sla] = [null, null];
				if ($case['project'] === 'BKISS') {
					[$organisation, $sla] = ['Provincie Y', $this->fixture['sla']];
				}

				$text = ['summary' => '', 'description' => 'beschrijving', 'comments' => [$this->fixture['text']['comments'][0]]];
				self::assertSame(
					expected: $case['expected'],
					actual: $tickets->payload(
						issue: $case['issue'],
						prepared: [
							'text'         => $text,
							'authors'      => [null],
							'project'      => $case['project'],
							'organisation' => $organisation,
							'slaPolicy'    => $sla,
						]
					),
					message: $case['issue']['key']
				);
			}

			self::assertSame(expected: $this->fixture['reports'][$round], actual: $assignees->report());
		}//end foreach
	}//end testLeadsAndTicketsAreTheImporters()

	/**
	 * Without an Assignees index the lead falls back to the importer's slug.
	 *
	 * @return void
	 */
	public function testALeadWithoutAssigneesUsesTheSlug(): void {
		$case  = $this->fixture['leadNoAssignees'];
		$leads = new CrmLeadPayload(pipeline: 'p', channels: [], epics: [], userMap: $this->fixture['userMap']);

		$actual = $leads->payload(issue: $case['issue'], prepared: ['text' => $this->fixture['text'], 'authors' => [], 'organisation' => null]);
		self::assertSame(expected: $case['expected'], actual: $actual);
	}//end testALeadWithoutAssigneesUsesTheSlug()

	/**
	 * Unmapped statuses and issue types are refused.
	 *
	 * @return void
	 */
	public function testUnmappedValuesAreRefused(): void {
		$leads   = new CrmLeadPayload(pipeline: 'p', channels: [], epics: [], userMap: []);
		$tickets = new CrmTicketPayload(pipeline: 'p', epics: [], userMap: []);

		$refused = 0;
		$ticket  = fn (array $fields) => $tickets->payload(
			issue: ['key' => 'B-1', 'fields' => $fields],
			prepared: ['text' => [], 'authors' => [], 'project' => 'B', 'organisation' => null, 'slaPolicy' => null]
		);
		$calls   = [
			fn () => $leads->payload(
				issue: ['key' => 'AQ-1', 'fields' => ['status' => ['name' => '?']]],
				prepared: ['text' => [], 'authors' => [], 'organisation' => null]
			),
			fn () => $ticket(['status' => ['name' => 'Raar'], 'issuetype' => ['name' => 'Bug']]),
			fn () => $ticket(['status' => ['name' => 'Actief'], 'issuetype' => ['name' => 'Epic']]),
		];
		foreach ($calls as $call) {
			try {
				$call();
			} catch (InvalidArgumentException) {
				$refused++;
			}
		}

		self::assertSame(expected: 3, actual: $refused);
	}//end testUnmappedValuesAreRefused()

	/**
	 * Python truthiness and the date helpers.
	 *
	 * @return void
	 */
	public function testTheValueHelpers(): void {
		$values = new CrmValues();

		self::assertNull(actual: $values->date(value: ''));
		self::assertSame(expected: '2026-01-02', actual: $values->date(value: '2026-01-02T10:00:00.000+0100'));
		self::assertNull(actual: $values->datetime(value: '  '));
		self::assertSame(expected: '2026-01-02', actual: $values->datetime(value: '2026-01-02'));
		self::assertSame(expected: '2026-01-02T10:00:00Z', actual: $values->datetime(value: '2026-01-02T10:00:00Z'));
		self::assertSame(expected: '', actual: $values->text(value: null));
		self::assertSame(expected: ['a', ['b' => 1]], actual: $values->simplify(value: [['name' => 'a'], ['b' => 1, 'c' => null]]));
		self::assertFalse(condition: $values->falsy(value: '0'));
		self::assertTrue(condition: $values->falsy(value: []));
	}//end testTheValueHelpers()
}//end class
