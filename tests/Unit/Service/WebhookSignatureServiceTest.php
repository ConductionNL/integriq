<?php

/**
 * Unit tests for WebhookSignatureService.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2
 *
 * @spec openspec/changes/archive/2026-06-14-openconnector-webhook-signing/tasks.md#task-6
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service;

use OCA\Integriq\Service\WebhookSignatureService;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * Tests for the shared webhook HMAC sign/verify service.
 *
 * @spec openspec/changes/archive/2026-06-14-openconnector-webhook-signing/tasks.md#task-6
 */
class WebhookSignatureServiceTest extends TestCase {

	/**
	 * @var WebhookSignatureService
	 */
	private WebhookSignatureService $service;

	/**
	 * @var LoggerInterface|\PHPUnit\Framework\MockObject\MockObject
	 */
	private $logger;

	/**
	 * Set up test fixtures.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();
		$this->logger = $this->createMock(LoggerInterface::class);
		$this->service = new WebhookSignatureService($this->logger);
	}//end setUp()

	/**
	 * Generated secrets are prefixed and have sufficient entropy.
	 *
	 * @return void
	 */
	public function testGenerateSecretShape(): void {
		$secret = $this->service->generateSecret();
		$this->assertStringStartsWith('whsec_', $secret);
		$this->assertGreaterThan(40, strlen($secret));
		$this->assertNotSame($secret, $this->service->generateSecret());
	}//end testGenerateSecretShape()

	/**
	 * REQ-WHS-001: openconnector scheme round trips.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/webhook-signing/spec.md#scenario-a-correctly-signed-inbound-webhook-passes-the-gate
	 */
	public function testOpenConnectorRoundTrip(): void {
		$secret = 'whsec_abc';
		$body = '{"hello":"world"}';
		$header = $this->service->sign(rawBody: $body, secret: $secret);

		$ok = $this->service->verify(
			rawBody: $body,
			headerValue: $header,
			config: ['scheme' => 'openconnector', 'secret' => $secret]
		);
		$this->assertTrue($ok);
	}//end testOpenConnectorRoundTrip()

	/**
	 * Signing covers the exact body bytes — any mutation fails verification.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/webhook-signing/spec.md#scenario-a-tampered-body-is-rejected-before-side-effects
	 */
	public function testRawBytesInvariance(): void {
		$secret = 'whsec_abc';
		$header = $this->service->sign(rawBody: '{"a":1}', secret: $secret);

		$tampered = $this->service->verify(
			rawBody: '{"a":2}',
			headerValue: $header,
			config: ['scheme' => 'openconnector', 'secret' => $secret]
		);
		$this->assertFalse($tampered);
	}//end testRawBytesInvariance()

	/**
	 * REQ-WHS-003: a timestamp outside the tolerance window is rejected.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/webhook-signing/spec.md#scenario-a-replayed-request-outside-the-tolerance-window-is-rejected
	 */
	public function testStaleTimestampRejected(): void {
		$secret = 'whsec_abc';
		$body = '{"a":1}';
		$old = (time() - 600);
		$header = $this->service->sign(rawBody: $body, secret: $secret, previousSecret: null, timestamp: $old);

		$ok = $this->service->verify(
			rawBody: $body,
			headerValue: $header,
			config: ['scheme' => 'openconnector', 'secret' => $secret, 'toleranceSeconds' => 300]
		);
		$this->assertFalse($ok);
	}//end testStaleTimestampRejected()

	/**
	 * REQ-WHS-002: dual-signed header verifies against either secret.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/webhook-signing/spec.md#scenario-rotation-keeps-old-secret-receivers-working-through-the-grace-window
	 */
	public function testDualSignVerifiesAgainstEitherSecret(): void {
		$current = 'whsec_new';
		$previous = 'whsec_old';
		$body = '{"a":1}';
		$header = $this->service->sign(rawBody: $body, secret: $current, previousSecret: $previous);

		$this->assertCount(2, array_filter(explode(',', $header), static fn ($p) => str_starts_with(trim($p), 'v1=')));

		$byNew = $this->service->verify($body, $header, ['scheme' => 'openconnector', 'secret' => $current]);
		$byOld = $this->service->verify($body, $header, ['scheme' => 'openconnector', 'secret' => $previous]);
		$this->assertTrue($byNew);
		$this->assertTrue($byOld);
	}//end testDualSignVerifiesAgainstEitherSecret()

	/**
	 * REQ-WHS-003: github scheme verifies without a timestamp.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/webhook-signing/spec.md#scenario-github-style-senders-verify-without-a-timestamp
	 */
	public function testGithubSchemeRoundTrip(): void {
		$secret = 'whsec_abc';
		$body = '{"a":1}';
		$header = 'sha256=' . hash_hmac('sha256', $body, $secret);

		$ok = $this->service->verify(
			rawBody: $body,
			headerValue: $header,
			config: ['scheme' => 'github', 'secret' => $secret]
		);
		$this->assertTrue($ok);
	}//end testGithubSchemeRoundTrip()

	/**
	 * A missing or malformed header fails verification (no exception).
	 *
	 * @return void
	 */
	public function testMalformedHeaderFails(): void {
		$this->assertFalse(
			$this->service->verify('{"a":1}', '', ['scheme' => 'openconnector', 'secret' => 'whsec_abc'])
		);
		$this->assertFalse(
			$this->service->verify('{"a":1}', 'garbage', ['scheme' => 'openconnector', 'secret' => 'whsec_abc'])
		);
	}//end testMalformedHeaderFails()

	/**
	 * REQ-WHS-002: rotation grace window expiry is computed correctly.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/webhook-signing/spec.md#scenario-rotation-keeps-old-secret-receivers-working-through-the-grace-window
	 */
	public function testRotationGraceWindow(): void {
		$this->assertTrue($this->service->isRotationGraceActive((new \DateTime('-1 hour'))->format('c')));
		$this->assertFalse($this->service->isRotationGraceActive((new \DateTime('-25 hour'))->format('c')));
		$this->assertFalse($this->service->isRotationGraceActive(null));
		$this->assertFalse($this->service->isRotationGraceActive('not a timestamp'));
	}//end testRotationGraceWindow()

	/**
	 * REQ-WHS-005: a correctly signed Teams post passes.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/webhook-signing/spec.md#requirement-inbound-verification-reads-the-microsoft-teams-scheme-req-whs-005
	 * @spec openspec/specs/webhook-signing/spec.md#scenario-a-correctly-signed-teams-post-passes
	 */
	public function testTeamsSchemeAcceptsACorrectlySignedPost(): void {
		$secret = base64_encode('teams-shared-secret-bytes-0123456789');
		$body = '{"type":"message","text":"hello"}';
		$header = 'HMAC ' . base64_encode(hash_hmac('sha256', $body, base64_decode($secret, true), true));

		$this->assertTrue(
			$this->service->verify(
				rawBody: $body,
				headerValue: $header,
				config: ['scheme' => 'teams', 'secret' => $secret]
			)
		);
	}//end testTeamsSchemeAcceptsACorrectlySignedPost()

	/**
	 * REQ-WHS-005: the secret is used base64-decoded, so a signature made
	 * under the literal secret string is refused.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/webhook-signing/spec.md#requirement-inbound-verification-reads-the-microsoft-teams-scheme-req-whs-005
	 * @spec openspec/specs/webhook-signing/spec.md#scenario-the-secret-is-used-base64-decoded
	 */
	public function testTeamsSchemeRefusesASignatureMadeUnderTheLiteralSecret(): void {
		$secret = base64_encode('teams-shared-secret-bytes-0123456789');
		$body = '{"type":"message","text":"hello"}';
		$header = 'HMAC ' . base64_encode(hash_hmac('sha256', $body, $secret, true));

		$this->assertFalse(
			$this->service->verify(
				rawBody: $body,
				headerValue: $header,
				config: ['scheme' => 'teams', 'secret' => $secret]
			)
		);
	}//end testTeamsSchemeRefusesASignatureMadeUnderTheLiteralSecret()

	/**
	 * REQ-WHS-005: a tampered body fails, and so does a missing header.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/webhook-signing/spec.md#requirement-inbound-verification-reads-the-microsoft-teams-scheme-req-whs-005
	 */
	public function testTeamsSchemeRefusesTamperedBodyAndMissingHeader(): void {
		$secret = base64_encode('teams-shared-secret-bytes-0123456789');
		$body = '{"type":"message","text":"hello"}';
		$header = 'HMAC ' . base64_encode(hash_hmac('sha256', $body, base64_decode($secret, true), true));

		$this->assertFalse(
			$this->service->verify(
				rawBody: '{"type":"message","text":"tampered"}',
				headerValue: $header,
				config: ['scheme' => 'teams', 'secret' => $secret]
			)
		);
		$this->assertFalse(
			$this->service->verify(
				rawBody: $body,
				headerValue: '',
				config: ['scheme' => 'teams', 'secret' => $secret]
			)
		);
		$this->assertFalse(
			$this->service->verify(
				rawBody: $body,
				headerValue: base64_encode(hash_hmac('sha256', $body, base64_decode($secret, true), true)),
				config: ['scheme' => 'teams', 'secret' => $secret]
			)
		);
	}//end testTeamsSchemeRefusesTamperedBodyAndMissingHeader()

	/**
	 * REQ-WHS-005: `toleranceSeconds` is ignored with a logged warning rather
	 * than refused, the way `github` already ignores it.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/webhook-signing/spec.md#requirement-inbound-verification-reads-the-microsoft-teams-scheme-req-whs-005
	 * @spec openspec/specs/webhook-signing/spec.md#scenario-tolerance-is-ignored-rather-than-refused
	 */
	public function testTeamsSchemeIgnoresToleranceWithAWarning(): void {
		$secret = base64_encode('teams-shared-secret-bytes-0123456789');
		$body = '{"type":"message","text":"hello"}';
		$header = 'HMAC ' . base64_encode(hash_hmac('sha256', $body, base64_decode($secret, true), true));

		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects($this->once())
			->method('warning')
			->with($this->stringContains('toleranceSeconds is ignored for scheme "teams"'));
		$service = new WebhookSignatureService($logger);

		$this->assertTrue(
			$service->verify(
				rawBody: $body,
				headerValue: $header,
				config: ['scheme' => 'teams', 'secret' => $secret, 'toleranceSeconds' => 900]
			)
		);
	}//end testTeamsSchemeIgnoresToleranceWithAWarning()

	/**
	 * A secret equal to the export placeholder never verifies, even with a matching signature.
	 *
	 * @return void
	 */
	public function testThePlaceholderSecretNeverVerifies(): void {
		$placeholder = '***REDACTED***';
		$body = '{"a":1}';
		$header = $this->service->sign(rawBody: $body, secret: $placeholder, timestamp: time());

		$this->assertFalse($this->service->verify(rawBody: $body, headerValue: $header, config: ['secret' => $placeholder]));
		$this->assertTrue($this->service->verify(rawBody: $body, headerValue: $this->service->sign(rawBody: $body, secret: 'whsec_x', timestamp: time()), config: ['secret' => 'whsec_x']));
	}//end testThePlaceholderSecretNeverVerifies()
}//end class
