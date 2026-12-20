<?php

/**
 * The CRM assembly matches the importer's build_objects and scrubs first.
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

use OCA\Integriq\Service\JiraTempoSync\CrmAssignees;
use OCA\Integriq\Service\JiraTempoSync\CrmObjects;
use OCA\Integriq\Service\JiraTempoSync\CrmPayloads;
use OCA\Integriq\Service\JiraTempoSync\CrmText;
use PHPUnit\Framework\TestCase;

/**
 * Expected values in fixtures/crm-objects.json were computed with jira-migration
 * `importer/pipelines/crm.py` `build_objects` in a dry run on the same synthetic
 * dump (20 Dec 2026). The synthetic text holds nothing to redact, so the scrubbed
 * text equals the importer's plain text.
 *
 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-ids-are-identical-to-the-python-importers-req-jts-003
 */
class CrmObjectsTest extends TestCase {
	/**
	 * Leads, tickets, the SLA policy and the counts equal the importer's.
	 *
	 * @return void
	 */
	public function testTheAssemblyIsTheImporters(): void {
		$fixture  = json_decode((string)file_get_contents(__DIR__ . '/fixtures/crm-objects.json'), true);
		$expected = $fixture['built'];
		$objects  = new CrmObjects(
			userMap: $fixture['userMap'],
			customers: (new CrmPayloads())->customers(accounts: $fixture['accounts']),
			pipelines: ['sales' => '<pipeline:Sales>', 'service' => '<pipeline:Service>'],
			assignees: new CrmAssignees(jiraUsers: $fixture['users'], instanceUsers: null)
		);
		$lookups  = array_values(
			array_filter($fixture['issues'], fn (array $issue): bool => in_array($issue['fields']['issuetype']['name'], ['Epic', 'Sales Kanaal'], true))
		);

		$read  = ['issues' => $fixture['issues'], 'lookups' => $lookups, 'comments' => $fixture['comments']];
		$built = $objects->build(read: $read, migratedAt: '2026-12-20T12:00:00+00:00');

		self::assertSame(expected: $expected['slaPolicy'], actual: $built['slaPolicy']);
		self::assertSame(expected: $expected['leads'], actual: $built['leads']);
		self::assertSame(expected: $expected['tickets'], actual: $built['tickets']);
		self::assertSame(expected: $expected['sourceCounts'], actual: $built['sourceCounts']);
		self::assertSame(expected: $expected['organisations'], actual: $built['organisations']);
		self::assertSame(expected: $expected['unmatchedAccounts'], actual: $built['unmatchedAccounts']);
		self::assertSame(expected: $expected['assignees'], actual: $built['assignees']);
		self::assertSame(expected: [], actual: $built['scrubFindings']);
	}//end testTheAssemblyIsTheImporters()

	/**
	 * Title, description and comments are redacted before they reach a payload.
	 *
	 * @return void
	 */
	public function testTextIsScrubbedFirst(): void {
		$iban  = 'NL91ABNA0417164300';
		$issue = ['key' => 'BKISS-9', 'fields' => ['summary' => 'Betaling naar ' . $iban, 'description' => null]];

		$prepared = (new CrmText(userMap: []))->prepare(
			issue: $issue,
			comments: [['created' => '2026-01-01T10:00:00.000+0100', 'body' => 'IBAN ' . $iban, 'author' => ['accountId' => 'x', 'displayName' => 'X Y']]]
		);

		self::assertStringNotContainsString(needle: $iban, haystack: json_encode(value: $prepared['text']));
		self::assertStringContainsString(needle: '[REDACTED:', haystack: $prepared['text']['summary']);
		self::assertSame(expected: ['x-y'], actual: $prepared['authors']);
		self::assertSame(expected: 2, actual: array_sum($prepared['findings']));
	}//end testTextIsScrubbedFirst()
}//end class
