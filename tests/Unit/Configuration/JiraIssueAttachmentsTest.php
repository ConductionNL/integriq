<?php

/**
 * The attachment flow of the Jira package stores one file per attachment and never takes the list path.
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

use PHPUnit\Framework\TestCase;

/**
 * Reads the package files; nothing runs.
 */
class JiraIssueAttachmentsTest extends TestCase {

	/**
	 * The package root.
	 *
	 * @var string
	 */
	private const ROOT = __DIR__ . '/../../../configurations/atlassian-jira-tempo/';

	/**
	 * The upsert hands the written case to the attachment flow, beside the children, not after them.
	 *
	 * @return void
	 */
	public function testTheUpsertCallsTheAttachmentFlowAfterTheCaseIsCommitted(): void {
		$upsert = self::json(path: 'flows/jira-issue-upsert.json');
		$nodes  = array_column($upsert['nodes'], null, 'id');

		$this->assertSame('openregister.sub-flow', $nodes['attachments']['type']);
		$this->assertSame('jira-issue-attachments', $nodes['attachments']['config']['flow']);
		$this->assertTrue($nodes['attachments']['exit'] ?? false, 'attachments ends its branch');
		$edges = array_map(static fn (array $edge): array => [$edge['from'], $edge['to']], $upsert['edges']);
		$this->assertContains(['commit', 'attachments'], $edges);
	}//end testTheUpsertCallsTheAttachmentFlowAfterTheCaseIsCommitted()

	/**
	 * Each attachment is its own item and its own fetch, so the list path that deletes other files is never taken.
	 *
	 * @return void
	 */
	public function testEveryAttachmentIsFetchedAloneSoFilesPeopleAddedStay(): void {
		$flow  = self::json(path: 'flows/jira-issue-attachments.json');
		$nodes = array_column($flow['nodes'], null, 'id');

		$this->assertSame('openregister.explode', $nodes['each']['type']);
		$this->assertSame('issue.fields.attachment', $nodes['each']['config']['path']);
		$this->assertSame(['facts', 'written'], $nodes['each']['config']['keep']);
		$this->assertSame('openconnector.fetch-file', $nodes['fetch']['type']);
		$this->assertSame('jira-attachment-file', $nodes['fetch']['config']['rule']);
		$this->assertSame('facts.caseUuid', $nodes['fetch']['config']['objectIdPath']);

		$rule  = self::json(path: 'rules/jira-attachment-file.json');
		$fetch = $rule['configuration']['fetch_file'];
		$this->assertSame('fetch_file', $rule['type']);
		$this->assertSame('jira-cloud', $fetch['source']);
		$this->assertSame('fetch.file', $fetch['filePath']);
		$this->assertTrue($fetch['useLabelsAsTags']);
		$this->assertFalse($fetch['setPlaceholder']);
		$this->assertArrayNotHasKey('contentPath', $fetch, 'a content path would read the body into memory');
		$this->assertArrayNotHasKey('filenamePath', $fetch, 'a file name path would read the body into memory');

		$mapping = self::json(path: 'mappings/jira-attachment-file.json');
		$this->assertStringContainsString("'endpoint': '/rest/api/3/attachment/content/' ~ attachment.id", $mapping['mapping']['file']);
		$this->assertStringContainsString("'jira-attachment:' ~ attachment.id", $mapping['mapping']['file']);
	}//end testEveryAttachmentIsFetchedAloneSoFilesPeopleAddedStay()

	/**
	 * An attachment already on the case is filtered out before the fetch.
	 *
	 * @return void
	 */
	public function testAStoredAttachmentIsNotFetchedAgain(): void {
		$flow  = self::json(path: 'flows/jira-issue-attachments.json');
		$order = array_map(static fn (array $edge): string => $edge['from'] . '>' . $edge['to'], $flow['edges']);

		$this->assertContains('stored-map>not-stored', $order);
		$this->assertContains('not-stored>fetch', $order);
		$nodes = array_column($flow['nodes'], null, 'id');
		$this->assertSame('jira-attachment-stored', $nodes['stored-map']['config']['mapping']);
	}//end testAStoredAttachmentIsNotFetchedAgain()

	/**
	 * The package lists the new flow, mappings and rule, so an install brings them.
	 *
	 * @return void
	 */
	public function testThePackageListsTheNewFiles(): void {
		$files = self::json(path: 'integriq-configuration.json')['files'];

		$this->assertContains('flows/jira-issue-attachments.json', $files['flows']);
		$this->assertContains('mappings/jira-attachment-file.json', $files['mappings']);
		$this->assertContains('mappings/jira-attachment-stored.json', $files['mappings']);
		$this->assertSame(['rules/jira-attachment-file.json'], $files['rules']);
		foreach ($files as $list) {
			foreach ($list as $file) {
				$this->assertFileExists(self::ROOT . $file);
			}
		}
	}//end testThePackageListsTheNewFiles()

	/**
	 * One package file, decoded.
	 *
	 * @param string $path The path below the package root.
	 *
	 * @return array<string, mixed>
	 */
	private static function json(string $path): array {
		return json_decode((string)file_get_contents(self::ROOT . $path), true, 512, JSON_THROW_ON_ERROR);
	}//end json()
}//end class
