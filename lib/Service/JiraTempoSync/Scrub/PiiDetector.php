<?php

/**
 * BSN and IBAN detectors of the private-mode scrub stage.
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
 * A port of jira-migration `classifier/rules.py` `find_bsn` and `find_iban`.
 *
 * The CRM half of the sync (task 2.4) may only write Jira text after the
 * importer's private-mode scrub, which redacts secrets, key material, BSN and
 * IBAN. This class is the BSN and IBAN part. It returns spans, never logs or
 * keeps a matched value; offsets are byte offsets into the UTF-8 text.
 *
 * BSN: nine digits passing the 11-proef, minus the importer's structural false
 * positives (a URL, path or identifier token; glued to a letter or a separator;
 * opening with a year; a negative word just before), unless a BSN word precedes it.
 * IBAN: NL, BE and DE shapes of the right length passing ISO 13616 mod-97.
 *
 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-the-sync-is-incremental-read-only-and-idempotent-req-jts-004
 */
final class PiiDetector {
	/**
	 * The 11-proef weights.
	 */
	private const BSN_WEIGHTS = [9, 8, 7, 6, 5, 4, 3, 2, -1];

	/**
	 * Words just before a nine-digit run that make it not a BSN.
	 */
	private const BSN_NEGATIVE = [
		'tel', 'telefoon', 'telnr', 'phone', 'mobiel', 'gsm', 'fax', 'kvk', 'btw',
		'iban', 'rekening', 'rekeningnummer', 'issue', 'id=', 'id:', 'accountid',
		'ordernummer', 'order', 'factuurnummer', 'versie', 'version', 'build',
		'port', 'poort', 'sprint', 'epoch', 'timestamp', 'bytes', 'regel', 'line',
		'sha', 'commit', 'pr ', 'pull request', 'kenmerk', 'postcode', 'bedrag',
		'€', 'eur', 'ms)', 'px', 'zaak', 'zaaknummer', 'dossiernummer', 'dossier',
		'transactienummer', 'referentienummer', 'kvknummer', 'objectid', 'uuid',
	];

	/**
	 * Words just before a nine-digit run that make it a BSN.
	 */
	private const BSN_POSITIVE = ['bsn', 'burgerservice', 'sofinummer', 'sofi-nummer', 'persoonsnummer'];

	/**
	 * IBAN length per country.
	 */
	private const IBAN_LENGTH = ['NL' => 18, 'BE' => 16, 'DE' => 22];

	/**
	 * Every BSN and IBAN in a text.
	 *
	 * @param string $text The text.
	 *
	 * @return list<array{type: string, start: int, end: int}> The spans, in order.
	 *
	 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-the-sync-is-incremental-read-only-and-idempotent-req-jts-004
	 */
	public function find(string $text): array {
		$hits = array_merge($this->bsn(text: $text), $this->iban(text: $text));
		usort($hits, static fn (array $left, array $right): int => $left['start'] <=> $right['start']);

		return $hits;
	}//end find()

	/**
	 * Whether nine digits pass the Dutch 11-proef.
	 *
	 * @param string $digits The digits.
	 *
	 * @return bool Passes.
	 *
	 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-the-sync-is-incremental-read-only-and-idempotent-req-jts-004
	 */
	public function elfproef(string $digits): bool {
		if (preg_match('/^\d{9}$/', $digits) !== 1) {
			return false;
		}

		$total = 0;
		foreach (str_split($digits) as $index => $digit) {
			$total += ((int)$digit * self::BSN_WEIGHTS[$index]);
		}

		return ($total % 11) === 0;
	}//end elfproef()

	/**
	 * Whether an IBAN passes the ISO 13616 mod-97 check.
	 *
	 * @param string $iban The IBAN, spaces allowed.
	 *
	 * @return bool Passes.
	 *
	 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-the-sync-is-incremental-read-only-and-idempotent-req-jts-004
	 */
	public function mod97(string $iban): bool {
		$plain = strtoupper((string)preg_replace('/\s+/', '', $iban));
		if (preg_match('/^[A-Z]{2}\d{2}[A-Z0-9]+$/', $plain) !== 1) {
			return false;
		}

		$rest = 0;
		foreach (str_split(substr($plain, 4) . substr($plain, 0, 4)) as $char) {
			$value = $char;
			if (ctype_alpha($char) === true) {
				$value = (string)(ord($char) - 55);
			}

			foreach (str_split($value) as $digit) {
				$rest = ((($rest * 10) + (int)$digit) % 97);
			}
		}

		return $rest === 1;
	}//end mod97()

	/**
	 * The BSN spans.
	 *
	 * @param string $text The text.
	 *
	 * @return list<array{type: string, start: int, end: int}> The spans.
	 */
	private function bsn(string $text): array {
		$hits = [];
		preg_match_all('/(?<!\d)(\d{9})(?!\d)/', $text, $matches, PREG_OFFSET_CAPTURE);
		foreach ($matches[1] as [$value, $start]) {
			$end = ($start + 9);
			if ($this->elfproef(digits: $value) === false || count(array_unique(str_split($value))) === 1) {
				continue;
			}

			if ($this->bsnLike(text: $text, value: $value, start: $start, end: $end) === true) {
				$hits[] = ['type' => 'bsn', 'start' => $start, 'end' => $end];
			}
		}

		return $hits;
	}//end bsn()

	/**
	 * Whether a run passing the 11-proef reads as a BSN in its context.
	 *
	 * @param string $text  The text.
	 * @param string $value The nine digits.
	 * @param int    $start Its start.
	 * @param int    $end   Its end.
	 *
	 * @return bool A BSN.
	 */
	private function bsnLike(string $text, string $value, int $start, int $end): bool {
		$before   = strtolower(substr($text, max(0, ($start - 30)), min(30, $start)));
		$positive = $this->contains(haystack: $before, needles: self::BSN_POSITIVE);
		$prev     = substr($text, max(0, ($start - 1)), min(1, $start));
		$next     = substr($text, $end, 1);
		if (ctype_alpha($prev) === true || ctype_alpha($next) === true) {
			return false;
		}

		if ($positive === true) {
			return true;
		}

		return $this->unmarked(text: $text, start: $start, end: $end)
			&& preg_match('/^(?:19|20)\d{2}/', $value) !== 1
			&& $this->contains(haystack: $before, needles: self::BSN_NEGATIVE) === false;
	}//end bsnLike()

	/**
	 * Whether a run stands free: not inside a URL, path or identifier token, not
	 * after a separator, and not the first part of a dotted or dashed number.
	 *
	 * @param string $text  The text.
	 * @param int    $start The run start.
	 * @param int    $end   The run end.
	 *
	 * @return bool Free.
	 */
	private function unmarked(string $text, int $start, int $end): bool {
		$prev    = substr($text, max(0, ($start - 1)), min(1, $start));
		$next    = substr($text, $end, 1);
		$glued   = ($prev !== '' && str_contains('-.,/+:', $prev) === true);
		$dotted  = ($next !== '' && str_contains('-.', $next) === true && ctype_digit(substr($text, ($end + 1), 1)) === true);
		$inToken = (preg_match('#://|@|www\.|/|_#', $this->tokenAround(text: $text, start: $start, end: $end)) === 1);

		return $glued === false && $dotted === false && $inToken === false;
	}//end unmarked()

	/**
	 * The IBAN spans.
	 *
	 * @param string $text The text.
	 *
	 * @return list<array{type: string, start: int, end: int}> The spans.
	 */
	private function iban(string $text): array {
		$hits    = [];
		$pattern = '/(?<![A-Za-z0-9])(NL\d{2} ?[A-Za-z]{4}(?: ?\d{4}){2} ?\d{2}|BE\d{2}(?: ?\d{4}){3}|DE\d{2}(?: ?\d{4}){4} ?\d{2})(?![A-Za-z0-9])/i';
		preg_match_all($pattern, $text, $matches, PREG_OFFSET_CAPTURE);
		foreach ($matches[1] as [$raw, $start]) {
			$plain = strtoupper(str_replace(' ', '', $raw));
			if (strlen($plain) === (self::IBAN_LENGTH[substr($plain, 0, 2)] ?? -1) && $this->mod97(iban: $plain) === true) {
				$hits[] = ['type' => 'iban', 'start' => $start, 'end' => ($start + strlen($raw))];
			}
		}

		return $hits;
	}//end iban()

	/**
	 * The whitespace-delimited token around a span.
	 *
	 * @param string $text  The text.
	 * @param int    $start The span start.
	 * @param int    $end   The span end.
	 *
	 * @return string The token.
	 */
	private function tokenAround(string $text, int $start, int $end): string {
		$left = 0;
		if (preg_match_all('/[ \n]/', substr($text, 0, $start), $found, PREG_OFFSET_CAPTURE) > 0) {
			$left = ((int)end($found[0])[1] + 1);
		}

		$right = strlen($text);
		if (preg_match('/[ \n]/', $text, $after, PREG_OFFSET_CAPTURE, $end) === 1) {
			$right = (int)$after[0][1];
		}

		return substr($text, $left, ($right - $left));
	}//end tokenAround()

	/**
	 * Whether any needle occurs in the haystack.
	 *
	 * @param string       $haystack The text.
	 * @param list<string> $needles  The words.
	 *
	 * @return bool Found.
	 */
	private function contains(string $haystack, array $needles): bool {
		foreach ($needles as $needle) {
			if (str_contains($haystack, $needle) === true) {
				return true;
			}
		}

		return false;
	}//end contains()
}//end class
