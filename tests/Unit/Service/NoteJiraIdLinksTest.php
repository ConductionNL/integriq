<?php

/**
 * The jira-comments contracts a case's synced notes still need.
 *
 * @category  Test
 * @package   OCA\Integriq\Tests\Unit\Service
 * @author    Conduction Development Team <dev@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 * @version   GIT: <git-id>
 * @link      https://conduction.nl
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service;

use OCA\Integriq\Service\NoteJiraIdLinks;
use PHPUnit\Framework\TestCase;

/**
 * Tests for NoteJiraIdLinks.
 *
 * @spec openspec/changes/jira-ids-on-contracts/specs/jira-tempo-sync/spec.md#requirement-existing-synced-notes-hand-their-jira-comment-ids-to-contracts
 */
class NoteJiraIdLinksTest extends TestCase {

	/**
	 * A synced note.
	 *
	 * @param integer $id        The note id.
	 * @param string  $commentId The Jira comment id.
	 *
	 * @return array<string, mixed>
	 */
	private static function jiraNote(int $id, string $commentId): array {
		return [
			'id'         => $id,
			'message'    => 'From Jira',
			'sourceLink' => [
				'system'     => 'jira',
				'externalId' => $commentId,
				'version'    => '2026-12-01T10:00:00.000+0100',
				'metadata'   => ['originalAuthor' => 'Ada', 'originalAuthorId' => 'acc-1'],
			],
		];
	}//end jiraNote()

	/**
	 * Only the Jira note without a contract gets one; a dossiq note and a linked note do not.
	 *
	 * @return void
	 */
	public function testOnlyAnUnlinkedJiraNoteGetsAContract(): void {
		$notes = [
			self::jiraNote(id: 7, commentId: '10042'),
			self::jiraNote(id: 8, commentId: '10041'),
			['id' => 9, 'message' => 'Written in dossiq'],
		];

		$missing = (new NoteJiraIdLinks())->missing(notes: $notes, linked: ['10041']);

		$this->assertCount(1, $missing);
		$this->assertSame('jira-comments', $missing[0]['synchronizationId']);
		$this->assertSame('10042', $missing[0]['originId']);
		$this->assertSame('7', $missing[0]['targetId']);
		$this->assertSame('acc-1', $missing[0]['originKey']);
		$this->assertSame(md5(serialize('2026-12-01T10:00:00.000+0100')), $missing[0]['originHash'], 'the hash the comment step computes, so the next sync skips it');
	}//end testOnlyAnUnlinkedJiraNoteGetsAContract()

	/**
	 * Every part of a long comment is linked on its own, and a part already handled in this run is not linked twice.
	 *
	 * @return void
	 */
	public function testEachPartIsLinkedOnce(): void {
		$notes = [
			self::jiraNote(id: 1, commentId: '10043#1'),
			self::jiraNote(id: 2, commentId: '10043#2'),
			self::jiraNote(id: 3, commentId: '10043#2'),
		];

		$ids = array_column((new NoteJiraIdLinks())->missing(notes: $notes, linked: []), 'originId');

		$this->assertSame(['10043#1', '10043#2'], $ids);
	}//end testEachPartIsLinkedOnce()

	/**
	 * A note from another system, or one without a comment id, is not a Jira note.
	 *
	 * @return void
	 */
	public function testOtherSourcesAreNotJiraNotes(): void {
		$links = new NoteJiraIdLinks();

		$this->assertNull($links->commentIdOf(note: ['sourceLink' => ['system' => 'github', 'externalId' => '5']]));
		$this->assertNull($links->commentIdOf(note: ['sourceLink' => ['system' => 'jira', 'externalId' => ' ']]));
		$this->assertSame('10042', $links->commentIdOf(note: self::jiraNote(id: 1, commentId: '10042')));
	}//end testOtherSourcesAreNotJiraNotes()
}//end class
