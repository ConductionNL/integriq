<?php

/**
 * The key-material detector matches the importer's scrub.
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

use OCA\Integriq\Service\JiraTempoSync\Scrub\KeyMaterialDetector;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Expected spans computed with jira-migration `scrubber/detectors.py` `find_key_material`
 * on the same synthetic strings (20 Dec 2026).
 *
 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-the-sync-is-incremental-read-only-and-idempotent-req-jts-004
 */
class KeyMaterialDetectorTest extends TestCase {
	/**
	 * Text and the spans the importer finds in it.
	 *
	 * @return array<string, array{string, list<array{type: string, start: int, end: int}>}>
	 */
	public static function importerFindings(): array {
		return [
			'pem private' => [
				'zie -----BEGIN RSA PRIVATE KEY-----' . "\n" . 'MIIabc' . "\n" . '-----END RSA PRIVATE KEY----- klaar',
				[['type' => 'private_key', 'start' => 4, 'end' => 72]]
			],
			'pem cert' => [
				'-----BEGIN CERTIFICATE-----' . "\n" . 'xyz' . "\n" . '-----END CERTIFICATE-----',
				[['type' => 'certificate', 'start' => 0, 'end' => 57]]
			],
			'pem unterminated' => [
				'tekst -----BEGIN OPENSSH PRIVATE KEY-----' . "\n" . 'abc',
				[['type' => 'private_key', 'start' => 6, 'end' => 45]]
			],
			'ssh key' => ['key: ssh-ed25519 AAAA' . str_repeat('C3NzaC1lZDI1NTE5', 4) . ' user@host', [['type' => 'ssh_key', 'start' => 5, 'end' => 85]]],
			'der blob' => ['cert MI' . str_repeat('A', 10) . str_repeat('Bc9+/', 40) . '== einde', [['type' => 'der_blob', 'start' => 5, 'end' => 219]]],
			'der glued' => ['xMI' . str_repeat('A', 10) . str_repeat('Bc9+/', 40), []],
			'nothing' => ['gewone tekst zonder sleutels', []],
		];
	}//end importerFindings()

	/**
	 * The detector finds the spans the importer finds.
	 *
	 * @param string                                          $text The text.
	 * @param list<array{type: string, start: int, end: int}> $hits The spans.
	 *
	 * @return void
	 */
	#[DataProvider('importerFindings')]
	public function testFindsWhatTheImporterFinds(string $text, array $hits): void {
		self::assertSame(expected: $hits, actual: (new KeyMaterialDetector())->find(text: $text));
	}//end testFindsWhatTheImporterFinds()
}//end class
