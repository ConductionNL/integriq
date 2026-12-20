<?php

/**
 * The private-mode scrub stage: redacts secrets, key material, BSN and IBAN.
 *
 * @category Service
 * @package  OCA\Integriq\Service\JiraTempoSync\Scrub
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git_id>
 *
 * @link https://www.Integriq.nl
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Service\JiraTempoSync\Scrub;

/**
 * A port of jira-migration `scrubber/scrub.py` `Scrubber.redact` in private mode.
 *
 * Collects the spans of {@see KeyMaterialDetector}, {@see SecretDetector} and
 * {@see PiiDetector}, resolves overlaps as the importer does (earliest start
 * wins, then the longest; a partial overlap extends the earlier span; nested spans
 * drop), and puts `[REDACTED:<type>]` in each. Client names stay: pipelinq is
 * private to the organisation. The matched values never leave this method; the
 * caller gets the redacted text and a count per type.
 *
 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-the-sync-is-incremental-read-only-and-idempotent-req-jts-004
 */
final class PrivateScrub {
	/**
	 * Redact one text.
	 *
	 * @param string $text The text.
	 *
	 * @return array{text: string, counts: array<string, int>} The redacted text and counts per type.
	 *
	 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-the-sync-is-incremental-read-only-and-idempotent-req-jts-004
	 */
	public function redact(string $text): array {
		$hits = array_merge(
			(new KeyMaterialDetector())->find(text: $text),
			(new SecretDetector())->find(text: $text),
			(new PiiDetector())->find(text: $text)
		);

		$out    = '';
		$pos    = 0;
		$counts = [];
		foreach ($this->merge(hits: $hits) as $hit) {
			$out .= substr($text, $pos, ($hit['start'] - $pos)) . '[REDACTED:' . $hit['type'] . ']';
			$pos  = $hit['end'];
			$counts[$hit['type']] = (($counts[$hit['type']] ?? 0) + 1);
		}

		return ['text' => $out . substr($text, $pos), 'counts' => $counts];
	}//end redact()

	/**
	 * The importer's `_merge`.
	 *
	 * @param list<array{type: string, start: int, end: int}> $hits The spans.
	 *
	 * @return list<array{type: string, start: int, end: int}> The spans without overlaps.
	 */
	private function merge(array $hits): array {
		usort(
			$hits,
			static fn (array $left, array $right): int => [$left['start'], ($right['end'] - $right['start'])]
				<=> [$right['start'], ($left['end'] - $left['start'])]
		);

		$out = [];
		foreach ($hits as $hit) {
			$last = array_key_last($out);
			if ($hit['end'] <= $hit['start']) {
				continue;
			}

			if ($last !== null && $hit['start'] < $out[$last]['end']) {
				$out[$last]['end'] = max($out[$last]['end'], $hit['end']);
				continue;
			}

			$out[] = $hit;
		}

		return $out;
	}//end merge()
}//end class
