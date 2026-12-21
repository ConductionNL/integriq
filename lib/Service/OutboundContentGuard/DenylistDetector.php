<?php

/**
 * Denylisted client and person names for the outbound content guard.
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
 * Whole-word, case-insensitive, any whitespace between the words of a name; longer names
 * first, so "Gemeente Voorbeeldstad" wins over "Voorbeeldstad". Ported from jira-migration
 * `scrubber/detectors.py` (`NameIndex`). Names shorter than three characters are ignored.
 *
 * @spec openspec/changes/archive/2026-12-20-case-publish-to-github/specs/outbound-content-guard/spec.md#requirement-an-administrator-maintains-a-denylist-in-a-register-req-ocg-003
 */
final class DenylistDetector implements ContentDetector {
	/**
	 * A detector over the source's entries, read on every check.
	 *
	 * @param DenylistSource $source Where the administrator keeps the names.
	 * @param RegexHits      $regex  Turns pattern matches into hits.
	 *
	 * @spec openspec/changes/archive/2026-12-20-case-publish-to-github/specs/outbound-content-guard/spec.md#requirement-an-administrator-maintains-a-denylist-in-a-register-req-ocg-003
	 */
	public function __construct(
		private readonly DenylistSource $source,
		private readonly RegexHits $regex=new RegexHits(),
	) {
	}//end __construct()

	/**
	 * The denylisted names in a text.
	 *
	 * @param string $text The outbound text.
	 *
	 * @return list<ContentHit>
	 *
	 * @spec openspec/changes/archive/2026-12-20-case-publish-to-github/specs/outbound-content-guard/spec.md#requirement-an-administrator-maintains-a-denylist-in-a-register-req-ocg-003
	 */
	public function find(string $text): array {
		$hits = [];
		foreach (self::byType(entries: $this->source->entries()) as $type => $names) {
			$hits[] = $this->regex->matches(rule: new MatchRule(pattern: self::pattern(names: $names), type: $type), text: $text);
		}

		return array_merge(...$hits);
	}//end find()

	/**
	 * The usable names per type, longest first.
	 *
	 * @param list<array{name: string, type: string}> $entries The entries.
	 *
	 * @return array<string, list<string>>
	 */
	private static function byType(array $entries): array {
		$names = [];
		foreach ($entries as $entry) {
			$name = trim((string) preg_replace('/\s+/u', ' ', $entry['name']));
			$type = 'client_name';
			if ($entry['type'] === 'person_name') {
				$type = 'person_name';
			}

			if (mb_strlen($name) >= 3) {
				$names[$type][$name] = $name;
			}
		}

		return array_map(static fn (array $list): array => self::longestFirst(names: array_values($list)), $names);
	}//end byType()

	/**
	 * Names sorted longest first.
	 *
	 * @param list<string> $names The names.
	 *
	 * @return list<string>
	 */
	private static function longestFirst(array $names): array {
		usort($names, static fn (string $a, string $b): int => (mb_strlen($b) <=> mb_strlen($a)));

		return $names;
	}//end longestFirst()

	/**
	 * One alternation of the names as whole words.
	 *
	 * @param list<string> $names The names, longest first.
	 *
	 * @return string
	 */
	private static function pattern(array $names): string {
		$quote        = static fn (string $word): string => preg_quote($word, '/');
		$alternatives = array_map(static fn (string $name): string => implode('\s+', array_map($quote, explode(' ', $name))), $names);

		return '/(?<![\p{L}\p{N}_])(?:'.implode('|', $alternatives).')(?![\p{L}\p{N}_])/iu';
	}//end pattern()
}//end class
