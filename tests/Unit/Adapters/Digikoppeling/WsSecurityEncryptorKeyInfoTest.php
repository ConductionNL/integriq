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
	 * A self-signed certificate whose subject (and so issuer) repeats an attribute.
	 *
	 * Made with the openssl CLI: PHP's openssl_csr_new() takes one string per
	 * DN attribute (an array value becomes the literal "Array" with a warning),
	 * so it cannot produce a repeated attribute.
	 *
	 * @param string $subject The subject in openssl's `/K=V/K=V` form.
	 *
	 * @return string The PEM.
	 */
	private function cliCertificate(string $subject): string {
		$dir = sys_get_temp_dir() . '/wsse-keyinfo-' . bin2hex(random_bytes(6));
		mkdir($dir);
		$command = sprintf(
			'openssl req -x509 -newkey rsa:2048 -nodes -days 1 -keyout %s -out %s -subj %s 2>/dev/null',
			escapeshellarg($dir . '/key.pem'),
			escapeshellarg($dir . '/cert.pem'),
			escapeshellarg($subject)
		);
		exec($command, $output, $status);
		$pem = (string)@file_get_contents($dir . '/cert.pem');
		@unlink($dir . '/key.pem');
		@unlink($dir . '/cert.pem');
		@rmdir($dir);
		if ($status !== 0 || $pem === '') {
			$this->markTestSkipped('The openssl CLI is needed to make a certificate with a repeated DN attribute.');
		}

		return $pem;
	}//end cliCertificate()

	/**
	 * A repeated issuer attribute is written as one `+`-joined value.
	 *
	 * @return void
	 */
	public function testAMultiValuedIssuerAttributeIsJoined(): void {
		$pem = $this->cliCertificate(subject: '/CN=partner/OU=u1/OU=u2');
		$this->assertSame(['u1', 'u2'], openssl_x509_parse($pem)['issuer']['OU'], 'fixture: the issuer repeats OU');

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
