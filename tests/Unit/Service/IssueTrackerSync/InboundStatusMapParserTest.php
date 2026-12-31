<?php

/**
 * Tests for the inbound status map parser.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service\IssueTrackerSync
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\IssueTrackerSync;

use OCA\Integriq\Service\IssueTrackerSync\InboundStatusMapParser;
use PHPUnit\Framework\TestCase;

/**
 * Only label and state keys onto a non-empty status survive, per non-empty case type.
 *
 * @spec openspec/changes/conduction-issues-import/specs/issue-tracker-sync/spec.md#requirement-an-imported-issue-lands-in-the-case-status-its-tracker-state-maps-onto
 */
class InboundStatusMapParserTest extends TestCase {

	/**
	 * Valid entries are kept, lower-cased and trimmed; the rest is dropped.
	 *
	 * @return void
	 */
	public function testKeepsOnlyLabelAndStateKeysOntoAStatus(): void {
		$parsed = (new InboundStatusMapParser())->parse(
			value: [
				'issue-uuid' => ['Label:In-Review' => ' In review ', 'STATE:closed' => 'Gesloten', 'state:other' => 'x', 'label:empty' => ' ', 'label:number' => 3],
				'empty-uuid' => ['state:pending' => 'x'],
				''           => ['state:open' => 'x'],
				7            => ['state:open' => 'x'],
			]
		);

		$this->assertSame(['issue-uuid' => ['label:in-review' => 'In review', 'state:closed' => 'Gesloten']], $parsed);
	}//end testKeepsOnlyLabelAndStateKeysOntoAStatus()

	/**
	 * A value that is not a map gives an empty map.
	 *
	 * @return void
	 */
	public function testANonMapGivesAnEmptyMap(): void {
		$this->assertSame([], (new InboundStatusMapParser())->parse(value: null));
		$this->assertSame([], (new InboundStatusMapParser())->parse(value: ['issue-uuid' => 'Gesloten']));
	}//end testANonMapGivesAnEmptyMap()
}//end class
