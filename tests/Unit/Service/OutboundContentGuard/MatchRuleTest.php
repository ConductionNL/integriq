<?php

/**
 * Tests for MatchRule, what one detector pattern looks for.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service\OutboundContentGuard
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * @link https://www.integriq.nl
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\OutboundContentGuard;

use OCA\Integriq\Service\OutboundContentGuard\Candidate;
use OCA\Integriq\Service\OutboundContentGuard\MatchRule;
use PHPUnit\Framework\TestCase;

/**
 * A rule keeps every match without a check, and with a check only the matches it accepts.
 *
 * @spec openspec/changes/archive/2026-12-20-case-publish-to-github/specs/outbound-content-guard/spec.md#requirement-every-publish-passes-the-outbound-content-guard-req-ocg-001
 */
final class MatchRuleTest extends TestCase {
	/**
	 * A rule carries its pattern and type, and defaults to the whole match and no check.
	 *
	 * @return void
	 */
	public function testDefaultsToTheWholeMatchAndNoCheck(): void {
		$rule = new MatchRule(pattern: '/\d{9}/', type: 'bsn');

		self::assertSame(expected: '/\d{9}/', actual: $rule->pattern);
		self::assertSame(expected: 'bsn', actual: $rule->type);
		self::assertSame(expected: 0, actual: $rule->group);
		self::assertNull(actual: $rule->accept);
	}//end testDefaultsToTheWholeMatchAndNoCheck()

	/**
	 * Without a check every match is kept.
	 *
	 * @return void
	 */
	public function testKeepsEveryMatchWithoutACheck(): void {
		$rule = new MatchRule(pattern: '/x/', type: 'secret', group: 1);

		self::assertSame(expected: 1, actual: $rule->group);
		self::assertTrue(condition: $rule->keeps(candidate: new Candidate(value: 'x', at: 0, text: 'x')));
	}//end testKeepsEveryMatchWithoutACheck()

	/**
	 * The check receives the candidate and decides; only a literal true keeps it.
	 *
	 * @return void
	 */
	public function testTheCheckDecidesAndOnlyTrueKeeps(): void {
		$seen = [];
		$rule = new MatchRule(
			pattern: '/\d+/',
			type: 'number',
			accept: static function (Candidate $candidate) use (&$seen) {
				$seen[] = $candidate->value;
				return match ($candidate->value) {
					'1' => true,
					'2' => 1,
					default => false,
				};
			}
		);

		self::assertTrue(condition: $rule->keeps(candidate: new Candidate(value: '1', at: 0, text: '1 2 3')));
		self::assertFalse(condition: $rule->keeps(candidate: new Candidate(value: '2', at: 2, text: '1 2 3')));
		self::assertFalse(condition: $rule->keeps(candidate: new Candidate(value: '3', at: 4, text: '1 2 3')));
		self::assertSame(expected: ['1', '2', '3'], actual: $seen);
	}//end testTheCheckDecidesAndOnlyTrueKeeps()
}//end class
