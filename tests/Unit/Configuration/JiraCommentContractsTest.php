<?php

/**
 * Synced Jira comments are linked to their notes through `jira-comments` contracts.
 *
 * @category  Test
 * @package   OCA\Integriq\Tests\Unit\Configuration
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

namespace OCA\Integriq\Tests\Unit\Configuration;

use PHPUnit\Framework\TestCase;

/**
 * The inbound and outbound comment flows open and commit a `jira-comments` contract per comment.
 *
 * @spec openspec/changes/jira-ids-on-contracts/specs/jira-tempo-sync/spec.md
 */
class JiraCommentContractsTest extends TestCase {

	/**
	 * Each comment part gets a contract, the note is written only for a new or changed comment,
	 * and the contract is committed with the note as its target.
	 *
	 * @return void
	 * @spec   openspec/changes/jira-ids-on-contracts/specs/jira-tempo-sync/spec.md
	 */
	public function testInboundCommentPartsGoThroughAContract(): void {
		$flow  = self::flow(name: 'jira-issue-children');
		$nodes = self::nodes(flow: $flow);

		$contract = $nodes['comment-contract'];
		$this->assertSame('openconnector.contract', $contract['type']);
		$this->assertSame('jira-comments', $contract['config']['synchronization']);
		$this->assertSame('part.externalId', $contract['config']['idPosition'], 'a part of a long comment has its own contract');
		$this->assertSame('note.sourceVersion', $contract['config']['hashPosition'], 'an unchanged comment keeps its hash');

		$this->assertSame(['create', 'update'], $nodes['comment-changed']['config']['condition']['in'][1]);

		$commit = $nodes['comment-commit'];
		$this->assertSame('openconnector.contract-commit', $commit['type']);
		$this->assertSame('jira-comments', $commit['config']['synchronization']);
		$this->assertSame('_note.noteId', $commit['config']['targetIdPosition']);
		$this->assertTrue($commit['exit'] ?? false);

		$this->assertSame(
			expected: [['note-parts', 'comment-contract'], ['comment-contract', 'comment-changed'], ['comment-changed', 'note'], ['note', 'comment-commit']],
			actual: self::path(flow: $flow, from: 'note-parts')
		);
	}//end testInboundCommentPartsGoThroughAContract()

	/**
	 * A note posted to Jira links the new comment id to the note, with the same hash the inbound
	 * step computes, so the comment is not filed a second time when it comes back.
	 *
	 * @return void
	 * @spec   openspec/changes/jira-ids-on-contracts/specs/jira-tempo-sync/spec.md
	 */
	public function testOutboundCommentIsLinkedToItsNote(): void {
		$flow  = self::flow(name: 'jira-note-outbound');
		$nodes = self::nodes(flow: $flow);

		$this->assertSame('jira-comments', $nodes['sent-contract']['config']['synchronization']);
		$this->assertSame('sent.id', $nodes['sent-contract']['config']['idPosition']);
		$this->assertSame('sent.updated', $nodes['sent-contract']['config']['hashPosition']);
		$this->assertSame('_note.noteId', $nodes['sent-commit']['config']['targetIdPosition']);
		$this->assertSame(
			expected: [['stamp', 'sent-contract'], ['sent-contract', 'sent-commit']],
			actual: self::path(flow: $flow, from: 'stamp')
		);
	}//end testOutboundCommentIsLinkedToItsNote()

	/**
	 * A shipped flow of the Jira package.
	 *
	 * @param string $name The flow's file name without `.json`.
	 *
	 * @return array<string, mixed>
	 */
	private static function flow(string $name): array {
		$path = dirname(__DIR__, 3) . '/configurations/atlassian-jira-tempo/flows/' . $name . '.json';
		return json_decode(json: (string) file_get_contents(filename: $path), associative: true, flags: JSON_THROW_ON_ERROR);
	}//end flow()

	/**
	 * The flow's nodes by id.
	 *
	 * @param array<string, mixed> $flow The flow.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	private static function nodes(array $flow): array {
		return array_column(array: $flow['nodes'], column_key: null, index_key: 'id');
	}//end nodes()

	/**
	 * The edges walked from one node while each step has a single next step.
	 *
	 * @param array<string, mixed> $flow The flow.
	 * @param string               $from The node to start from.
	 *
	 * @return list<array{0: string, 1: string}>
	 */
	private static function path(array $flow, string $from): array {
		$path = [];
		while (true) {
			$next = array_values(array: array_filter(array: $flow['edges'], callback: static fn (array $edge): bool => $edge['from'] === $from));
			if (count($next) !== 1) {
				return $path;
			}

			$path[] = [$from, $next[0]['to']];
			$from   = $next[0]['to'];
		}
	}//end path()
}//end class
