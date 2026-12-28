<?php

/**
 * Tests for the outbound content guard (case-publish-to-github, REQ-OCG-001 to REQ-OCG-005).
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

use OCA\Integriq\Service\OutboundContentGuard\DenylistSource;
use OCA\Integriq\Service\OutboundContentGuard\OutboundContentGuard;
use OCA\Integriq\Service\OutboundContentGuard\PersonalDataDetector;
use OCA\Integriq\Service\OutboundContentGuard\SecretDetector;
use OCP\IConfig;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * Ported from jira-migration `scrubber/tests/test_scrub.py` and `classifier/tests/test_rules.py`.
 * Synthetic values only; secret-shaped values are assembled at run time, so this file carries
 * nothing a secret scanner would flag. Every detector is tested both ways.
 *
 * @spec openspec/changes/archive/2026-12-20-case-publish-to-github/specs/outbound-content-guard/spec.md#requirement-every-publish-passes-the-outbound-content-guard-req-ocg-001
 */
final class OutboundContentGuardTest extends TestCase {
	/**
	 * An 11-proef-valid, synthetic BSN.
	 */
	private const BSN = '111222333';

	/**
	 * The published ISO 13616 test IBAN.
	 */
	private const IBAN = 'NL91ABNA0417164300';

	/**
	 * Lines the logger received.
	 *
	 * @var list<array{0: string, 1: array<string, mixed>}>
	 */
	private array $logged = [];

	/**
	 * A guard with a fixed instance secret and the given denylist.
	 *
	 * @param list<array{name: string, type: string}> $denylist The denylist entries.
	 * @param string                                  $secret   The instance secret.
	 *
	 * @return OutboundContentGuard
	 */
	private function guard(array $denylist=[], string $secret='test-secret'): OutboundContentGuard {
		$source = $this->createMock(originalClassName: DenylistSource::class);
		$source->method('entries')->willReturn($denylist);
		$config = $this->createMock(originalClassName: IConfig::class);
		$config->method('getSystemValueString')->willReturn($secret);
		$logger = $this->createMock(originalClassName: LoggerInterface::class);
		$logger->method('warning')->willReturnCallback(function (string $message, array $context): void {
			$this->logged[] = [$message, $context];
		});

		return new OutboundContentGuard(denylist: $source, config: $config, logger: $logger);
	}//end guard()

	/**
	 * A deterministic mixed-case token of a given length.
	 *
	 * @param integer $length The length.
	 * @param integer $seed   The seed.
	 *
	 * @return string
	 */
	private static function token(int $length, int $seed=1220): string {
		mt_srand($seed);
		$alphabet = 'ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnopqrstuvwxyz23456789';
		$token    = 'Aa9';
		while (strlen($token) < $length) {
			$token .= $alphabet[mt_rand(0, (strlen($alphabet) - 1))];
		}

		return $token;
	}//end token()

	/**
	 * The redacted text of a check.
	 *
	 * @param string                                  $text     The text.
	 * @param list<array{name: string, type: string}> $denylist The denylist.
	 *
	 * @return string
	 */
	private function redacted(string $text, array $denylist=[]): string {
		return $this->guard(denylist: $denylist)->check(text: $text)->redacted;
	}//end redacted()

	/**
	 * PEM private keys, certificates, cut-off PEM blocks, SSH keys and DER blobs.
	 *
	 * @return void
	 */
	public function testKeyMaterialIsRedacted(): void {
		$body = self::token(length: 64);
		$this->assertSame(expected: "see\n[REDACTED:private_key]\nend", actual: $this->redacted(text: "see\n-----BEGIN RSA PRIVATE"." KEY-----\n$body\n-----END RSA PRIVATE"." KEY-----\nend"));
		$this->assertSame(expected: '[REDACTED:certificate]', actual: $this->redacted(text: "-----BEGIN CERTIFICATE-----\n$body\n-----END CERTIFICATE-----"));
		$this->assertSame(expected: '[REDACTED:private_key]', actual: $this->redacted(text: "-----BEGIN PRIVATE"." KEY-----\n$body"));
		$this->assertStringContainsString(needle: '[REDACTED:ssh_key]', haystack: $this->redacted(text: 'key: ssh-ed25519 AAAA'.self::token(length: 68).' user@host'));
		$this->assertStringContainsString(needle: '[REDACTED:der_blob]', haystack: $this->redacted(text: 'pfx: MII'.self::token(length: 300).'=='));
	}//end testKeyMaterialIsRedacted()

	/**
	 * Scenario "A clean text passes": ordinary prose, plain URLs, hashes and branch names stay.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/outbound-content-guard/spec.md#scenario-a-clean-text-passes
	 */
	public function testAnOrdinaryTextPasses(): void {
		foreach ([
			'Het certificaat verloopt op 1 maart, graag vernieuwen via de beheerder.',
			'zie https://github.com/example-org/example-repo/issues/12',
			'commit '.str_repeat('a1b2c3d4', 5).' en object 3f2504e0-4f89-11d3-9a0c-0305e82c3301',
			'Merge pull request #582 from example-org/feature/EXAMPLE-123/Fix2SchemaUploadBug9',
			'release gepland op 14-11-2024',
		] as $text) {
			$verdict = $this->guard()->check(text: $text);
			$this->assertFalse(condition: $verdict->blocked(), message: $text);
			$this->assertSame(expected: $text, actual: $verdict->redacted);
		}

		$this->assertSame(expected: [], actual: $this->logged);
	}//end testAnOrdinaryTextPasses()

	/**
	 * A password assignment redacts only its value; placeholders stay.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/outbound-content-guard/spec.md#scenario-a-password-in-an-issue-body-is-redacted
	 */
	public function testPasswordAssignments(): void {
		$this->assertSame(expected: 'wachtwoord: [REDACTED:password] en dan inloggen', actual: $this->redacted(text: 'wachtwoord: Zomer'.'2024!x en dan inloggen'));
		foreach (['****', '<password>', '${DB_PASS}', 'changeme', 'xxxx'] as $placeholder) {
			$this->assertSame(expected: "password=$placeholder", actual: $this->redacted(text: "password=$placeholder"), message: $placeholder);
		}
	}//end testPasswordAssignments()

	/**
	 * Connection strings, Basic-auth URLs, JWTs, provider tokens and high-entropy tokens.
	 *
	 * @return void
	 */
	public function testSecretsAreRedacted(): void {
		$this->assertSame(expected: 'DSN [REDACTED:connection_string] done', actual: $this->redacted(text: 'DSN postgres://app:'.self::token(length: 12).'@db.internal:5432/app done'));
		$this->assertStringNotContainsString(needle: 'Password=', haystack: $this->redacted(text: 'Server=sql01;Database=x;User Id=sa;Password='.self::token(length: 10).';'));
		$this->assertSame(expected: 'open [REDACTED:basic_auth_url]', actual: $this->redacted(text: 'open https://admin:'.self::token(length: 10).'@example.org/path'));
		$this->assertStringNotContainsString(needle: 'eyJ', haystack: $this->redacted(text: 'Bearer eyJ'.self::token(length: 20).'.eyJ'.self::token(length: 30, seed: 2).'.'.self::token(length: 30, seed: 3)));
		$this->assertSame(expected: 'push with [REDACTED:secret:github]', actual: $this->redacted(text: 'push with gh'.'p_'.self::token(length: 36)));
		$this->assertSame(expected: 'token [REDACTED:high_entropy_token] gebruiken', actual: $this->redacted(text: 'token '.self::token(length: 40).' gebruiken'));
	}//end testSecretsAreRedacted()

	/**
	 * The entropy of a repeated letter is low and of a random token high.
	 *
	 * @return void
	 */
	public function testEntropy(): void {
		$this->assertLessThan(expected: 1, actual: SecretDetector::entropy(value: 'aaaaaaaa'));
		$this->assertGreaterThan(expected: 4.5, actual: SecretDetector::entropy(value: self::token(length: 64)));
		$this->assertSame(expected: 0.0, actual: SecretDetector::entropy(value: ''));
	}//end testEntropy()

	/**
	 * Scenario "A BSN blocks the publish": 11-proef numbers are found, look-alikes are not.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/outbound-content-guard/spec.md#scenario-a-bsn-blocks-the-publish
	 */
	public function testBsn(): void {
		$this->assertTrue(condition: PersonalDataDetector::elfproef(digits: self::BSN));
		$this->assertFalse(condition: PersonalDataDetector::elfproef(digits: '111222334'));
		$this->assertFalse(condition: PersonalDataDetector::elfproef(digits: '11122233'), message: 'eight digits are not a BSN');
		foreach ([self::BSN.' is het nummer', 'BSN: '.self::BSN, 'bsn 202455907'] as $text) {
			$this->assertStringContainsString(needle: '[REDACTED:bsn]', haystack: $this->redacted(text: $text), message: $text);
		}

		foreach (['zaak 202455907', 'tel 111222333', 'CON-111222333', 'v1.111222333.2', 'abc111222333', 'https://example.org/111222333', '999999999', '1112223334'] as $text) {
			$this->assertSame(expected: $text, actual: $this->redacted(text: $text), message: $text);
		}

		$verdict = $this->guard()->check(text: 'zaak 202455907 en BSN: '.self::BSN);
		$this->assertTrue(condition: $verdict->blocked());
		$this->assertSame(expected: ['bsn' => 1], actual: $verdict->countsByType());
	}//end testBsn()

	/**
	 * IBANs pass mod-97 in NL, BE and DE shape; bad checksums and lengths do not.
	 *
	 * @return void
	 */
	public function testIban(): void {
		foreach (['Overboeken naar '.self::IBAN.' svp', 'NL91 ABNA 0417 1643 00', 'BE68539007547034', 'DE89370400440532013000'] as $text) {
			$this->assertStringContainsString(needle: '[REDACTED:iban]', haystack: $this->redacted(text: $text), message: $text);
		}

		$this->assertFalse(condition: PersonalDataDetector::isIban(raw: 'NL92ABNA0417164300'));
		$this->assertFalse(condition: PersonalDataDetector::isIban(raw: 'NL91ABNA04171643'), message: 'too short for NL');
		foreach (['NL92ABNA0417164300', 'NL91ABNA04171643', 'FR1420041010050500013M02606', 'NLDESIGNTOKENS2024'] as $text) {
			$this->assertSame(expected: $text, actual: $this->redacted(text: $text), message: $text);
		}
	}//end testIban()

	/**
	 * E-mail addresses, but not retina asset names or mentions.
	 *
	 * @return void
	 */
	public function testEmail(): void {
		$this->assertSame(expected: 'mail naar [REDACTED:email] graag', actual: $this->redacted(text: 'mail naar j.jansen+test@mail.voorbeeldgemeente.nl graag'));
		foreach (['icon@2x.png', 'ping @someone', 'a @ b'] as $text) {
			$this->assertSame(expected: $text, actual: $this->redacted(text: $text), message: $text);
		}
	}//end testEmail()

	/**
	 * Dutch phone numbers in their usual shapes; dates, versions, permalinks and bare ids stay.
	 *
	 * @return void
	 */
	public function testPhone(): void {
		foreach (['bel 06-12345678 als het niet lukt', 'M 06 12345678 E', 'T  +31 (0)20 123 45 67 |', 'Tel : +31201234567 | E-mail', 'bereikbaar op 020 123 4567 en per mail'] as $text) {
			$this->assertStringContainsString(needle: '[REDACTED:phone]', haystack: $this->redacted(text: $text), message: $text);
		}

		foreach (['Uitval 2023-01-27 - 2023-01-30', 'gepland op 2024-11-14 om 10:08', 'versie 0.12.345678 uitgerold', 'https://example.slack.com/archives/C03/p01692878770', 'objectnummer 0123456789 verwerkt', '06-1234', 'iban 0612345678', 'zie het pad /bellijst/06-12345678 in de app'] as $text) {
			$this->assertSame(expected: $text, actual: $this->redacted(text: $text), message: $text);
		}
	}//end testPhone()

	/**
	 * A postcode with a house number nearby; a bare postcode, a year or a unit stays.
	 *
	 * @return void
	 */
	public function testPostcodeWithHouseNumber(): void {
		foreach (['Voorbeeldstraat 10, 1234 AB Voorbeeldstad', 'adres: 1234 AB 52, Voorbeeldstad', 'Voorbeeldweg 1, 1234AB Dorp', 'postcode 1234 ab huisnummer 1'] as $text) {
			$this->assertStringContainsString(needle: '[REDACTED:postcode_huisnummer]', haystack: $this->redacted(text: $text), message: $text);
		}

		foreach (['regio 1234 AB valt onder de provincie', '2024 AB heeft 3 releases gehad', 'straat 12 met 1234 ab erbij', 'bestand van 1024 KB op schijf 2'] as $text) {
			$this->assertSame(expected: $text, actual: $this->redacted(text: $text), message: $text);
		}
	}//end testPostcodeWithHouseNumber()

	/**
	 * A date near a person-context word.
	 *
	 * @return void
	 */
	public function testBirthdate(): void {
		$this->assertSame(expected: 'betrokkene is geboren op [REDACTED:birthdate] te Voorbeeldstad', actual: $this->redacted(text: 'betrokkene is geboren op 14-11-1984 te Voorbeeldstad'));
		$this->assertStringContainsString(needle: '[REDACTED:birthdate]', haystack: $this->redacted(text: 'einddatum contract 31-12-2025 vastleggen'));
	}//end testBirthdate()

	/**
	 * Scenario "A denylisted client name is redacted": whole words, any case and spacing.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-12-20-case-publish-to-github/specs/outbound-content-guard/spec.md#requirement-an-administrator-maintains-a-denylist-in-a-register-req-ocg-003
	 *
	 * @spec openspec/specs/outbound-content-guard/spec.md#scenario-a-denylisted-client-name-is-redacted
	 */
	public function testDenylistedNames(): void {
		$denylist = [['name' => 'Piet Voorbeeld', 'type' => 'person_name'], ['name' => 'Gemeente Testdorp', 'type' => 'client_name'], ['name' => 'Acme', 'type' => 'client_name'], ['name' => 'X', 'type' => 'client_name']];
		$this->assertSame(expected: '[REDACTED:person_name] van [REDACTED:client_name] meldt een fout', actual: $this->redacted(text: 'Piet  Voorbeeld van gemeente testdorp meldt een fout', denylist: $denylist));
		$this->assertSame(expected: 'Acmeville en X', actual: $this->redacted(text: 'Acmeville en X', denylist: $denylist));
	}//end testDenylistedNames()

	/**
	 * Scenario "A hit is redacted and only its type and fingerprint are logged".
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-12-20-case-publish-to-github/specs/outbound-content-guard/spec.md#requirement-a-hit-is-redacted-and-sent-to-review-req-ocg-005
	 *
	 * @spec openspec/specs/outbound-content-guard/spec.md#scenario-a-hit-is-redacted-and-only-its-type-and-fingerprint-are-logged
	 */
	public function testTheLogCarriesNoValue(): void {
		$password = 'Geheim'.'123!';
		$verdict  = $this->guard()->check(text: "login met wachtwoord: $password, BSN ".self::BSN, context: 'case c-1 body');

		$this->assertTrue(condition: $verdict->blocked());
		$this->assertSame(expected: ['password' => 1, 'bsn' => 1], actual: $verdict->countsByType());
		$this->assertCount(expectedCount: 1, haystack: $this->logged);
		$line = json_encode($this->logged).json_encode($verdict->findings);
		$this->assertStringNotContainsString(needle: $password, haystack: $line);
		$this->assertStringNotContainsString(needle: self::BSN, haystack: $line);
		$this->assertStringContainsString(needle: 'case c-1 body', haystack: $line);
	}//end testTheLogCarriesNoValue()

	/**
	 * A fingerprint is stable on one instance and differs between instances.
	 *
	 * @return void
	 */
	public function testFingerprintsAreKeyedOnTheInstance(): void {
		$text = 'BSN '.self::BSN;
		$here = $this->guard()->check(text: $text)->findings[0]['fingerprint'];

		$this->assertSame(expected: $here, actual: $this->guard()->check(text: $text)->findings[0]['fingerprint']);
		$this->assertNotSame(expected: $here, actual: $this->guard(secret: 'other')->check(text: $text)->findings[0]['fingerprint']);
		$this->assertMatchesRegularExpression(pattern: '/^[0-9a-f]{16}$/', string: $here);
	}//end testFingerprintsAreKeyedOnTheInstance()

	/**
	 * Overlapping hits become one redaction (a password inside a connection string).
	 *
	 * @return void
	 */
	public function testOverlappingHitsMerge(): void {
		$verdict = $this->guard()->check(text: 'Server=sql01;Database=x;Password='.self::token(length: 10).'; klaar');

		$this->assertSame(expected: '[REDACTED:connection_string] klaar', actual: $verdict->redacted);
		$this->assertCount(expectedCount: 1, haystack: $verdict->findings);
	}//end testOverlappingHitsMerge()
}//end class
