<?php

/**
 * The BSN and IBAN detectors match the importer's scrub.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service\JiraTempoSync\Scrub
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

namespace OCA\Integriq\Tests\Unit\Service\JiraTempoSync\Scrub;

use OCA\Integriq\Service\JiraTempoSync\Scrub\PiiDetector;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Expected values computed with jira-migration `classifier/rules.py` `find_bsn` and
 * `find_iban` on the same synthetic strings (20 Dec 2026).
 *
 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-the-sync-is-incremental-read-only-and-idempotent-req-jts-004
 */
class PiiDetectorTest extends TestCase {
	/**
	 * Text, the BSNs and the IBANs the importer finds in it.
	 *
	 * @return array<string, array{string, list<string>, list<string>}>
	 */
	public static function importerFindings(): array {
		return [
			'BSN word'              => ['BSN 111222333 in de tekst', ['111222333'], []],
			'end of sentence'       => ['zie 111222333.', ['111222333'], []],
			'phone context'         => ['tel 111222333', [], []],
			'case number by year'   => ['zaak 202455907', [], []],
			'in a URL'              => ['https://x.nl/111222333', [], []],
			'glued to letters'      => ['abc111222333', [], []],
			'alone'                 => ['111222333', ['111222333'], []],
			'dotted version'        => ['versie 1.111222333', [], []],
			'NL IBAN'               => ['rekening NL91ABNA0417164300 graag', [], ['NL91ABNA0417164300']],
			'NL IBAN with spaces'   => ['NL91 ABNA 0417 1643 00', [], ['NL91ABNA0417164300']],
			'NL IBAN bad checksum'  => ['NL91ABNA0417164301', [], []],
			'BE and DE IBAN'        => ['BE68539007547034 en DE89370400440532013000', [], ['BE68539007547034', 'DE89370400440532013000']],
			'BSN word wins'         => ['bsn: 202455907 is bekend', ['202455907'], []],
			'plain reference'       => ['ref 123456782 ok', ['123456782'], []],
			'repeated digits'       => ['nummers 111111111 en 000000000', [], []],
		];
	}//end importerFindings()

	/**
	 * The detector finds what the importer finds.
	 *
	 * @param string       $text  The text.
	 * @param list<string> $bsns  The BSNs.
	 * @param list<string> $ibans The IBANs.
	 *
	 * @return void
	 */
	#[DataProvider('importerFindings')]
	public function testFindsWhatTheImporterFinds(string $text, array $bsns, array $ibans): void {
		$found = ['bsn' => [], 'iban' => []];
		foreach ((new PiiDetector())->find(text: $text) as $hit) {
			$found[$hit['type']][] = strtoupper(str_replace(' ', '', substr($text, $hit['start'], ($hit['end'] - $hit['start']))));
		}

		self::assertSame(expected: $bsns, actual: $found['bsn']);
		self::assertSame(expected: $ibans, actual: $found['iban']);
	}//end testFindsWhatTheImporterFinds()

	/**
	 * The checks on their own.
	 *
	 * @return void
	 */
	public function testTheChecks(): void {
		$detector = new PiiDetector();

		self::assertTrue(condition: $detector->elfproef(digits: '111222333'));
		self::assertFalse(condition: $detector->elfproef(digits: '111222334'));
		self::assertFalse(condition: $detector->elfproef(digits: '12345678'));
		self::assertTrue(condition: $detector->mod97(iban: 'NL91 ABNA 0417 1643 00'));
		self::assertFalse(condition: $detector->mod97(iban: 'NL91ABNA0417164301'));
		self::assertFalse(condition: $detector->mod97(iban: 'not an iban'));
	}//end testTheChecks()
}//end class
