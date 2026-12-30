<?php

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\Lti;

use OCA\Integriq\Exception\LtiValidationException;
use OCA\Integriq\Service\Lti\LtiPlatformHint;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\Security\ICrypto;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * LtiPlatformHint signs the launch context into one opaque hint and verifies it on the way back.
 *
 * @spec openspec/specs/lti-platform/spec.md
 */
#[CoversClass(LtiPlatformHint::class)]
final class LtiPlatformHintTest extends TestCase {

	/**
	 * The clock the hint reads, in seconds.
	 *
	 * @var integer
	 */
	private int $now = 1_800_000_000;

	/**
	 * The secret the fake crypto signs with.
	 *
	 * @var string
	 */
	private string $secret = 'instance-secret';

	/**
	 * The messages the fake crypto was asked to sign.
	 *
	 * @var array<int, string>
	 */
	private array $signed = [];

	/**
	 * A hint over a fake HMAC with the current secret and a clock that reads `$this->now`.
	 *
	 * @return LtiPlatformHint
	 */
	private function hint(): LtiPlatformHint {
		$crypto = $this->createMock(ICrypto::class);
		$crypto->method('calculateHMAC')->willReturnCallback(
			function (string $message): string {
				$this->signed[] = $message;
				return hash_hmac('sha256', $message, $this->secret, true);
			}
		);
		$time = $this->createMock(ITimeFactory::class);
		$time->method('getTime')->willReturnCallback(fn (): int => $this->now);

		return new LtiPlatformHint($crypto, $time);
	}//end hint()

	/**
	 * Base64url-encode without padding, as the hint does.
	 *
	 * @param string $data The raw bytes.
	 *
	 * @return string
	 */
	private static function encode(string $data): string {
		return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
	}//end encode()

	/**
	 * The failure a call raises, so its check and status can be asserted.
	 *
	 * @param callable $call The call that must fail.
	 *
	 * @return LtiValidationException
	 */
	private function failureOf(callable $call): LtiValidationException {
		try {
			$call();
		} catch (LtiValidationException $failure) {
			return $failure;
		}

		$this->fail('The call did not fail');
	}//end failureOf()

	/**
	 * An issued hint verifies and returns the context with an expiry five minutes ahead.
	 *
	 * @return void
	 */
	public function testAnIssuedHintVerifiesAndCarriesTheContextAndItsExpiry(): void {
		$context = ['userId' => 'anna', 'placementId' => 'p-1', 'returnUrl' => 'https://cloud.example/apps/learniq/course/1'];
		$hint    = $this->hint();

		$issued = $hint->issue($context);

		$this->assertSame($context + ['exp' => ($this->now + 300)], $hint->verify($issued));
		$this->assertSame(300, LtiPlatformHint::TTL_SECONDS);
	}//end testAnIssuedHintVerifiesAndCarriesTheContextAndItsExpiry()

	/**
	 * The hint is base64url without padding and its signature is domain-separated from other HMACs.
	 *
	 * @return void
	 */
	public function testTheHintIsBase64UrlAndItsSignatureIsDomainSeparated(): void {
		$hint = $this->hint();

		$issued = $hint->issue(['returnUrl' => 'https://cloud.example/a?b=c']);

		$this->assertMatchesRegularExpression('/^[A-Za-z0-9_-]+\.[A-Za-z0-9_-]+$/', $issued);
		[$body] = explode('.', $issued);
		$this->assertSame(['integriq.lti.platform-hint.v1.' . $body], $this->signed);
		$this->assertStringContainsString('https://cloud.example/a?b=c', (string)base64_decode(strtr($body, '-_', '+/')));
	}//end testTheHintIsBase64UrlAndItsSignatureIsDomainSeparated()

	/**
	 * Peek reads the payload of a hint whose signature is wrong, without trusting it.
	 *
	 * @return void
	 */
	public function testPeekReadsThePayloadWithoutCheckingTheSignature(): void {
		$body = self::encode((string)json_encode(['userId' => 'bram', 'exp' => 1]));

		$this->assertSame(['userId' => 'bram', 'exp' => 1], $this->hint()->peek($body . '.not-a-signature'));
	}//end testPeekReadsThePayloadWithoutCheckingTheSignature()

	/**
	 * A hint without exactly one dot, or with a body that is not a JSON object, is malformed.
	 *
	 * @return void
	 */
	public function testAMalformedHintIsRefusedAsAHintFailure(): void {
		$hint = $this->hint();
		foreach (['no-dot-at-all', 'a.b.c', self::encode('not json') . '.sig', '!!!.sig', self::encode('"a string"') . '.sig'] as $malformed) {
			$failure = $this->failureOf(fn () => $hint->peek($malformed));

			$this->assertSame('The login hint is malformed', $failure->getMessage(), $malformed);
			$this->assertSame(['check' => 'hint'], $failure->getDetails());
			$this->assertSame(400, $failure->getHttpStatus());
		}
	}//end testAMalformedHintIsRefusedAsAHintFailure()

	/**
	 * A hint whose payload was changed after signing does not verify.
	 *
	 * @return void
	 */
	public function testATamperedPayloadDoesNotVerify(): void {
		$hint             = $this->hint();
		[, $signature]    = explode('.', $hint->issue(['userId' => 'anna']));
		$forged           = self::encode((string)json_encode(['userId' => 'mallory', 'exp' => ($this->now + 300)])) . '.' . $signature;

		$failure = $this->failureOf(fn () => $hint->verify($forged));

		$this->assertSame('The login hint signature does not verify', $failure->getMessage());
		$this->assertSame(['check' => 'hint'], $failure->getDetails());
		$this->assertSame(400, $failure->getHttpStatus());
	}//end testATamperedPayloadDoesNotVerify()

	/**
	 * A hint signed with another instance's secret does not verify.
	 *
	 * @return void
	 */
	public function testAHintFromAnotherSecretDoesNotVerify(): void {
		$issued       = $this->hint()->issue(['userId' => 'anna']);
		$this->secret = 'another-instance';

		$failure = $this->failureOf(fn () => $this->hint()->verify($issued));

		$this->assertSame(['check' => 'hint'], $failure->getDetails());
	}//end testAHintFromAnotherSecretDoesNotVerify()

	/**
	 * A hint is valid up to and including its expiry second and refused one second later.
	 *
	 * @return void
	 */
	public function testAHintExpiresFiveMinutesAfterItWasIssued(): void {
		$hint   = $this->hint();
		$issued = $hint->issue(['userId' => 'anna']);

		$this->now += 300;
		$this->assertSame('anna', $hint->verify($issued)['userId']);

		$this->now += 1;
		$failure = $this->failureOf(fn () => $hint->verify($issued));

		$this->assertSame('The login hint has expired; start the launch again', $failure->getMessage());
		$this->assertSame(['check' => 'hint-expired'], $failure->getDetails());
		$this->assertSame(400, $failure->getHttpStatus());
	}//end testAHintExpiresFiveMinutesAfterItWasIssued()

	/**
	 * A correctly signed payload without an expiry counts as expired.
	 *
	 * @return void
	 */
	public function testASignedPayloadWithoutAnExpiryIsExpired(): void {
		$hint = $this->hint();
		$body = self::encode((string)json_encode(['userId' => 'anna']));
		$sig  = self::encode(hash_hmac('sha256', 'integriq.lti.platform-hint.v1.' . $body, $this->secret, true));

		$failure = $this->failureOf(fn () => $hint->verify($body . '.' . $sig));

		$this->assertSame(['check' => 'hint-expired'], $failure->getDetails());
	}//end testASignedPayloadWithoutAnExpiryIsExpired()
}//end class
