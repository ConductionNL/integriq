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
 * Turns `preg_match_all` offsets into hits, optionally filtered by a predicate on the
 * matched group; the value itself never leaves this helper.
 *
 * @spec openspec/changes/case-publish-to-github/specs/outbound-content-guard/spec.md#requirement-every-publish-passes-the-outbound-content-guard-req-ocg-001
 */
final class RegexHits {
	/**
	 * The hits of one pattern.
	 *
	 * @param string        $pattern The PCRE pattern.
	 * @param string        $text    The outbound text.
	 * @param string        $type    The finding type of every hit.
	 * @param integer       $group   The group whose span is the hit.
	 * @param callable|null $accept  Keeps a match when it returns true; receives the group text, its offset and the text.
	 *
	 * @return list<ContentHit>
	 *
	 * @spec openspec/changes/case-publish-to-github/specs/outbound-content-guard/spec.md#requirement-every-publish-passes-the-outbound-content-guard-req-ocg-001
	 */
	public function matches(string $pattern, string $text, string $type, int $group=0, ?callable $accept=null): array {
		$hits = [];
		preg_match_all($pattern, $text, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);
		foreach ($matches as $match) {
			[$value, $offset] = $match[$group] ?? ['', -1];
			if ($offset < 0 || ($accept !== null && $accept($value, $offset, $text) !== true)) {
				continue;
			}

			$hits[] = new ContentHit(type: $type, start: $offset, end: ($offset + strlen($value)));
		}

		return $hits;
	}//end matches()

	/**
	 * The whitespace-delimited token around a span, for context checks.
	 *
	 * @param string  $text  The text.
	 * @param integer $start Where the span starts.
	 * @param integer $end   Where the span ends.
	 *
	 * @return string
	 *
	 * @spec openspec/changes/case-publish-to-github/specs/outbound-content-guard/spec.md#requirement-every-publish-passes-the-outbound-content-guard-req-ocg-001
	 */
	public function tokenAround(string $text, int $start, int $end): string {
		$before = substr($text, 0, $start);
		$space  = strrpos($before, ' ');
		$break  = strrpos($before, "\n");
		$left   = (max((int) $space, (int) $break) + 1);
		if ($space === false && $break === false) {
			$left = 0;
		}

		$right  = strcspn($text, " \n", $end);

		return substr($text, $left, ($end + $right - $left));
	}//end tokenAround()

	/**
	 * Whether a haystack contains one of the needles.
	 *
	 * @param string       $haystack The text.
	 * @param list<string> $needles  The needles.
	 *
	 * @return bool
	 *
	 * @spec openspec/changes/case-publish-to-github/specs/outbound-content-guard/spec.md#requirement-every-publish-passes-the-outbound-content-guard-req-ocg-001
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
