<?php

/**
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Parity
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

namespace OCA\Integriq\Tests\Unit\Parity;

use OCA\Integriq\Service\JiraTempoSync\Scrub\PrivateScrub;
use OCA\Integriq\Tests\Unit\Flow\ContentScrubNodeTest;
use OCA\Integriq\Tests\Unit\Service\JiraTempoSync\Scrub\KeyMaterialDetectorTest;
use OCA\Integriq\Tests\Unit\Service\JiraTempoSync\Scrub\PiiDetectorTest;
use OCA\Integriq\Tests\Unit\Service\JiraTempoSync\Scrub\PrivateScrubTest;
use OCA\Integriq\Tests\Unit\Service\JiraTempoSync\Scrub\SecretDetectorTest;
use OCA\OpenRegister\Service\Flow\FlowNodeCall;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A content-scrub step configured as the private-mode scrub finds and redacts what PrivateScrub
 * does, on every text of the Scrub tests and on texts that exercise where the two differed.
 * The old classes stay until the parity gate passes; this test goes with them.
 */
final class ContentScrubParityTest extends TestCase {

	/**
	 * PrivateScrub as content-scrub configuration: the three detectors, the finding types it
	 * knows, a BSN or personal date redacted wherever its value occurs, and its person-context words.
	 *
	 * This is the configuration the Jira package's scrub step carries.
	 */
	public const PRIVATE_PROFILE = [
		'detectors' => ['keyMaterial', 'secret', 'personalData'],
		'types' => [
			'private_key', 'certificate', 'ssh_key', 'der_blob',
			'connection_string', 'basic_auth_url', 'jwt', 'password', 'high_entropy_token',
			'bsn', 'iban', 'birthdate',
		],
		'everyOccurrence' => ['bsn', 'birthdate'],
		'personContext' => [
			'geboren', 'geboortedatum', 'geb.', 'geboortedag', 'overleden op', 'datum overlijden',
			'in dienst per', 'uit dienst per', 'einddatum contract', 'startdatum contract',
		],
	];

	/**
	 * Every text of the Scrub tests, plus texts where the guard and the Scrub copy differed.
	 *
	 * @return array<string, array{0: string}>
	 */
	public static function texts(): array {
		$texts = [];
		foreach (['private scrub' => PrivateScrubTest::importerRedactions(), 'pii' => PiiDetectorTest::importerFindings(), 'secret' => SecretDetectorTest::importerFindings(), 'key material' => KeyMaterialDetectorTest::importerFindings()] as $suite => $cases) {
			foreach ($cases as $name => $case) {
				$texts[$suite . ': ' . $name] = [(string)$case[0]];
			}
		}

		$token = 'ghp_' . str_repeat('aB3dE5gH7jK9mN1pQ2rS4tU6vW8xY0zA', 2);

		return $texts + [
			'a BSN keyword glued to the number'      => ['bsn111222333 en bsn 111222333x'],
			'a timing before nine digits'            => ['duurde (12 ms) 111222333 lang'],
			'born is no person context here'         => ['born 12-03-1980 en date of birth 01-02-1990'],
			'a date found once is redacted twice'    => ['geboren 12-03-1980; later nog eens 12-03-1980'],
			'e-mail, phone and postcode stay'        => ['mail jan@example.org of bel 06-12345678, Hoofdstraat 12, 1234 AB Stad'],
			'a provider token is a token'            => ['token ' . $token . ' gebruikt'],
			'a denylisted name stays'                => ['Gemeente Voorbeeldstad belde'],
			'overlapping spans'                      => ['https://user:Geheim123Geheim@example.org/x?password=Zomer2026!'],
			'nothing'                                => [''],
		];
	}//end texts()

	/**
	 * The step's redacted text and counts per type equal PrivateScrub's.
	 *
	 * @param string $text The text.
	 *
	 * @return void
	 */
	#[DataProvider('texts')]
	public function testTheStepEqualsPrivateScrub(string $text): void {
		$expected = (new PrivateScrub())->redact(text: $text);
		$node     = ContentScrubNodeTest::node(test: $this, denylist: [['name' => 'Gemeente Voorbeeldstad', 'type' => 'client_name']]);
		$config   = (self::PRIVATE_PROFILE + ['fields' => ['body'], 'mode' => 'redact']);
		$json     = $node->execute(new FlowNodeCall(items: [['json' => ['body' => $text]]], config: $config))[0]['json'];

		$this->assertSame(expected: $expected['text'], actual: $json['body']);
		ksort($expected['counts']);
		$counts = $json['_scrub']['findings'];
		ksort($counts);
		$this->assertSame(expected: $expected['counts'], actual: $counts);
	}//end testTheStepEqualsPrivateScrub()
}//end class
