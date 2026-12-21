<?php

/**
 * The generic secret detector matches the importer's scrub.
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

use OCA\Integriq\Service\JiraTempoSync\Scrub\SecretDetector;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Expected spans computed with jira-migration `scrubber/detectors.py` `find_generic_secrets`
 * on the same synthetic strings, none of them a real secret (20 Dec 2026).
 *
 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-the-sync-is-incremental-read-only-and-idempotent-req-jts-004
 */
class SecretDetectorTest extends TestCase {
	/**
	 * Text and the spans the importer finds in it.
	 *
	 * @return array<string, array{string, list<array{type: string, start: int, end: int}>}>
	 */
	public static function importerFindings(): array {
		return [
			'db url' => [
				'verbind met postgres://app:geheim@db.local:5432/main nu',
				[['type' => 'connection_string', 'start' => 12, 'end' => 52]],
			],
			'kv conn' => [
				'Server=db1;Database=x;User Id=sa;Password=Sup3rGeheim;',
				[['type' => 'connection_string', 'start' => 0, 'end' => 54], ['type' => 'password', 'start' => 42, 'end' => 53]],
			],
			'basic url' => [
				'zie https://user:pa55word@example.org/path',
				[['type' => 'basic_auth_url', 'start' => 4, 'end' => 42]],
			],
			'jwt' => [
				'Bearer eyJhbGciOiJIUzI1NiJ9.eyJzdWIiOiIxMjM0NTY3ODkwIn0.dozjgNryP4J3jVmNHl0w5N_XgL0n3I9PlFUP0THsR8U',
				[['type' => 'jwt', 'start' => 7, 'end' => 99]],
			],
			'assignment' => [
				'wachtwoord: Hunter2Hunter2 en api_key=abcd1234',
				[['type' => 'password', 'start' => 12, 'end' => 26], ['type' => 'password', 'start' => 38, 'end' => 46]],
			],
			'placeholder' => [
				'password: changeme en token=<token>',
				[],
			],
			'token' => [
				'gebruik Zx8Qp2Lm9Vt4Rb7Nc1Hs6Kd3Wf5Gj0Ya en klaar',
				[['type' => 'high_entropy_token', 'start' => 8, 'end' => 40]],
			],
			'sha' => [
				'commit 9f86d081884c7d659a2feaa0c55ad015a3bf4f1b2b0b822cd15d6c15b0f00a08',
				[],
			],
			'path' => [
				'branch Org/feature/KEY-123/fix-the-thing-quickly-now',
				[],
			],
			'nothing' => [
				'gewone tekst',
				[],
			],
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
		self::assertSame(expected: $hits, actual: (new SecretDetector())->find(text: $text));
	}//end testFindsWhatTheImporterFinds()

	/**
	 * Entropy of a uniform alphabet is its bit width.
	 *
	 * @return void
	 */
	public function testEntropy(): void {
		self::assertEqualsWithDelta(expected: 2.0, actual: (new SecretDetector())->entropy(value: 'abcd'), delta: 0.0001);
	}//end testEntropy()
}//end class
