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
	 * Words near a date that make it a birthdate or another personal date (vocab `person_context.strong`).
	 */
	private const PERSON_DATE_WORDS = [
		'geboren', 'geboortedatum', 'geb.', 'geboortedag', 'overleden op', 'datum overlijden',
		'in dienst per', 'uit dienst per', 'einddatum contract', 'startdatum contract',
	];

	/**
	 * A date: day, month (number or Dutch name) and year, or ISO.
	 */
	private const DATE = '/(?<!\d)(?:\d{1,2}[-\/ ]'
		. '(?:\d{1,2}|jan\w*|feb\w*|maart|mrt|apr\w*|mei|jun\w*|jul\w*|aug\w*|sep\w*|okt\w*|nov\w*|dec\w*)[-\/ ]\d{2,4}'
		. '|\d{4}-\d{2}-\d{2})(?!\d)/i';

	/**
	 * IBAN length per country.
	 */
	private const IBAN_LENGTH = ['NL' => 18, 'BE' => 16, 'DE' => 22];

	/**
	 * Every BSN, IBAN and personal date in a text.
	 *
	 * As the importer's `find_pii`: a BSN or date value that qualifies once is
	 * redacted at every place it occurs in the text.
	 *
	 * @param string $text The text.
	 *
	 * @return list<array{type: string, start: int, end: int}> The spans, in order.
	 *
	 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-the-sync-is-incremental-read-only-and-idempotent-req-jts-004
	 */
	public function find(string $text): array {
		$values = [];
		foreach ($this->bsn(text: $text) as $hit) {
			$values[substr($text, $hit['start'], ($hit['end'] - $hit['start']))] = 'bsn';
		}

		foreach ($this->personalDates(text: $text) as $date) {
			$values[$date] = 'birthdate';
		}

		$hits = $this->iban(text: $text);
		foreach ($values as $value => $type) {
			array_push($hits, ...$this->everywhere(text: $text, needle: [$type, (string)$value]));
		}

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

		$rotated = substr($plain, 4) . substr($plain, 0, 4);
		$digits  = (string)preg_replace_callback('/[A-Z]/', static fn (array $letter): string => (string)(ord($letter[0]) - 55), $rotated);
		$rest    = 0;
		foreach (str_split($digits) as $digit) {
			$rest = ((($rest * 10) + (int)$digit) % 97);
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

			if ($this->bsnLike(text: $text, run: ['value' => $value, 'start' => $start, 'end' => $end]) === true) {
				$hits[] = ['type' => 'bsn', 'start' => $start, 'end' => $end];
			}
		}

		return $hits;
	}//end bsn()

	/**
	 * Whether a run passing the 11-proef reads as a BSN in its context.
	 *
	 * @param string                                   $text The text.
	 * @param array{value: string, start: int, end: int} $run  The nine digits and where they stand.
	 *
	 * @return bool A BSN.
	 */
	private function bsnLike(string $text, array $run): bool {
		$before = strtolower(substr($text, max(0, ($run['start'] - 30)), min(30, $run['start'])));
		if ($this->besideLetter(text: $text, span: [$run['start'], $run['end']]) === true) {
			return false;
		}

		if ($this->contains(haystack: $before, needles: self::BSN_POSITIVE) === true) {
			return true;
		}

		return $this->unmarked(text: $text, span: [$run['start'], $run['end']])
			&& preg_match('/^(?:19|20)\d{2}/', $run['value']) !== 1
			&& $this->contains(haystack: $before, needles: self::BSN_NEGATIVE) === false;
	}//end bsnLike()

	/**
	 * Whether a letter touches the span on either side.
	 *
	 * @param string                 $text The text.
	 * @param array{0: int, 1: int} $span Its start and end.
	 *
	 * @return bool True when glued to a letter.
	 */
	private function besideLetter(string $text, array $span): bool {
		$prev = substr($text, max(0, ($span[0] - 1)), min(1, $span[0]));

		return ctype_alpha($prev) === true || ctype_alpha(substr($text, $span[1], 1)) === true;
	}//end besideLetter()

	/**
	 * Whether a run stands free: not inside a URL, path or identifier token, not
	 * after a separator, and not the first part of a dotted or dashed number.
	 *
	 * @param string                 $text The text.
	 * @param array{0: int, 1: int} $span The run start and end.
	 *
	 * @return bool Free.
	 */
	private function unmarked(string $text, array $span): bool {
		[$start, $end] = $span;
		$prev          = substr($text, max(0, ($start - 1)), min(1, $start));
		$glued         = ($prev !== '' && str_contains('-.,/+:', $prev) === true);
		$dotted        = $this->numberGoesOn(text: $text, end: $end);
		$inToken       = (preg_match('#://|@|www\.|/|_#', $this->tokenAround(text: $text, span: $span)) === 1);

		return $glued === false && $dotted === false && $inToken === false;
	}//end unmarked()

	/**
	 * Whether a dot or dash and another digit follow the run (a dotted or dashed number).
	 *
	 * @param string $text The text.
	 * @param int    $end  The run end.
	 *
	 * @return bool True when the number goes on.
	 */
	private function numberGoesOn(string $text, int $end): bool {
		$next = substr($text, $end, 1);

		return $next !== '' && str_contains('-.', $next) === true && ctype_digit(substr($text, ($end + 1), 1)) === true;
	}//end numberGoesOn()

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
	 * The dates within 60 characters of a person-context word.
	 *
	 * @param string $text The text.
	 *
	 * @return list<string> The dates as written.
	 */
	private function personalDates(string $text): array {
		$low   = strtolower($text);
		$dates = [];
		preg_match_all(self::DATE, $text, $found, PREG_OFFSET_CAPTURE);
		foreach ($found[0] as [$date, $start]) {
			$from   = max(0, ($start - 60));
			$window = substr($low, $from, ($start + strlen($date) + 60 - $from));
			if ($this->contains(haystack: $window, needles: self::PERSON_DATE_WORDS) === true) {
				$dates[] = $date;
			}
		}

		return $dates;
	}//end personalDates()

	/**
	 * Every occurrence of a value, as the importer's `spans_of`.
	 *
	 * @param string                     $text   The text.
	 * @param array{0: string, 1: string} $needle The span type and the value.
	 *
	 * @return list<array{type: string, start: int, end: int}> The spans.
	 */
	private function everywhere(string $text, array $needle): array {
		[$type, $value] = $needle;
		$hits           = [];
		$offset = 0;
		while ($value !== '' && ($found = strpos($text, $value, $offset)) !== false) {
			$hits[] = ['type' => $type, 'start' => $found, 'end' => ($found + strlen($value))];
			$offset = ($found + strlen($value));
		}

		return $hits;
	}//end everywhere()

	/**
	 * The whitespace-delimited token around a span.
	 *
	 * @param string                 $text The text.
	 * @param array{0: int, 1: int} $span The span start and end.
	 *
	 * @return string The token.
	 */
	private function tokenAround(string $text, array $span): string {
		[$start, $end] = $span;
		$left          = 0;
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
