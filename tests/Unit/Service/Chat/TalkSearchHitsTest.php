<?php

/**
 * Unit tests for TalkSearchHits: Talk's search entries as REQ-DCC-004 hits within a period.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service\Chat
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 *
 * @spec openspec/specs/document-cms-connectors/spec.md#requirement-nextcloud-talk-is-a-searchable-source-as-the-requesting-person-req-dcc-011
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\Chat;

use OCA\Integriq\Service\Chat\TalkSearchHits;
use OCP\Search\SearchResultEntry;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * Each entry with a conversation, a message id and a time inside the period becomes a hit.
 */
#[CoversClass(TalkSearchHits::class)]
class TalkSearchHitsTest extends TestCase {

	/**
	 * 2025-03-03T09:00:00Z.
	 */
	private const AT = 1740992400;

	/**
	 * A Talk search entry.
	 *
	 * @param array<string,string> $attributes The attributes.
	 *
	 * @return SearchResultEntry
	 */
	private static function entry(array $attributes): SearchResultEntry {
		$entry = new SearchResultEntry('', 'Project Stationsplein', 'P. Jansen: de tekening', '/call/abc123#message_42');
		foreach ($attributes as $key => $value) {
			$entry->addAttribute($key, $value);
		}

		return $entry;
	}//end entry()

	public function testAnEntryBecomesAFullHit(): void {
		$entry = self::entry(['conversation' => 'abc123', 'messageId' => '42', 'timestamp' => (string)self::AT, 'actorId' => 'pjansen']);

		self::assertSame(
			[[
				'sourceSlug' => 'nextcloud-talk',
				'remoteId' => 'chatMessage:talk:abc123:42',
				'title' => 'Project Stationsplein',
				'mimeType' => 'text/plain',
				'sizeBytes' => null,
				'modifiedAt' => '2025-03-03T09:00:00+00:00',
				'modifiedByLabel' => 'pjansen',
				'path' => null,
				'previewUrl' => '/call/abc123#message_42',
				'snippet' => 'P. Jansen: de tekening',
				'score' => null,
				'entityType' => 'chatMessage',
				'platform' => 'nextcloud-talk',
				'conversationId' => 'abc123',
			]],
			(new TalkSearchHits())->fromEntries([$entry], null, null)
		);
	}//end testAnEntryBecomesAFullHit()

	public function testUnreadableEntriesAreLeftOutAndTheOrderIsKept(): void {
		$first = self::entry(['conversation' => 'abc123', 'messageId' => '1', 'timestamp' => (string)self::AT]);
		$second = self::entry(['conversation' => 'def456', 'messageId' => '2', 'timestamp' => (string)self::AT]);
		$entries = [
			$first,
			'not an entry',
			self::entry(['messageId' => '3', 'timestamp' => (string)self::AT]),
			self::entry(['conversation' => 'abc123', 'timestamp' => (string)self::AT]),
			$second,
		];

		$hits = (new TalkSearchHits())->fromEntries($entries, null, null);

		self::assertSame(['chatMessage:talk:abc123:1', 'chatMessage:talk:def456:2'], array_column($hits, 'remoteId'));
		self::assertSame('', $hits[0]['modifiedByLabel']);
	}//end testUnreadableEntriesAreLeftOutAndTheOrderIsKept()

	public function testThePeriodIsWholeUtcDaysFromInclusiveToInclusive(): void {
		$hits = new TalkSearchHits();
		$at = fn (int $timestamp): array => [self::entry(['conversation' => 'abc123', 'messageId' => '42', 'timestamp' => (string)$timestamp])];
		$dayStart = 1740960000;
		// 2025-03-03T00:00:00Z.
		$nextDay = $dayStart + 86400;

		self::assertCount(1, $hits->fromEntries($at($dayStart), '2025-03-03', '2025-03-03'));
		self::assertCount(1, $hits->fromEntries($at($nextDay - 1), '2025-03-03', '2025-03-03'));
		self::assertCount(0, $hits->fromEntries($at($nextDay), '2025-03-03', '2025-03-03'));
		self::assertCount(0, $hits->fromEntries($at($dayStart - 1), '2025-03-03', null));
		self::assertCount(1, $hits->fromEntries($at($dayStart - 1), null, '2025-03-02'));
	}//end testThePeriodIsWholeUtcDaysFromInclusiveToInclusive()

	public function testAnUnreadableBoundIsNoBound(): void {
		$entries = [self::entry(['conversation' => 'abc123', 'messageId' => '42', 'timestamp' => (string)self::AT])];

		self::assertCount(1, (new TalkSearchHits())->fromEntries($entries, '3 March 2025', '2025-3-1'));
		self::assertCount(1, (new TalkSearchHits())->fromEntries($entries, '2025-02-31x', ''));
	}//end testAnUnreadableBoundIsNoBound()
}//end class
