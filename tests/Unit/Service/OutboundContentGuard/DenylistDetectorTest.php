<?php

/**
 * Tests for DenylistDetector, the client and person names the guard refuses to publish.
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

use OCA\Integriq\Service\OutboundContentGuard\DenylistDetector;
use OCA\Integriq\Service\OutboundContentGuard\DenylistSource;
use PHPUnit\Framework\TestCase;

/**
 * Names are matched whole, case-insensitively, across any whitespace, longest first, by type.
 * Synthetic names only.
 *
 * @spec openspec/changes/case-publish-to-github/specs/outbound-content-guard/spec.md#requirement-every-publish-passes-the-outbound-content-guard-req-ocg-001
 */
final class DenylistDetectorTest extends TestCase {
	/**
	 * A detector over the given entries.
	 *
	 * @param list<array{name: string, type: string}> $entries The denylist.
	 *
	 * @return DenylistDetector
	 */
	private function detector(array $entries): DenylistDetector {
		$source = $this->createMock(DenylistSource::class);
		$source->method('entries')->willReturn($entries);

		return new DenylistDetector(source: $source);
	}//end detector()

	/**
	 * A client name is found whole and case-insensitively, also split over other whitespace.
	 *
	 * @return void
	 */
	public function testFindsAClientNameWholeAndCaseInsensitive(): void {
		$detector = $this->detector(entries: [['name' => 'Gemeente  Voorbeeldstad', 'type' => 'client']]);

		$hits = $detector->find(text: "Melding van gemeente\nvoorbeeldstad over x");

		self::assertCount(1, $hits);
		self::assertSame(['client_name', 12, 34], [$hits[0]->type, $hits[0]->start, $hits[0]->end]);
	}//end testFindsAClientNameWholeAndCaseInsensitive()

	/**
	 * A name inside a longer word is not a hit.
	 *
	 * @return void
	 */
	public function testIgnoresANameInsideALongerWord(): void {
		$detector = $this->detector(entries: [['name' => 'Acme', 'type' => 'client']]);

		self::assertSame([], $detector->find(text: 'Acmeplein and acme_x and xacme'));
		self::assertCount(1, $detector->find(text: 'for Acme.'));
	}//end testIgnoresANameInsideALongerWord()

	/**
	 * A person name carries its own type; names under three characters are left out.
	 *
	 * @return void
	 */
	public function testTypesPersonNamesAndSkipsShortNames(): void {
		$detector = $this->detector(
			entries: [
				['name' => 'Jan Testpersoon', 'type' => 'person_name'],
				['name' => 'Jo', 'type' => 'person_name'],
				['name' => 'Bedrijf BV', 'type' => 'anything else'],
			]
		);

		$hits  = $detector->find(text: 'Jo vroeg Jan Testpersoon namens Bedrijf BV');
		$types = array_map(static fn ($hit): string => $hit->type, $hits);

		self::assertSame(['person_name', 'client_name'], $types);
	}//end testTypesPersonNamesAndSkipsShortNames()

	/**
	 * The longest name wins where two overlap, and a regex character in a name is literal.
	 *
	 * @return void
	 */
	public function testPrefersTheLongestNameAndQuotesRegexCharacters(): void {
		$detector = $this->detector(
			entries: [
				['name' => 'Acme', 'type' => 'client'],
				['name' => 'Acme Holding', 'type' => 'client'],
				['name' => 'A.B (test)', 'type' => 'client'],
			]
		);

		$hits = $detector->find(text: 'Acme Holding and A.B (test)');
		self::assertCount(2, $hits);
		self::assertSame([0, 12], [$hits[0]->start, $hits[0]->end]);
		self::assertSame([], $detector->find(text: 'AxB (test)'));
	}//end testPrefersTheLongestNameAndQuotesRegexCharacters()

	/**
	 * An empty denylist finds nothing.
	 *
	 * @return void
	 */
	public function testAnEmptyDenylistFindsNothing(): void {
		self::assertSame([], $this->detector(entries: [])->find(text: 'Gemeente Voorbeeldstad'));
	}//end testAnEmptyDenylistFindsNothing()
}//end class
