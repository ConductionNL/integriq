<?php

/**
 * Tempo worklogs map onto humaniq time entries as the importer maps them.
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
use OCA\Integriq\Service\JiraTempoSync\TempoWorklogMapper;
use PHPUnit\Framework\TestCase;

/**
 * REQ-JTS-005. The expected payloads were produced by jira-migration
 * `transform.split_humaniq_entry(transform.worklog_to_humaniq_entry(...))` and
 * `transform.worklog_provenance(...)` on the same synthetic worklogs, with the
 * pipeline's rounding to the cent applied to the hours.
 *
 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-tempo-worklogs-become-humaniq-time-entries-req-jts-005
 */
class TempoWorklogMapperTest extends TestCase {

	private const ISSUE_KEYS = ['10001' => 'ABC-12'];

	private const CASE_INDEX = ['ABC-12' => 'case-uuid-1'];

	/**
	 * A worklog of 1.5 hours on an issue whose case exists.
	 *
	 * @return array<string,mixed>
	 */
	private static function onIssue(): array {
		return [
			'tempoWorklogId'   => 4242,
			'issue'            => ['id' => 10001],
			'author'           => ['accountId' => 'acc-1'],
			'startDate'        => '2026-09-01',
			'timeSpentSeconds' => 5400,
			'billableSeconds'  => 5400,
			'description'      => 'Review',
			'createdAt'        => '2026-09-01T10:00:00.000+0200',
			'attributes'       => ['values' => [['key' => '_Acount_', 'value' => 'ACC1'], ['key' => '_WBSO_', 'value' => 'yes']]],
		];
	}//end onIssue()

	/**
	 * A leave booking becomes no time entry: it is a leave request, as in the importer.
	 *
	 * @return void
	 */
	public function testALeaveBookingBecomesNoEntry(): void {
		$mapper = new TempoWorklogMapper(issueKeys: self::ISSUE_KEYS, caseIndex: self::CASE_INDEX);
		foreach (['VERLOF', 'verlof', 'CONDUCTION'] as $account) {
			$worklog               = self::onIssue();
			$worklog['attributes'] = ['values' => [['key' => '_Acount_', 'value' => $account]]];

			$this->assertSame(expected: [], actual: $mapper->entries(worklog: $worklog), message: $account);
		}
	}//end testALeaveBookingBecomesNoEntry()

	/**
	 * The entry equals the importer's.
	 *
	 * @return void
	 */
	public function testAWorklogOnASyncedIssue(): void {
		$entries = (new TempoWorklogMapper(issueKeys: self::ISSUE_KEYS, caseIndex: self::CASE_INDEX))->entries(worklog: self::onIssue());

		$this->assertSame(
			expected: [
				[
					'@self'            => ['id' => '98a5d46e-e893-5e91-b710-a7a318632c36'],
					'employeeId'       => 'ca15fcb6-863c-561e-8fc8-07b1f19d649b',
					'date'             => '2026-09-01',
					'hours'            => 1.5,
					'description'      => 'Review',
					'origin'           => 'migration',
					'billable'         => true,
					'projectId'        => 'eb006cfb-0e3f-55f7-8024-80976150907b',
					'allocationKey'    => 'ACC1',
					'domainObjectType' => 'dossiq:case',
					'domainObjectRef'  => 'case-uuid-1',
				],
			],
			actual: $entries
		);
	}//end testAWorklogOnASyncedIssue()

	/**
	 * 50 hours on one day become three parts that add up, with the importer's ids.
	 *
	 * @return void
	 */
	public function testAWorklogOverTheCapIsSplit(): void {
		$worklog = [
			'tempoWorklogId'   => 4243,
			'issue'            => ['id' => 99999],
			'author'           => ['accountId' => 'acc-2'],
			'startDate'        => '2026-09-02',
			'timeSpentSeconds' => 180000,
			'description'      => '',
		];

		$entries = (new TempoWorklogMapper(issueKeys: self::ISSUE_KEYS, caseIndex: self::CASE_INDEX))->entries(worklog: $worklog);

		$this->assertSame(
			expected: ['5db4746c-d808-58b6-bdf8-97549a8f242f', 'a1d71555-1bc9-5c77-90c8-80686d88c755', 'f6343d15-6f41-571e-9df5-5bfe2b762d3a'],
			actual: array_map(static fn (array $entry): string => $entry['@self']['id'], $entries)
		);
		$this->assertSame(expected: [16.67, 16.67, 16.66], actual: array_column($entries, 'hours'));
		$this->assertSame(expected: 'b195efbc-9698-5f4b-9fa0-9dfab96f32d9', actual: $entries[2]['employeeId']);
		$this->assertNull(actual: $entries[0]['projectId']);
		$this->assertNull(actual: $entries[0]['domainObjectRef']);
		$this->assertFalse(condition: $entries[0]['billable']);
	}//end testAWorklogOverTheCapIsSplit()

	/**
	 * A long description is cut to 2,000 characters, marker included, and kept in full as provenance.
	 *
	 * @return void
	 */
	public function testALongDescriptionIsCutAndKept(): void {
		$worklog = self::onIssue();
		$worklog['description'] = str_repeat('é', 2500);

		$entry      = (new TempoWorklogMapper(issueKeys: self::ISSUE_KEYS, caseIndex: []))->entries(worklog: $worklog)[0];
		$provenance = (new TempoWorklogMapper(issueKeys: self::ISSUE_KEYS))->provenance(worklog: $worklog, customerByAccount: []);

		$this->assertSame(expected: 2000, actual: mb_strlen($entry['description']));
		$this->assertStringEndsWith(suffix: ' [...]', string: $entry['description']);
		$this->assertSame(expected: $worklog['description'], actual: $provenance['fullDescription']);
		$this->assertNull(actual: $entry['domainObjectType']);
	}//end testALongDescriptionIsCutAndKept()

	/**
	 * The provenance equals the importer's.
	 *
	 * @return void
	 */
	public function testTheProvenanceKeepsAccountCustomerAndWbso(): void {
		$provenance = (new TempoWorklogMapper(issueKeys: self::ISSUE_KEYS))->provenance(worklog: self::onIssue(), customerByAccount: ['ACC1' => 'CUST1']);

		$this->assertSame(
			expected: [
				'timeEntry'           => '98a5d46e-e893-5e91-b710-a7a318632c36',
				'tempoWorklogId'      => 4242,
				'jiraIssueId'         => '10001',
				'jiraIssueKey'        => 'ABC-12',
				'tempoAccount'        => 'ACC1',
				'tempoCustomer'       => 'CUST1',
				'wbso'                => 'yes',
				'jiraAuthorAccountId' => 'acc-1',
				'createdAt'           => '2026-09-01T10:00:00.000+02:00',
				'updatedAt'           => null,
				'fullDescription'     => null,
			],
			actual: $provenance
		);
	}//end testTheProvenanceKeepsAccountCustomerAndWbso()

	/**
	 * A worklog without a Tempo id is refused, as the importer refuses it.
	 *
	 * @return void
	 */
	public function testAWorklogWithoutAnIdIsRefused(): void {
		$this->expectException(exception: InvalidArgumentException::class);
		(new TempoWorklogMapper(issueKeys: [], caseIndex: []))->entries(worklog: ['issue' => ['id' => 1]]);
	}//end testAWorklogWithoutAnIdIsRefused()
}//end class
