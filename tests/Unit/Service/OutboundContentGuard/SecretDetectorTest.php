<?php

/**
 * Tests for the outbound guard's SecretDetector: provider tokens, connection strings, JWTs,
 * password assignments and high-entropy tokens.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service\OutboundContentGuard
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git_id>
 *
 * @link https://www.integriq.nl
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\OutboundContentGuard;

use OCA\Integriq\Service\OutboundContentGuard\SecretDetector;
use PHPUnit\Framework\TestCase;

/**
 * Secret-shaped values are assembled at run time from harmless parts, so this file carries
 * nothing a secret scanner would flag.
 *
 * @spec openspec/changes/archive/2026-12-20-case-publish-to-github/specs/outbound-content-guard/spec.md#requirement-every-publish-passes-the-outbound-content-guard-req-ocg-001
 */
final class SecretDetectorTest extends TestCase {
	/**
	 * The hit types the detector finds in a text, in order.
	 *
	 * @param string $text The text.
	 *
	 * @return list<string>
	 */
	private static function types(string $text): array {
		return array_map(static fn ($hit): string => $hit->type, (new SecretDetector())->find(text: $text));
	}//end types()

	/**
	 * Each provider's token shape is typed with the provider's name.
	 *
	 * @return void
	 */
	public function testProviderTokensAreTypedByProvider(): void {
		self::assertSame(['secret:github'], self::types('see '.'ghp_'.str_repeat('aB3dE6', 6).' here'));
		self::assertSame(['secret:aws'], self::types('key '.'AKIA'.str_repeat('Q', 16)));
		self::assertSame(['secret:anthropic'], self::types('sk-'.'ant-'.str_repeat('a', 40)));
		self::assertSame(['secret:gitlab'], self::types('glpat'.'-'.str_repeat('z', 20)));
		self::assertSame(['secret:slack'], self::types('xo'.'xb-'.str_repeat('1', 12)));
	}//end testProviderTokensAreTypedByProvider()

	/**
	 * A database URL, an ADO-style connection string and a URL with credentials each count.
	 *
	 * @return void
	 */
	public function testConnectionStringsAndBasicAuthUrlsAreFound(): void {
		self::assertSame(['connection_string'], self::types('postgres://app:pw@db.internal/orders'));
		self::assertContains('connection_string', self::types('Server=db1;Database=x;User Id=u;Password=hunter2;'));
		self::assertContains('basic_auth_url', self::types('https://deploy:s3cr3t@example.org/path'));
		self::assertSame([], self::types('https://example.org/path'));
	}//end testConnectionStringsAndBasicAuthUrlsAreFound()

	/**
	 * Three base64url segments that start the way a JWT does are a JWT.
	 *
	 * @return void
	 */
	public function testAJwtIsFound(): void {
		$jwt = 'eyJ'.'hbGciOiJI.'.'eyJ'.'zdWIiOiIxMjM0.'.'c2lnbmF0dXJl';

		self::assertSame(['jwt'], self::types('Authorization '.$jwt));
	}//end testAJwtIsFound()

	/**
	 * A secret word followed by a value is a password hit that covers the value only.
	 *
	 * @return void
	 */
	public function testAPasswordAssignmentCoversTheValueOnly(): void {
		$text = 'login with wachtwoord: Zomer2026! please';
		$hits = (new SecretDetector())->find(text: $text);

		self::assertCount(1, $hits);
		self::assertSame('password', $hits[0]->type);
		self::assertSame('Zomer2026!', substr($text, $hits[0]->start, ($hits[0]->end - $hits[0]->start)));
	}//end testAPasswordAssignmentCoversTheValueOnly()

	/**
	 * A placeholder or a value shorter than four characters is not a password.
	 *
	 * @return void
	 */
	public function testPlaceholdersAndShortValuesAreNotPasswords(): void {
		self::assertSame([], self::types('password: changeme'));
		self::assertSame([], self::types('password = ****'));
		self::assertSame([], self::types('token: <your-token>'));
		self::assertSame([], self::types('pin: 12'));
		self::assertSame([], self::types('The password is documented elsewhere.'));
	}//end testPlaceholdersAndShortValuesAreNotPasswords()

	/**
	 * A long mixed-case token with enough entropy is flagged when it stands alone.
	 *
	 * @return void
	 */
	public function testALongHighEntropyTokenIsFlagged(): void {
		$token = 'Zk3QpL9xWm2RtV7bNc4YdF8hJs6GaE1uXo5iKq0T';

		self::assertSame(['high_entropy_token'], self::types('opaque '.$token.' end'));
		self::assertSame([], self::types('opaque '.strtolower($token).' end'));
	}//end testALongHighEntropyTokenIsFlagged()

	/**
	 * Hex digests, short strings and single-case strings are not tokens.
	 *
	 * @return void
	 */
	public function testLooksLikeTokenRefusesHexShortAndUniformStrings(): void {
		self::assertTrue(SecretDetector::looksLikeToken(token: 'Zk3QpL9xWm2RtV7bNc4YdF8hJs6GaE1uXo5iKq0T'));
		self::assertFalse(SecretDetector::looksLikeToken(token: str_repeat('ab12', 10)));
		self::assertFalse(SecretDetector::looksLikeToken(token: 'Zk3QpL9xWm2RtV7bNc4Y'));
		self::assertFalse(SecretDetector::looksLikeToken(token: 'zk3qpl9xwm2rtv7bnc4ydf8hjs6gae1u'));
		self::assertFalse(SecretDetector::looksLikeToken(token: 'Abc1-Abc1-Abc1-Abc1-Abc1-Abc1-Abc1-Abc1'));
	}//end testLooksLikeTokenRefusesHexShortAndUniformStrings()

	/**
	 * Entropy is zero for nothing or one repeated character and grows with the alphabet.
	 *
	 * @return void
	 */
	public function testEntropyGrowsWithTheAlphabet(): void {
		self::assertSame(0.0, SecretDetector::entropy(value: ''));
		self::assertEqualsWithDelta(0.0, SecretDetector::entropy(value: 'aaaa'), 0.0001);
		self::assertEqualsWithDelta(1.0, SecretDetector::entropy(value: 'abab'), 0.0001);
		self::assertEqualsWithDelta(2.0, SecretDetector::entropy(value: 'abcd'), 0.0001);
	}//end testEntropyGrowsWithTheAlphabet()
}//end class
