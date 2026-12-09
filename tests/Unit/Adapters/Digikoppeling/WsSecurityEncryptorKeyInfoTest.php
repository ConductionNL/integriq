<?php

/**
 * Unit tests for WsSecurityEncryptor::encrypt() key info and key wrapping refusal.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Adapters\Digikoppeling
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Adapters\Digikoppeling;

use OCA\Integriq\Adapters\Digikoppeling\WsSecurityEncryptor;
use OCA\Integriq\Exception\DigikoppelingException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * Multi-valued issuer names and a key too small to wrap the content key.
 */
#[CoversClass(WsSecurityEncryptor::class)]
class WsSecurityEncryptorKeyInfoTest extends TestCase {

	private const ENVELOPE = '<soap:Envelope xmlns:soap="http://schemas.xmlsoap.org/soap/envelope/"><soap:Body>'
		. '<stuf:npsLa01 xmlns:stuf="http://www.egem.nl/StUF/StUF0301"><stuf:bsn>999993653</stuf:bsn></stuf:npsLa01>'
		. '</soap:Body></soap:Envelope>';

	/**
	 * A self-signed certificate.
	 *
	 * @param int   $bits    The RSA key size.
	 * @param array $subject The subject.
	 *
	 * @return string The PEM.
	 */
	private function certificate(int $bits, array $subject): string {
		$key = openssl_pkey_new(['private_key_bits' => $bits, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
		$this->assertNotFalse($key);
		$x509 = openssl_csr_sign(openssl_csr_new($subject, $key), null, $key, 1);
		openssl_x509_export($x509, $pem);

		return (string)$pem;
	}//end certificate()

	/**
	 * A repeated issuer attribute is written as one `+`-joined value.
	 *
	 * @return void
	 */
	public function testAMultiValuedIssuerAttributeIsJoined(): void {
		$pem = $this->certificate(bits: 2048, subject: ['commonName' => 'partner', 'organizationalUnitName' => ['u1', 'u2']]);

		$encrypted = (new WsSecurityEncryptor())->encrypt(soapEnvelopeXml: self::ENVELOPE, partnerCertificatePem: $pem);

		$this->assertStringContainsString('OU=u1+u2', $encrypted);
		$this->assertStringNotContainsString('999993653', $encrypted);
	}//end testAMultiValuedIssuerAttributeIsJoined()

	/**
	 * A partner key too small to wrap the content key with OAEP is refused.
	 *
	 * @return void
	 */
	public function testAKeyTooSmallToWrapIsRefused(): void {
		$pem = $this->certificate(bits: 512, subject: ['commonName' => 'tiny']);

		$this->expectException(DigikoppelingException::class);
		$this->expectExceptionMessage('Cannot encrypt: the SOAP body could not be encrypted for the partner certificate.');
		(new WsSecurityEncryptor())->encrypt(soapEnvelopeXml: self::ENVELOPE, partnerCertificatePem: $pem);
	}//end testAKeyTooSmallToWrapIsRefused()
}//end class
