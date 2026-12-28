<?php

/**
 * The attachment backfill of the Jira package hands each written, readable case to the attachment flow, one page at a time.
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
 *
 * @spec openspec/changes/jira-attachments/specs/jira-tempo-sync/spec.md#requirement-jira-attachments-are-stored-with-their-cases-req-jts-036
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Configuration;

use JWadhams\JsonLogic;
use PHPUnit\Framework\TestCase;

/**
 * Reads the package files and evaluates the backfill's filters; nothing else runs.
 */
class JiraAttachmentsBackfillTest extends TestCase {

	/**
	 * The package root.
	 *
	 * @var string
	 */
	private const ROOT = __DIR__ . '/../../../configurations/atlassian-jira-tempo/';

	/**
	 * The backfill runs by hand and reads the attachments synchronization in slices, never through the issues cursor.
	 *
	 * @return void
	 */
	public function testTheBackfillReadsTheAttachmentIssuesInSlices(): void {
		$flow = self::json(path: 'flows/jira-attachments-backfill.json');
		$nodes = array_column(array: $flow['nodes'], column_key: null, index_key: 'id');

		$this->assertSame(expected: 'manual', actual: $flow['trigger']);
		$this->assertFalse(condition: $flow['enabled'], message: 'a backfill is not switched on by an import');
		$this->assertSame(expected: ['settings'], actual: $nodes['settings']['runConstants']);

		$pages = $nodes['pages'];
		$this->assertSame(expected: 'openregister.iterate', actual: $pages['type']);
		$this->assertSame(expected: 'openconnector.source-paginate', actual: $pages['config']['source']['type']);
		$this->assertSame(expected: 'jira-attachments', actual: $pages['config']['source']['config']['synchronization']);
		$this->assertSame(expected: '{{ settings.projects }}', actual: $pages['config']['source']['config']['variables']['projects']);
		$this->assertSame(expected: 10, actual: $pages['config']['passesPerRun']);
		$this->assertSame(expected: 600, actual: $pages['config']['maxSecondsPerRun']);
		$this->assertTrue(condition: $pages['config']['replaySafe'], message: 'a replayed slice skips committed attachments');
		$this->assertFalse(condition: $pages['config']['collect'], message: 'a page is not kept after it is handled');

		$sync = self::json(path: 'synchronizations/jira-attachments.json');
		$this->assertSame(expected: 'attachment,issuerestriction', actual: $sync['sourceConfig']['query']['fields']);
		$this->assertStringContainsString(needle: 'variables.projects', haystack: $sync['sourceConfig']['query']['jql']);
		$this->assertStringContainsString(needle: 'attachments is not EMPTY', haystack: $sync['sourceConfig']['query']['jql']);
	}//end testTheBackfillReadsTheAttachmentIssuesInSlices()

	/**
	 * Each issue reaches the attachment flow with its case uuid, after the restricted and case checks, in that order.
	 *
	 * @return void
	 */
	public function testEachIssueGoesToTheAttachmentFlowWithItsCase(): void {
		$body = self::body();
		$order = ['issues', 'tidy', 'facts', 'readable', 'case-read', 'case-written', 'case-tidy', 'attachments'];
		$this->assertSame(expected: $order, actual: array_keys(array: $body));

		$this->assertSame(expected: 'page.results', actual: $body['issues']['config']['path']);
		$this->assertSame(expected: 'issue', actual: $body['issues']['config']['as']);
		$this->assertSame(expected: 'jira-issue-facts', actual: $body['facts']['config']['mapping']);
		$this->assertSame(expected: 'facts', actual: $body['facts']['config']['output']);
		$this->assertSame(expected: '{{facts.caseUuid}}', actual: $body['case-read']['config']['filters']['id']);
		$this->assertSame(expected: 'case', actual: $body['case-read']['config']['schema']);
		$this->assertSame(expected: 'jira-issue-attachments', actual: $body['attachments']['config']['flow']);
		$this->assertTrue(condition: $body['attachments']['config']['wait'], message: 'a slice ends only when its files are stored');

		$facts = self::json(path: 'mappings/jira-issue-facts.json');
		$caseUuid = $facts['mapping']['caseUuid'];
		$this->assertStringContainsString(needle: "'jira:case:' ~ issue.id", haystack: $caseUuid, message: 'the backfill finds the case the upsert wrote');
	}//end testEachIssueGoesToTheAttachmentFlowWithItsCase()

	/**
	 * Only an issue known to be unrestricted passes, as in the upsert.
	 *
	 * @return void
	 */
	public function testARestrictedIssueIsSkipped(): void {
		$condition = self::body()['readable']['config']['condition'];

		$this->assertTrue(condition: (bool) JsonLogic::apply(logic: $condition, data: ['json' => ['facts' => ['restricted' => false]]]));
		$this->assertFalse(condition: (bool) JsonLogic::apply(logic: $condition, data: ['json' => ['facts' => ['restricted' => true]]]));
		$unknown = (bool) JsonLogic::apply(logic: $condition, data: ['json' => ['facts' => []]]);
		$this->assertFalse(condition: $unknown, message: 'an unknown restriction is not taken for none');
	}//end testARestrictedIssueIsSkipped()

	/**
	 * An issue whose case was never written is skipped, so no file is fetched for a case that does not exist.
	 *
	 * @return void
	 */
	public function testAnIssueWithoutACaseIsSkipped(): void {
		$condition = self::body()['case-written']['config']['condition'];

		$this->assertTrue(condition: (bool) JsonLogic::apply(logic: $condition, data: ['json' => ['caseFound' => [['id' => 'a']]]]));
		$this->assertFalse(condition: (bool) JsonLogic::apply(logic: $condition, data: ['json' => ['caseFound' => []]]));
		$this->assertFalse(condition: (bool) JsonLogic::apply(logic: $condition, data: ['json' => []]));
	}//end testAnIssueWithoutACaseIsSkipped()

	/**
	 * The package lists the backfill.
	 *
	 * @return void
	 */
	public function testThePackageListsTheBackfill(): void {
		$index = self::json(path: 'integriq-configuration.json');
		$this->assertContains(needle: 'flows/jira-attachments-backfill.json', haystack: $index['files']['flows']);
	}//end testThePackageListsTheBackfill()

	/**
	 * The steps of the backfill's page body, by id.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	private static function body(): array {
		$flow = self::json(path: 'flows/jira-attachments-backfill.json');
		$pages = array_column(array: $flow['nodes'], column_key: null, index_key: 'id')['pages'];

		return array_column(array: $pages['config']['body'], column_key: null, index_key: 'id');
	}//end body()

	/**
	 * A package file, decoded.
	 *
	 * @param string $path The path under the package root.
	 *
	 * @return array<string, mixed>
	 */
	private static function json(string $path): array {
		return json_decode(json: (string) file_get_contents(self::ROOT . $path), associative: true, depth: 512, flags: JSON_THROW_ON_ERROR);
	}//end json()
}//end class
