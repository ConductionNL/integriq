<?php

/**
 * Birthdates and other personal dates for the outbound content guard.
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
 * A date within 60 characters of a person-context word (geboren, in dienst per) is a
 * `birthdate` finding. The words are configurable, so a scrub profile can use its own list.
 *
 * @spec openspec/changes/flow-mapping-functions-and-sync-nodes/specs/flow-sync-steps/spec.md#requirement-a-content-scrub-step-redacts-or-blocks-secrets-and-personal-data-req-fss-004
 */
final class PersonalDateDetector extends RegexDetector {

	/**
	 * The default words near a date that make it a birthdate or another personal date.
	 *
	 * @var list<string>
	 */
	public const PERSON_CONTEXT = [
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
	 * A detector with the person-context words that make a date personal.
	 *
	 * @param list<string> $personContext Lower-case words; a date within 60 characters of one is a birthdate.
	 * @param RegexHits    $regex         Turns pattern matches into hits.
	 *
	 * @spec openspec/changes/flow-mapping-functions-and-sync-nodes/specs/flow-sync-steps/spec.md#requirement-a-content-scrub-step-redacts-or-blocks-secrets-and-personal-data-req-fss-004
	 */
	public function __construct(
		private readonly array $personContext=self::PERSON_CONTEXT,
		RegexHits $regex=new RegexHits(),
	) {
		parent::__construct(regex: $regex);
	}//end __construct()

	/**
	 * The personal dates in a text.
	 *
	 * @param string $text The outbound text.
	 *
	 * @return list<ContentHit>
	 *
	 * @spec openspec/changes/flow-mapping-functions-and-sync-nodes/specs/flow-sync-steps/spec.md#requirement-a-content-scrub-step-redacts-or-blocks-secrets-and-personal-data-req-fss-004
	 */
	public function find(string $text): array {
		$rule = new MatchRule(pattern: PersonalDataDetector::DATE, type: 'birthdate', accept: $this->isPersonal(...));

		return $this->regex->matches(rule: $rule, text: $text);
	}//end find()

	/**
	 * A date within 60 characters of a person-context word.
	 *
	 * @param Candidate $match The date in its text.
	 *
	 * @return bool
	 */
	private function isPersonal(Candidate $match): bool {
		$window = $match->before(length: 60).' '.strtolower($match->value.$match->after(length: 60));

		return $this->regex->containsAny(haystack: $window, needles: $this->personContext);
	}//end isPersonal()
}//end class
