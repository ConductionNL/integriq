<?php

/**
 * Unit tests for CertificatePinMatcher: which live client certificate
 * credential pins a presented certificate, by fingerprint or by issuing CA
 * and subject pattern.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service\Consumer
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 *
 * @spec openspec/changes/archive/2026-11-26-access-consumer-credentials/specs/authorization-jwt/spec.md#requirement-an-endpoint-can-require-a-client-certificate-req-cred-004
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\Consumer;

use DateTimeImmutable;
use OCA\Integriq\Service\Auth\ClientCertificate;
use OCA\Integriq\Service\Auth\PemCertificateParser;
use OCA\Integriq\Service\Consumer\CertificatePinMatcher;
use OCA\Integriq\Service\Consumer\ConsumerCredentials;
use OCA\Integriq\Service\Helper\QuietCall;
use OCA\Integriq\Tests\Unit\Service\Auth\ClientCertificateFixtures;
use OCP\IAppConfig;
use OCP\Security\ISecureRandom;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

/**
 * Certificate pins.
 */
#[CoversClass(CertificatePinMatcher::class)]
#[UsesClass(ConsumerCredentials::class)]
#[UsesClass(ClientCertificate::class)]
#[UsesClass(PemCertificateParser::class)]
#[UsesClass(QuietCall::class)]
final class CertificatePinMatcherTest extends TestCase {

	/**
	 * The subject pattern that fits the PKIoverheid fixture.
	 */
	private const PKIO_PATTERN = '/C=NL/O=Gemeente Voorbeeld/*serialNumber=' . ClientCertificateFixtures::OIN . '*';

	/**
	 * A fixture certificate, parsed.
	 *
	 * @param string $name The fixture name.
	 *
	 * @return ClientCertificate
	 */
	private static function cert(string $name): ClientCertificate {
		$certificate = (new PemCertificateParser())->parse(pem: ClientCertificateFixtures::pems()[$name]);
		self::assertNotNull($certificate);

		return $certificate;
	}//end cert()

	/**
	 * The matcher over the real credential rules.
	 *
	 * @return CertificatePinMatcher
	 */
	private function matcher(): CertificatePinMatcher {
		return new CertificatePinMatcher(
			credentials: new ConsumerCredentials($this->createMock(IAppConfig::class), $this->createMock(ISecureRandom::class))
		);
	}//end matcher()

	/**
	 * A fingerprint pin, stored in upper case, matches at its own index; entries before it that are no certificate pin are skipped.
	 *
	 * @return void
	 */
	public function testAFingerprintPinMatchesAtItsIndex(): void {
		$pkio = self::cert(name: 'pkio');
		$list = [
			'not a credential',
			['type' => ConsumerCredentials::TYPE_API_KEY, 'fingerprint' => $pkio->fingerprint],
			['type' => ConsumerCredentials::TYPE_CLIENT_CERTIFICATE, 'fingerprint' => self::cert(name: 'plain')->fingerprint],
			['type' => ConsumerCredentials::TYPE_CLIENT_CERTIFICATE, 'fingerprint' => strtoupper($pkio->fingerprint)],
		];

		$this->assertSame(3, $this->matcher()->matching(credentials: $list, certificate: $pkio, now: new DateTimeImmutable()));
		$this->assertSame(2, $this->matcher()->matching(credentials: $list, certificate: self::cert(name: 'plain'), now: new DateTimeImmutable()));
		$this->assertNull($this->matcher()->matching(credentials: $list, certificate: self::cert(name: 'rogue'), now: new DateTimeImmutable()));
	}//end testAFingerprintPinMatchesAtItsIndex()

	/**
	 * An expired credential does not match; the next live one with the same pin does.
	 *
	 * @return void
	 */
	public function testAnExpiredCredentialIsPassedOver(): void {
		$pkio = self::cert(name: 'pkio');
		$pin = ['type' => ConsumerCredentials::TYPE_CLIENT_CERTIFICATE, 'fingerprint' => $pkio->fingerprint];
		$now = new DateTimeImmutable();

		$this->assertNull($this->matcher()->matching(credentials: [$pin + ['expiresAt' => '2020-01-01T00:00:00+00:00']], certificate: $pkio, now: $now));
		$this->assertSame(1, $this->matcher()->matching(credentials: [$pin + ['expiresAt' => '2020-01-01T00:00:00+00:00'], $pin], certificate: $pkio, now: $now));
	}//end testAnExpiredCredentialIsPassedOver()

	/**
	 * A certificate outside its own validity never matches, and neither does a value that is not a list.
	 *
	 * @return void
	 */
	public function testAnInvalidCertificateOrANonListNeverMatches(): void {
		$pkio = self::cert(name: 'pkio');
		$list = [['type' => ConsumerCredentials::TYPE_CLIENT_CERTIFICATE, 'fingerprint' => $pkio->fingerprint]];

		$this->assertSame(0, $this->matcher()->matching(credentials: $list, certificate: $pkio, now: (new DateTimeImmutable())->setTimestamp($pkio->validTo)));
		$this->assertNull($this->matcher()->matching(credentials: $list, certificate: $pkio, now: (new DateTimeImmutable())->setTimestamp($pkio->validTo + 1)));
		$this->assertNull($this->matcher()->matching(credentials: $list, certificate: $pkio, now: (new DateTimeImmutable())->setTimestamp($pkio->validFrom - 1)));
		$this->assertNull($this->matcher()->matching(credentials: ['first' => $list[0]], certificate: $pkio, now: new DateTimeImmutable()));
		$this->assertNull($this->matcher()->matching(credentials: 'x', certificate: $pkio, now: new DateTimeImmutable()));
	}//end testAnInvalidCertificateOrANonListNeverMatches()

	/**
	 * An issuer pin matches a certificate its CA signed whose subject fits, not one another CA signed or with another subject.
	 *
	 * @return void
	 */
	public function testAnIssuerPinNeedsTheCaSignatureAndTheSubject(): void {
		$pin = [
			'type' => ConsumerCredentials::TYPE_CLIENT_CERTIFICATE,
			'fingerprint' => '',
			'issuerCertificate' => ClientCertificateFixtures::pems()['ca'],
			'subjectPattern' => self::PKIO_PATTERN,
		];
		$now = new DateTimeImmutable();

		$this->assertSame(0, $this->matcher()->matching(credentials: [$pin], certificate: self::cert(name: 'pkio'), now: $now));
		$this->assertNull($this->matcher()->matching(credentials: [$pin], certificate: self::cert(name: 'rogue'), now: $now), 'same subject, other CA');
		$this->assertNull($this->matcher()->matching(credentials: [$pin], certificate: self::cert(name: 'plain'), now: $now), 'same CA, other subject');
	}//end testAnIssuerPinNeedsTheCaSignatureAndTheSubject()

	/**
	 * An issuer pin without a CA or a pattern, or with a CA that is no certificate, matches nothing.
	 *
	 * @return void
	 */
	public function testAnIncompleteOrBrokenIssuerPinMatchesNothing(): void {
		$pkio = self::cert(name: 'pkio');
		$now = new DateTimeImmutable();
		$type = ['type' => ConsumerCredentials::TYPE_CLIENT_CERTIFICATE];

		$this->assertNull($this->matcher()->matching(credentials: [$type], certificate: $pkio, now: $now), 'no pin at all');
		$this->assertNull($this->matcher()->matching(credentials: [$type + ['subjectPattern' => '*']], certificate: $pkio, now: $now), 'no CA');
		$this->assertNull($this->matcher()->matching(credentials: [$type + ['issuerCertificate' => ClientCertificateFixtures::pems()['ca'], 'subjectPattern' => '']], certificate: $pkio, now: $now), 'no pattern');
		$this->assertNull($this->matcher()->matching(credentials: [$type + ['issuerCertificate' => 'not a pem', 'subjectPattern' => '*']], certificate: $pkio, now: $now), 'broken CA');
	}//end testAnIncompleteOrBrokenIssuerPinMatchesNothing()
}//end class
