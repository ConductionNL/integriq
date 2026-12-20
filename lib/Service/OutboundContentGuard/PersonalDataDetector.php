<?php

/**
 * Personal data for the outbound content guard: BSN, IBAN, e-mail, phone, postcode with
 * house number and birthdate.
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
 * Ported from jira-migration `classifier/rules.py`. The structural checks (11-proef,
 * mod-97) keep false positives down; the context rules (a 9-digit case number opening
 * with a year, a phone-shaped date range) are the classifier's.
 *
 * @spec openspec/changes/archive/2026-12-20-case-publish-to-github/specs/outbound-content-guard/spec.md#requirement-personal-data-blocks-a-publish-req-ocg-004
 */
final class PersonalDataDetector extends RegexDetector {
	private const NINE_DIGITS = '/(?<!\d)(\d{9})(?!\d)/';

	private const BSN_NEGATIVE = [
		'tel',
		'telefoon',
		'phone',
		'mobiel',
		'gsm',
		'fax',
		'kvk',
		'btw',
		'iban',
		'rekening',
		'issue',
		'id=',
		'id:',
		'accountid',
		'order',
		'factuurnummer',
		'versie',
		'version',
		'build',
		'port',
		'poort',
		'sprint',
		'epoch',
		'timestamp',
		'bytes',
		'regel',
		'line',
		'sha',
		'commit',
		'pr ',
		'pull request',
		'kenmerk',
		'postcode',
		'bedrag',
		'€',
		'eur',
		'px',
		'zaak',
		'dossier',
		'transactienummer',
		'referentienummer',
		'objectid',
		'uuid',
	];

	private const BSN_POSITIVE = [
		'bsn',
		'burgerservice',
		'sofinummer',
		'sofi-nummer',
		'persoonsnummer',
	];

	private const IBAN = '/(?<![A-Za-z0-9])(NL\d{2} ?[A-Za-z]{4}(?: ?\d{4}){2} ?\d{2}'
		.'|BE\d{2}(?: ?\d{4}){3}|DE\d{2}(?: ?\d{4}){4} ?\d{2})(?![A-Za-z0-9])/i';

	private const IBAN_LENGTH = ['NL' => 18, 'BE' => 16, 'DE' => 22];

	private const EMAIL = '/(?<![A-Za-z0-9._%+-])[A-Za-z0-9](?:[A-Za-z0-9._%+-]{0,62}[A-Za-z0-9])?'
		.'@[A-Za-z0-9](?:[A-Za-z0-9.-]{0,251}[A-Za-z0-9])?\.([A-Za-z]{2,24})(?![A-Za-z0-9.-])/';

	private const NOT_TLD = [
		'png',
		'jpg',
		'jpeg',
		'gif',
		'svg',
		'webp',
		'ico',
		'css',
		'js',
		'ts',
		'vue',
		'php',
		'py',
		'json',
		'yml',
		'yaml',
		'md',
		'html',
		'xml',
		'sql',
		'log',
		'txt',
		'zip',
		'pdf',
		'csv',
		'sh',
		'lock',
		'map',
		'min',
		'test',
		'spec',
		'example',
	];

	private const PHONE = '/(?<!\d)((?:\+\s?31|0031|\(\+31\))[\s\-.()]*\d[\d\s\-.()]{6,13}\d|0[\d\s\-.()]{7,13}\d)(?!\d)/';

	private const PHONE_NEGATIVE = [
		'iban',
		'kvk',
		'btw',
		'ordernummer',
		'factuurnummer',
		'issue',
		'versie',
		'version',
		'bsn',
		'zaaknummer',
		'dossier',
		'postcode',
		'rekening',
		'van ',
		'tot ',
		'periode',
		'sprint',
		'release',
	];

	private const POSTCODE = '/(?<![A-Za-z0-9])([1-9]\d{3}) ?([A-Za-z]{2})(?![A-Za-z0-9])/';

	private const HOUSE_NUMBER = '/(?<![A-Za-z0-9])\d{1,4} ?[a-zA-Z]?(?![A-Za-z0-9])/';

	private const POSTCODE_STOP = [
		'am',
		'pm',
		'eu',
		'nl',
		'en',
		'de',
		'be',
		'kb',
		'mb',
		'gb',
		'tb',
		'ms',
		'px',
		'id',
		'vs',
		'ce',
		'ad',
		'bc',
		'hz',
		'kw',
		'mw',
		'cm',
		'mm',
		'km',
		'st',
		'nr',
	];

	private const DATE = '/(?<!\d)(?:\d{1,2}[-\/ ](?:\d{1,2}|jan\w*|feb\w*|maart|mrt|apr\w*|mei|jun\w*|jul\w*|aug\w*|sep\w*|okt\w*|nov\w*|dec\w*)'
		.'[-\/ ]\d{2,4}|\d{4}-\d{2}-\d{2})(?!\d)/i';

	private const YEAR_TOKEN = '/(?<!\d)(?:19|20)\d{2}(?!\d)/';

	private const PERSON_CONTEXT = [
		'geboren',
		'geboortedatum',
		'geb.',
		'geboortedag',
		'date of birth',
		'born',
		'overleden op',
		'datum overlijden',
		'in dienst per',
		'uit dienst per',
		'einddatum contract',
		'startdatum contract',
	];

	/**
	 * The personal data in a text.
	 *
	 * @param string $text The outbound text.
	 *
	 * @return list<ContentHit>
	 *
	 * @spec openspec/changes/archive/2026-12-20-case-publish-to-github/specs/outbound-content-guard/spec.md#requirement-personal-data-blocks-a-publish-req-ocg-004
	 */
	public function find(string $text): array {
		$hits = [];
		foreach ($this->rules() as $rule) {
			$hits[] = $this->regex->matches(rule: $rule, text: $text);
		}

		return array_merge(...$hits);
	}//end find()

	/**
	 * One rule per kind of personal data.
	 *
	 * @return list<MatchRule>
	 */
	private function rules(): array {
		return [
			new MatchRule(pattern: self::NINE_DIGITS, type: 'bsn', group: 1, accept: $this->isBsn(...)),
			new MatchRule(pattern: self::IBAN, type: 'iban', group: 1, accept: static fn (Candidate $match): bool => self::isIban(raw: $match->value)),
			new MatchRule(pattern: self::EMAIL, type: 'email', accept: self::isEmail(...)),
			new MatchRule(pattern: self::PHONE, type: 'phone', group: 1, accept: $this->isPhone(...)),
			new MatchRule(pattern: self::POSTCODE, type: 'postcode_huisnummer', accept: self::isAddress(...)),
			new MatchRule(pattern: self::DATE, type: 'birthdate', accept: $this->isBirthdate(...)),
		];
	}//end rules()

	/**
	 * The Dutch 11-proef: the weighted digit sum (9..2, -1) is divisible by 11.
	 *
	 * @param string $digits Nine digits.
	 *
	 * @return bool
	 *
	 * @spec openspec/changes/archive/2026-12-20-case-publish-to-github/specs/outbound-content-guard/spec.md#requirement-personal-data-blocks-a-publish-req-ocg-004
	 */
	public static function elfproef(string $digits): bool {
		if (preg_match('/^\d{9}$/', $digits) !== 1) {
			return false;
		}

		$total = 0;
		foreach ([9, 8, 7, 6, 5, 4, 3, 2, -1] as $index => $weight) {
			$total += ((int) $digits[$index] * $weight);
		}

		return ($total % 11) === 0;
	}//end elfproef()

	/**
	 * A 9-digit run that passes the 11-proef and is not a case number, version or identifier.
	 *
	 * @param Candidate $match The run in its text.
	 *
	 * @return bool
	 */
	private function isBsn(Candidate $match): bool {
		if (self::bsnNumber(digits: $match->value) === false) {
			return false;
		}

		if ($this->regex->containsAny(haystack: $match->before(length: 30), needles: self::BSN_POSITIVE) === true) {
			return true;
		}

		return $this->bsnInPlace(match: $match);
	}//end isBsn()

	/**
	 * Without a BSN keyword: the shape holds and no word before it says it is something else.
	 *
	 * @param Candidate $match The run in its text.
	 *
	 * @return bool
	 */
	private function bsnInPlace(Candidate $match): bool {
		return $this->bsnShapeHolds(match: $match) === true && $this->inNonBsnContext(match: $match) === false;
	}//end bsnInPlace()

	/**
	 * Nine digits that pass the 11-proef and are not all the same digit.
	 *
	 * @param string $digits The run.
	 *
	 * @return bool
	 */
	private static function bsnNumber(string $digits): bool {
		return self::elfproef(digits: $digits) === true && count(array_unique(str_split($digits))) > 1;
	}//end bsnNumber()

	/**
	 * Whether a word just before the run says it is something else (tel, kvk, zaak, order).
	 *
	 * @param Candidate $match The run in its text.
	 *
	 * @return bool
	 */
	private function inNonBsnContext(Candidate $match): bool {
		return $this->regex->containsAny(haystack: $match->before(length: 30), needles: self::BSN_NEGATIVE);
	}//end inNonBsnContext()

	/**
	 * Without a BSN keyword: not inside a URL, path or identifier, not glued to letters or
	 * separators, and not opening with a year.
	 *
	 * @param Candidate $match The run in its text.
	 *
	 * @return bool
	 */
	private function bsnShapeHolds(Candidate $match): bool {
		if ($this->regex->containsAny(haystack: $match->token(), needles: ['://', '@', 'www.', '/', '_']) === true) {
			return false;
		}

		$prev = substr($match->text, max(0, ($match->at - 1)), min(1, $match->at));
		if (preg_match('/^[a-zA-Z\-.,\/+:]$/', $prev) === 1) {
			return false;
		}

		return preg_match('/^[a-zA-Z]|^[-.]\d/', $match->after(length: 2)) !== 1 && preg_match('/^(?:19|20)\d{2}/', $match->value) !== 1;
	}//end bsnShapeHolds()

	/**
	 * An NL, BE or DE IBAN of the right length that passes ISO 13616 mod-97.
	 *
	 * @param string $raw The candidate, possibly with spaces.
	 *
	 * @return bool
	 *
	 * @spec openspec/changes/archive/2026-12-20-case-publish-to-github/specs/outbound-content-guard/spec.md#requirement-personal-data-blocks-a-publish-req-ocg-004
	 */
	public static function isIban(string $raw): bool {
		$iban = strtoupper(str_replace(' ', '', $raw));
		if (strlen($iban) !== (self::IBAN_LENGTH[substr($iban, 0, 2)] ?? -1)) {
			return false;
		}

		$numeric = '';
		foreach (str_split(substr($iban, 4).substr($iban, 0, 4)) as $char) {
			$numeric .= (string) self::ibanDigit(char: $char);
		}

		$remainder = 0;
		foreach (str_split($numeric, 7) as $chunk) {
			$remainder = ((int) ($remainder.$chunk) % 97);
		}

		return $remainder === 1;
	}//end isIban()

	/**
	 * An IBAN character as its mod-97 value: a digit as itself, a letter as 10 to 35.
	 *
	 * @param string $char One character.
	 *
	 * @return integer
	 */
	private static function ibanDigit(string $char): int {
		if (ctype_digit($char) === true) {
			return (int) $char;
		}

		return (ord($char) - 55);
	}//end ibanDigit()

	/**
	 * An address whose top-level domain is not a file extension (`sprite@2x.png`).
	 *
	 * @param Candidate $match The candidate.
	 *
	 * @return bool
	 */
	private static function isEmail(Candidate $match): bool {
		$tld = strtolower((string) substr((string) strrchr($match->value, '.'), 1));

		return in_array($tld, self::NOT_TLD, true) === false && str_contains($match->value, '..') === false;
	}//end isEmail()

	/**
	 * A Dutch phone number that is not a date, version, path or bare digit run.
	 *
	 * @param Candidate $match The candidate in its text.
	 *
	 * @return bool
	 */
	private function isPhone(Candidate $match): bool {
		$national = self::nationalPhone(raw: $match->value);
		if ($national === null || self::dateOrVersion(raw: $match->value) === true) {
			return false;
		}

		if ($this->regex->containsAny(haystack: $match->token(), needles: ['://', 'www.', '/', '_']) === true) {
			return false;
		}

		$negative = $this->regex->containsAny(haystack: $match->before(length: 25), needles: self::PHONE_NEGATIVE);

		return self::strongPhone(raw: $match->value, national: $national) === true && $negative === false;
	}//end isPhone()

	/**
	 * A phone-shaped run that is a dotted version, holds a year, or is a date.
	 *
	 * @param string $raw The candidate.
	 *
	 * @return bool
	 */
	private static function dateOrVersion(string $raw): bool {
		return preg_match('/\d\.\d+\.\d/', $raw) === 1 || preg_match(self::YEAR_TOKEN, $raw) === 1 || preg_match(self::DATE, $raw) === 1;
	}//end dateOrVersion()

	/**
	 * A bare 10-digit run is too weak: a separator, a +31 or 0031 prefix, or an 06 number is needed.
	 *
	 * @param string $raw      The candidate as written.
	 * @param string $national The number in national form.
	 *
	 * @return bool
	 */
	private static function strongPhone(string $raw, string $national): bool {
		$compact = (string) preg_replace('/[\s\-.()]/', '', $raw);
		if ($compact !== trim($raw) || str_starts_with($national, '06') === true) {
			return true;
		}

		return str_starts_with($compact, '+') === true || str_starts_with($compact, '0031') === true;
	}//end strongPhone()

	/**
	 * A phone number in national form (0 and nine digits), or null when it is not one.
	 *
	 * @param string $raw The candidate.
	 *
	 * @return string|null
	 */
	private static function nationalPhone(string $raw): ?string {
		$number = (string) preg_replace('/[\s\-.()]/', '', (string) preg_replace('/^\(\+31\)/', '+31', trim($raw)));
		$number = (string) preg_replace('/^(?:\+31|0031)/', '0', $number);
		if (str_starts_with($number, '00') === true && strlen($number) === 11) {
			$number = substr($number, 1);
		}

		if (preg_match('/^0[1-9]\d{8}$/', $number) !== 1) {
			return null;
		}

		return $number;
	}//end nationalPhone()

	/**
	 * A postcode with a house number nearby: the combination identifies a person.
	 *
	 * @param Candidate $match The postcode in its text.
	 *
	 * @return bool
	 */
	private static function isAddress(Candidate $match): bool {
		$keyword = str_contains($match->before(length: 20), 'postcode');
		if ($keyword === false && self::writtenAsPostcode(postcode: $match->value) === false) {
			return false;
		}

		$around = $match->before(length: 45).' | '.$match->after(length: 30);

		return preg_match(self::HOUSE_NUMBER, $around) === 1;
	}//end isAddress()

	/**
	 * Without the word "postcode": capitals, not a unit or word (KB, AM), and not a year (2024 AB).
	 *
	 * @param string $postcode The candidate.
	 *
	 * @return bool
	 */
	private static function writtenAsPostcode(string $postcode): bool {
		$digits  = (int) substr($postcode, 0, 4);
		$letters = substr($postcode, -2);
		if (ctype_upper($letters) === false || in_array(strtolower($letters), self::POSTCODE_STOP, true) === true) {
			return false;
		}

		return $digits < 1990 || $digits > 2035;
	}//end writtenAsPostcode()

	/**
	 * A date within 60 characters of a person-context word (geboren, in dienst per).
	 *
	 * @param Candidate $match The date in its text.
	 *
	 * @return bool
	 */
	private function isBirthdate(Candidate $match): bool {
		$window = $match->before(length: 60).' '.strtolower($match->value.$match->after(length: 60));

		return $this->regex->containsAny(haystack: $window, needles: self::PERSON_CONTEXT);
	}//end isBirthdate()
}//end class
