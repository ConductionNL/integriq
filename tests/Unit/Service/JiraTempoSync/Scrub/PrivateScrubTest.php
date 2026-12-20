<?php

/**
 * The private-mode scrub redacts as the importer's scrub does.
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

use OCA\Integriq\Service\JiraTempoSync\Scrub\PrivateScrub;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Expected text computed with jira-migration `scrubber/scrub.py` `Scrubber.redact` in
 * private mode (public False) on the same synthetic strings (20 Dec 2026).
 *
 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-the-sync-is-incremental-read-only-and-idempotent-req-jts-004
 */
class PrivateScrubTest extends TestCase {
	/**
	 * Text and the importer's redaction of it.
	 *
	 * @return array<string, array{string, string}>
	 */
	public static function importerRedactions(): array {
		return [
			'mixed' => [
				'Klant Gemeente X, BSN 111222333, rekening NL91 ABNA 0417 1643 00, wachtwoord: Hunter2Hunter2',
				'Klant Gemeente X, BSN [REDACTED:bsn], rekening [REDACTED:iban], wachtwoord: [REDACTED:password]',
			],
			'bsn twice' => [
				'BSN 111222333 en later tel 111222333',
				'BSN [REDACTED:bsn] en later tel [REDACTED:bsn]',
			],
			'birthdate' => [
				'Medewerker geboren 12-03-1980, in dienst per 2020-01-01.',
				'Medewerker geboren [REDACTED:birthdate], in dienst per [REDACTED:birthdate].',
			],
			'date no context' => [
				'Release op 12-03-2026',
				'Release op 12-03-2026',
			],
			'overlap' => [
				'postgres://app:wachtwoord=Sup3rGeheimXYZ@db.local/main',
				'[REDACTED:connection_string]',
			],
			'key' => [
				'-----BEGIN PRIVATE KEY-----' . "\n" . 'abc' . "\n" . '-----END PRIVATE KEY-----',
				'[REDACTED:private_key]',
			],
			'clean' => [
				'Niets bijzonders hier, Gemeente X blijft staan.',
				'Niets bijzonders hier, Gemeente X blijft staan.',
			],
		];
	}//end importerRedactions()

	/**
	 * The scrub redacts what the importer redacts.
	 *
	 * @param string $text     The text.
	 * @param string $redacted The importer's redaction.
	 *
	 * @return void
	 */
	#[DataProvider('importerRedactions')]
	public function testRedactsAsTheImporter(string $text, string $redacted): void {
		self::assertSame(expected: $redacted, actual: (new PrivateScrub())->redact(text: $text)['text']);
	}//end testRedactsAsTheImporter()

	/**
	 * The counts name the types, never the values.
	 *
	 * @return void
	 */
	public function testCountsPerType(): void {
		$result = (new PrivateScrub())->redact(text: 'BSN 111222333 en later tel 111222333');

		self::assertSame(expected: ['bsn' => 2], actual: $result['counts']);
	}//end testCountsPerType()
}//end class
