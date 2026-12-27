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
		$this->assertSame(['facts'], $nodes['each']['config']['keep']);
		$this->assertSame('openconnector.fetch-file', $nodes['fetch']['type']);
		$this->assertSame('jira-attachment-file', $nodes['fetch']['config']['rule']);
		$this->assertSame('facts.caseUuid', $nodes['fetch']['config']['objectIdPath']);

		$rule  = self::json(path: 'rules/jira-attachment-file.json');
		$fetch = $rule['configuration']['fetch_file'];
		$this->assertSame('fetch_file', $rule['type']);
		$this->assertSame('jira-cloud', $fetch['source']);
		$this->assertSame('fetch.file', $fetch['filePath']);
		$this->assertFalse($fetch['setPlaceholder']);
		$this->assertArrayNotHasKey('contentPath', $fetch, 'a content path would read the body into memory');
		$this->assertArrayNotHasKey('filenamePath', $fetch, 'a file name path would read the body into memory');

		$mapping = self::json(path: 'mappings/jira-attachment-file.json');
		$this->assertStringContainsString("'endpoint': '/rest/api/3/attachment/content/' ~ attachment.id", $mapping['mapping']['file']);
	}//end testEveryAttachmentIsFetchedAloneSoFilesPeopleAddedStay()

	/**
	 * The file holds no Jira id: the attachment id, author and date are kept on the contract.
	 *
	 * @return void
	 */
	public function testTheJiraIdsLiveOnTheContractNotOnTheFile(): void {
		$file = self::json(path: 'mappings/jira-attachment-file.json')['mapping']['file'];
		$this->assertStringContainsString("'tags': ['jira-attachment']", $file);
		$this->assertStringNotContainsString('accountId', $file);
		$this->assertStringNotContainsString("'jira-attachment:'", $file);

		$nodes = array_column(self::json(path: 'flows/jira-issue-attachments.json')['nodes'], null, 'id');
		$this->assertSame('openconnector.contract', $nodes['contract']['type']);
		$this->assertSame('jira-attachments', $nodes['contract']['config']['synchronization']);
		$this->assertSame('attachment.id', $nodes['contract']['config']['idPosition']);
		$this->assertSame('attachment.id', $nodes['contract']['config']['hashPosition'], 'an attachment never changes, so only its id is hashed');

		$commit = $nodes['commit'];
		$this->assertSame('openconnector.contract-commit', $commit['type']);
		$this->assertSame('jira-attachments', $commit['config']['synchronization']);
		$this->assertSame('attachmentContract', $commit['config']['contractPosition']);
		$this->assertSame('facts.caseUuid', $commit['config']['targetIdPosition']);
		$this->assertSame('fetch', $commit['config']['targetHashPosition'], 'without a target hash a contract never decides skip');
		$this->assertSame('attachment.filename', $commit['config']['originKeyPosition']);
		$this->assertSame('attachment.content', $commit['config']['originUrlPosition']);
		$this->assertSame('stored.note', $commit['config']['notePosition']);

		$note = self::json(path: 'mappings/jira-attachment-contract.json')['mapping']['note'];
		$this->assertStringContainsString('attachment.author.accountId', $note);
		$this->assertStringContainsString('attachment.created', $note);

		$sync = self::json(path: 'synchronizations/jira-attachments.json');
		$this->assertSame('jira-cloud', $sync['sourceId']);
		$this->assertStringContainsString('variables.projects', $sync['sourceConfig']['query']['jql'], 'the backfill read keeps the HR project out the same way the issue sync does');
	}//end testTheJiraIdsLiveOnTheContractNotOnTheFile()

	/**
	 * A committed attachment is filtered out before the fetch, and a fetch that saved nothing reaches the commit as an error.
	 *
	 * @return void
	 */
	public function testAStoredAttachmentIsNotFetchedAgainAndAFailedOneIsRetried(): void {
		$flow  = self::json(path: 'flows/jira-issue-attachments.json');
		$order = array_map(static fn (array $edge): string => $edge['from'] . '>' . $edge['to'], $flow['edges']);

		$this->assertSame(
			['trigger>attachments-enabled', 'attachments-enabled>each', 'each>contract', 'contract>not-stored', 'not-stored>file-map', 'file-map>note-map', 'note-map>fetch', 'fetch>commit'],
			$order
		);
		$nodes = array_column($flow['nodes'], null, 'id');
		$this->assertSame(
			['in' => [['var' => 'json.attachmentContract.outcome'], ['create', 'update']]],
			$nodes['not-stored']['config']['condition'],
			'a skip decision means the file is already stored'
		);
		$this->assertTrue($nodes['fetch']['config']['requireSaved'], 'a fetch that saved no file must not be committed');
		$this->assertSame('continue', $nodes['fetch']['onError'], 'one failed attachment does not stop the others');
		$this->assertTrue($nodes['commit']['exit'] ?? false);
	}//end testAStoredAttachmentIsNotFetchedAgainAndAFailedOneIsRetried()

	/**
	 * The package lists the new flow, mappings, rule and synchronization, so an install brings them.
	 *
	 * @return void
	 */
	public function testThePackageListsTheNewFiles(): void {
		$files = self::json(path: 'integriq-configuration.json')['files'];

		$this->assertContains('flows/jira-issue-attachments.json', $files['flows']);
		$this->assertContains('mappings/jira-attachment-file.json', $files['mappings']);
		$this->assertContains('mappings/jira-attachment-contract.json', $files['mappings']);
		$this->assertContains('synchronizations/jira-attachments.json', $files['synchronizations']);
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
