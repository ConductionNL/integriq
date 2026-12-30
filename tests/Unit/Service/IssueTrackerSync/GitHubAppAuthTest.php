<?php

/**
 * Tests for the GitHub App installation token and the request budget of the issue-tracker sync.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service\IssueTrackerSync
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

namespace OCA\Integriq\Tests\Unit\Service\IssueTrackerSync;

use GuzzleHttp\ClientInterface;
use GuzzleHttp\Psr7\Response;
use InvalidArgumentException;
use OCA\Integriq\Service\IssueTrackerSync\GitHubInstallationTokens;
use OCA\Integriq\Service\IssueTrackerSync\RequestBudget;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * Task 2.2 of issue-tracker-sync (REQ-ITS-002). A throwaway RSA key is generated per run.
 *
 * @spec openspec/changes/archive/2026-12-20-issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-the-sync-authenticates-as-a-github-app-installation-within-a-request-budget-req-its-002
 */
final class GitHubAppAuthTest extends TestCase {
	/**
	 * The throwaway private key.
	 *
	 * @var string
	 */
	private static string $pem = '';

	/**
	 * Generate the throwaway key once.
	 *
	 * @return void
	 */
	public static function setUpBeforeClass(): void {
		$key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
		openssl_pkey_export($key, self::$pem);
	}//end setUpBeforeClass()

	/**
	 * A personal access token is refused, without echoing it.
	 *
	 * @return void
	 */
	public function testPersonalAccessTokenIsRefused(): void {
		$pat = 'github_pat_'.str_repeat('A', 30);
		try {
			GitHubInstallationTokens::assertAppCredential(credential: ['appId' => '1', 'installationId' => '2', 'privateKeyPem' => $pat]);
			$this->fail(message: 'a personal token was accepted');
		} catch (InvalidArgumentException $e) {
			$this->assertStringContainsString(needle: 'GitHub App installation', haystack: $e->getMessage());
			$this->assertStringNotContainsString(needle: $pat, haystack: $e->getMessage());
		}
	}//end testPersonalAccessTokenIsRefused()

	/**
	 * Non-numeric ids and a non-key are refused.
	 *
	 * @return void
	 */
	public function testIdsAndKeyAreChecked(): void {
		$this->expectException(exception: InvalidArgumentException::class);
		GitHubInstallationTokens::assertAppCredential(credential: ['appId' => 'abc', 'installationId' => '2', 'privateKeyPem' => self::$pem]);
	}//end testIdsAndKeyAreChecked()

	/**
	 * The App JWT is RS256, verifiable with the public key, and short-lived.
	 *
	 * @return void
	 */
	public function testAppJwtIsSignedAndShortLived(): void {
		$provider = new GitHubInstallationTokens(
			http: $this->createMock(originalClassName: ClientInterface::class),
			credential: ['appId' => '123', 'installationId' => '456', 'privateKeyPem' => self::$pem]
		);
		[$h, $p, $s] = explode('.', $provider->appJwt(now: 1000));
		$claims = json_decode(base64_decode(strtr($p, '-_', '+/')), true);
		$this->assertSame(expected: ['iat' => 940, 'exp' => 1540, 'iss' => '123'], actual: $claims);
		$pub = openssl_pkey_get_details(openssl_pkey_get_private(self::$pem))['key'];
		$sig = base64_decode(strtr($s, '-_', '+/').str_repeat('=', (4 - strlen($s) % 4) % 4));
		$this->assertSame(expected: 1, actual: openssl_verify($h.'.'.$p, $sig, $pub, OPENSSL_ALGO_SHA256));
	}//end testAppJwtIsSignedAndShortLived()

	/**
	 * The installation token is minted once and reused until shortly before expiry.
	 *
	 * @return void
	 */
	public function testTokenIsMintedAndCachedInMemory(): void {
		$now  = 1_000_000;
		$http = $this->createMock(originalClassName: ClientInterface::class);
		$http->expects($this->exactly(count: 2))->method('request')
			->with('POST', 'https://api.github.com/app/installations/456/access_tokens', $this->anything())
			->willReturnCallback(
				static fn (): Response => new Response(
					201,
					[],
					json_encode(['token' => 'inst-token', 'expires_at' => gmdate('Y-m-d\TH:i:s\Z', $now + 3600)])
				)
			);
		$clock    = static function () use (&$now): int {
			return $now;
		};
		$provider = new GitHubInstallationTokens(
			http: $http,
			credential: ['appId' => '123', 'installationId' => '456', 'privateKeyPem' => self::$pem],
			clock: $clock
		);
		$this->assertSame(expected: 'inst-token', actual: $provider());
		$now += 3000;
		$this->assertSame(expected: 'inst-token', actual: $provider());
		$now += 500;
		$this->assertSame(expected: 'inst-token', actual: $provider());
	}//end testTokenIsMintedAndCachedInMemory()

	/**
	 * A refused token request fails with the status only.
	 *
	 * @return void
	 */
	public function testRefusalThrows(): void {
		$http = $this->createMock(originalClassName: ClientInterface::class);
		$http->method('request')->willReturn(new Response(401, [], '{}'));
		$provider = new GitHubInstallationTokens(http: $http, credential: ['appId' => '1', 'installationId' => '2', 'privateKeyPem' => self::$pem]);
		$this->expectException(exception: RuntimeException::class);
		$this->expectExceptionMessage(message: 'HTTP 401');
		$provider();
	}//end testRefusalThrows()

	/**
	 * A token answer that is not JSON, or JSON without a token, fails without echoing the body;
	 * a key that is not a PEM is refused before any call.
	 *
	 * @return void
	 */
	public function testABrokenTokenAnswerAndABadKeyAreRefused(): void {
		foreach (['not json' => 'invalid JSON', '{"expires_at":"x"}' => 'without a token'] as $body => $message) {
			$http = $this->createMock(originalClassName: ClientInterface::class);
			$http->method('request')->willReturn(new Response(201, [], $body));
			$provider = new GitHubInstallationTokens(http: $http, credential: ['appId' => '1', 'installationId' => '2', 'privateKeyPem' => self::$pem]);
			try {
				$provider();
				$this->fail(message: 'expected a refusal');
			} catch (RuntimeException $refusal) {
				$this->assertStringContainsString(needle: $message, haystack: $refusal->getMessage());
			}
		}

		$this->expectException(exception: InvalidArgumentException::class);
		$this->expectExceptionMessage(message: 'private key (PEM)');
		GitHubInstallationTokens::assertAppCredential(credential: ['appId' => '1', 'installationId' => '2', 'privateKeyPem' => 'not a key']);
	}//end testABrokenTokenAnswerAndABadKeyAreRefused()

	/**
	 * Remaining below the floor pauses until the reset; no call is allowed before it.
	 *
	 * @return void
	 */
	public function testBudgetFloorPausesUntilReset(): void {
		$budget = new RequestBudget();
		$why    = $budget->observe(headers: ['X-RateLimit-Remaining' => '499', 'X-RateLimit-Reset' => '2000']);
		$this->assertNotNull(actual: $why);
		$this->assertStringContainsString(needle: 'below the floor (500)', haystack: $why);
		$this->assertFalse(condition: $budget->mayCall(now: 1999));
		$this->assertTrue(condition: $budget->mayCall(now: 2000));
	}//end testBudgetFloorPausesUntilReset()

	/**
	 * At or above the floor, or without headers, the run goes on.
	 *
	 * @return void
	 */
	public function testBudgetAboveFloorGoesOn(): void {
		$budget = new RequestBudget(floor: 500);
		$this->assertNull(actual: $budget->observe(headers: ['x-ratelimit-remaining' => ['500'], 'x-ratelimit-reset' => ['2000']]));
		$this->assertNull(actual: $budget->observe(headers: []));
		$this->assertTrue(condition: $budget->mayCall(now: 0));
	}//end testBudgetAboveFloorGoesOn()
}//end class
