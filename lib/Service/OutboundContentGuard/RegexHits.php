<?php

/**
 * Spans of a regular expression, as hits of one type.
 *
 * @category Service
 * @package  OCA\Integriq\Service\OutboundContentGuard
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

namespace OCA\Integriq\Service\OutboundContentGuard;

/**
 * Turns `preg_match_all` offsets into hits, filtered by the rule's check on the matched
 * group; the value itself never leaves this helper.
 *
 * @spec openspec/changes/archive/2026-12-20-case-publish-to-github/specs/outbound-content-guard/spec.md#requirement-every-publish-passes-the-outbound-content-guard-req-ocg-001
 */
final class RegexHits {
	/**
	 * The hits of one rule in a text.
	 *
	 * @param MatchRule $rule The pattern, type, group and check.
	 * @param string    $text The outbound text.
	 *
	 * @return list<ContentHit>
	 *
	 * @spec openspec/changes/archive/2026-12-20-case-publish-to-github/specs/outbound-content-guard/spec.md#requirement-every-publish-passes-the-outbound-content-guard-req-ocg-001
	 */
	public function matches(MatchRule $rule, string $text): array {
		$hits = [];
		preg_match_all($rule->pattern, $text, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);
		foreach ($matches as $match) {
			[$value, $offset] = ($match[$rule->group] ?? ['', -1]);
			$candidate        = new Candidate(value: $value, at: $offset, text: $text);
			if ($offset >= 0 && $rule->keeps(candidate: $candidate) === true) {
				$hits[] = new ContentHit(type: $rule->type, start: $offset, end: $candidate->end());
			}
		}

		return $hits;
	}//end matches()

	/**
	 * Whether a haystack contains one of the needles.
	 *
	 * @param string       $haystack The text.
	 * @param list<string> $needles  The needles.
	 *
	 * @return bool
	 *
	 * @spec openspec/changes/archive/2026-12-20-case-publish-to-github/specs/outbound-content-guard/spec.md#requirement-every-publish-passes-the-outbound-content-guard-req-ocg-001
	 */
	public function containsAny(string $haystack, array $needles): bool {
		foreach ($needles as $needle) {
			if (str_contains($haystack, $needle) === true) {
				return true;
			}
		}

		return false;
	}//end containsAny()
}//end class
