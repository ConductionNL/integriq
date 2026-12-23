<?php

/**
 * Tests for PersonalDateDetector, a date near a person-context word.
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

use OCA\Integriq\Service\OutboundContentGuard\ContentHit;
use OCA\Integriq\Service\OutboundContentGuard\PersonalDateDetector;
use PHPUnit\Framework\TestCase;

/**
 * A date is a birthdate finding only within 60 characters of a person-context word.
 *
 * @spec openspec/changes/flow-mapping-functions-and-sync-nodes/specs/flow-sync-steps/spec.md#requirement-a-content-scrub-step-redacts-or-blocks-secrets-and-personal-data-req-fss-004
 */
final class PersonalDateDetectorTest extends TestCase {

	/**
	 * The hits as [type, matched text] pairs.
	 *
	 * @param list<ContentHit> $hits The hits.
	 * @param string           $text The text they were found in.
	 *
	 * @return list<array{0:string,1:string}>
	 */
	private static function described(array $hits, string $text): array {
		return array_map(
			static fn (ContentHit $hit): array => [$hit->type, substr($text, $hit->start, ($hit->end - $hit->start))],
			$hits
		);
	}//end described()

	/**
	 * A date after "geboren" is a birthdate, whatever the case of the word.
	 *
	 * @return void
	 */
	public function testADateAfterAPersonWordIsABirthdate(): void {
		$text = 'Jan de Vries, Geboren 12-03-1981 te Utrecht.';

		self::assertSame([['birthdate', '12-03-1981']], self::described((new PersonalDateDetector())->find($text), $text));
	}//end testADateAfterAPersonWordIsABirthdate()

	/**
	 * The word may also follow the date ("1 mei 2020 in dienst per ...").
	 *
	 * @return void
	 */
	public function testAPersonWordAfterTheDateCounts(): void {
		$text = 'Per 1 mei 2020 IN DIENST PER contract.';

		self::assertSame([['birthdate', '1 mei 2020']], self::described((new PersonalDateDetector())->find($text), $text));
	}//end testAPersonWordAfterTheDateCounts()

	/**
	 * A date with no person word nearby, such as a release date, is not a finding.
	 *
	 * @return void
	 */
	public function testADateWithoutContextIsNotAFinding(): void {
		self::assertSame([], (new PersonalDateDetector())->find('Release 2.4 shipped on 2026-12-01 to every customer.'));
	}//end testADateWithoutContextIsNotAFinding()

	/**
	 * A person word more than 60 characters away does not make the date personal.
	 *
	 * @return void
	 */
	public function testAPersonWordFurtherThanSixtyCharactersAwayDoesNotCount(): void {
		$text = 'geboren'.str_repeat(' ', 61).'2026-12-01';

		self::assertSame([], (new PersonalDateDetector())->find($text));
	}//end testAPersonWordFurtherThanSixtyCharactersAwayDoesNotCount()

	/**
	 * A scrub profile's own word list replaces the default one.
	 *
	 * @return void
	 */
	public function testAProfileWordListReplacesTheDefault(): void {
		$detector = new PersonalDateDetector(personContext: ['startdatum']);
		$text     = 'Startdatum 2026-01-05, geboren 1980-02-02';

		self::assertSame([['birthdate', '2026-01-05']], self::described($detector->find('Startdatum 2026-01-05'), 'Startdatum 2026-01-05'));
		self::assertCount(2, $detector->find($text), 'the second date is within 60 characters of startdatum too');
		self::assertSame([], $detector->find('geboren 1980-02-02'), 'geboren is not in the profile list');
	}//end testAProfileWordListReplacesTheDefault()
}//end class
