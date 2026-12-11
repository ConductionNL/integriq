<?php

/**
 * Unit tests for PemCertificateParser: the fingerprint, one-line subject and
 * issuer, validity and OIN read from a PEM certificate, whatever whitespace it
 * arrived with, and null for anything that is not one certificate.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service\Auth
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

namespace OCA\Integriq\Tests\Unit\Service\Auth;

use OCA\Integriq\Service\Auth\ClientCertificate;
use OCA\Integriq\Service\Auth\PemCertificateParser;
use OCA\Integriq\Service\Helper\QuietCall;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

/**
 * Parsing PEM certificates.
 */
#[CoversClass(PemCertificateParser::class)]
#[UsesClass(ClientCertificate::class)]
#[UsesClass(QuietCall::class)]
final class PemCertificateParserTest extends TestCase {

	/**
	 * A self-signed certificate valid until 2126, with a repeated OU and a
	 * twenty-digit serialNumber; validity does not matter to the parser.
	 */
	private const MULTI_VALUED = <<<'PEM'
-----BEGIN CERTIFICATE-----
MIICKTCCAc+gAwIBAgIUOPOI3pJ9SChxV96fmfRaLkX14g4wCgYIKoZIzj0EAwIw
aTELMAkGA1UEBhMCTkwxDzANBgNVBAsMBlRlYW0gQTEPMA0GA1UECwwGVGVhbSBC
MRkwFwYDVQQDDBBtdWx0aS5leGFtcGxlLm5sMR0wGwYDVQQFExQxMjM0NTY3ODkw
MTIzNDU2Nzg5MDAgFw0yNjEyMDcxNjM2MDFaGA8yMTI2MTExMzE2MzYwMVowaTEL
MAkGA1UEBhMCTkwxDzANBgNVBAsMBlRlYW0gQTEPMA0GA1UECwwGVGVhbSBCMRkw
FwYDVQQDDBBtdWx0aS5leGFtcGxlLm5sMR0wGwYDVQQFExQxMjM0NTY3ODkwMTIz
NDU2Nzg5MDBZMBMGByqGSM49AgEGCCqGSM49AwEHA0IABMg4hNgyZc/OyLMgkD1i
V2rl5Nga7e62iRxwTTagPc2U+JyVd/zcBDM5seJ3Bk3dzEyh7uE2bElFHSb3FpIU
O/6jUzBRMB0GA1UdDgQWBBR4hBngiUTQQwtYi2CnsEomA/La9jAfBgNVHSMEGDAW
gBR4hBngiUTQQwtYi2CnsEomA/La9jAPBgNVHRMBAf8EBTADAQH/MAoGCCqGSM49
BAMCA0gAMEUCIGJsM8tzpE8PtEIsVDIigEPrzQfhm0/i5wE9bCzCxywtAiEA+fJM
jV+fPhgwqUxVm8y8sf5gA5yDfIqBPWPAq8WBbQ8=
-----END CERTIFICATE-----

PEM;

	/**
	 * A PKIoverheid-style certificate yields its lowercase fingerprint, subject and issuer as OpenSSL names them, validity and OIN.
	 *
	 * @return void
	 */
	public function testAPkioCertificateYieldsItsPinnedFields(): void {
		$pem = ClientCertificateFixtures::pems()['pkio'];
		$parsed = openssl_x509_parse($pem);

		$certificate = (new PemCertificateParser())->parse(pem: $pem);

		$this->assertNotNull($certificate);
		$this->assertSame($pem, $certificate->pem);
		$this->assertSame(strtolower((string) openssl_x509_fingerprint($pem, 'sha256')), $certificate->fingerprint);
		$this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $certificate->fingerprint);
		$this->assertSame($parsed['name'], $certificate->subject);
		$this->assertStringContainsString('/serialNumber=' . ClientCertificateFixtures::OIN, $certificate->subject);
		$this->assertStringStartsWith('/C=NL/CN=Fixture Staat der Nederlanden CA', $certificate->issuer);
		$this->assertSame($parsed['validFrom_time_t'], $certificate->validFrom);
		$this->assertSame($parsed['validTo_time_t'], $certificate->validTo);
		$this->assertSame(ClientCertificateFixtures::OIN, $certificate->oin);
	}//end testAPkioCertificateYieldsItsPinnedFields()

	/**
	 * A subject without a serialNumber carries no OIN.
	 *
	 * @return void
	 */
	public function testASubjectWithoutSerialNumberHasNoOin(): void {
		$certificate = (new PemCertificateParser())->parse(pem: ClientCertificateFixtures::pems()['plain']);

		$this->assertNotNull($certificate);
		$this->assertStringContainsString('/CN=client.example.nl', $certificate->subject);
		$this->assertNull($certificate->oin);
	}//end testASubjectWithoutSerialNumberHasNoOin()

	/**
	 * A repeated name attribute is written once per value, and a twenty-digit serialNumber is the OIN.
	 *
	 * @return void
	 */
	public function testARepeatedAttributeIsWrittenOncePerValue(): void {
		$certificate = (new PemCertificateParser())->parse(pem: self::MULTI_VALUED);

		$this->assertNotNull($certificate);
		$this->assertSame('/C=NL/OU=Team A/OU=Team B/CN=multi.example.nl/serialNumber=12345678901234567890', $certificate->subject);
		$this->assertSame($certificate->subject, $certificate->issuer);
		$this->assertSame('12345678901234567890', $certificate->oin);
		$this->assertSame(1796661361, $certificate->validFrom);
		$this->assertSame(4950261361, $certificate->validTo);
	}//end testARepeatedAttributeIsWrittenOncePerValue()

	/**
	 * A serialNumber that is not twenty digits is no OIN.
	 *
	 * @return void
	 */
	public function testASerialNumberThatIsNotAnOinIsIgnored(): void {
		$config = ['digest_alg' => 'sha256', 'private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1'];
		$key = openssl_pkey_new($config);
		$csr = openssl_csr_new(['countryName' => 'NL', 'commonName' => 'short.example.nl', 'serialNumber' => '1234567890123456789'], $key, $config);
		openssl_x509_export(openssl_csr_sign($csr, null, $key, 1, $config), $pem);

		$certificate = (new PemCertificateParser())->parse(pem: $pem);

		$this->assertNotNull($certificate);
		$this->assertStringContainsString('/serialNumber=1234567890123456789', $certificate->subject);
		$this->assertNull($certificate->oin);
	}//end testASerialNumberThatIsNotAnOinIsIgnored()

	/**
	 * A PEM whose newlines a proxy header turned into spaces, with text around it, is rebuilt to the canonical layout.
	 *
	 * @return void
	 */
	public function testAPemWithItsNewlinesReplacedIsRebuilt(): void {
		$pem = ClientCertificateFixtures::pems()['plain'];
		$mangled = 'prefix ' . str_replace("\n", ' ', $pem) . ' suffix';

		$certificate = (new PemCertificateParser())->parse(pem: $mangled);

		$this->assertNotNull($certificate);
		$this->assertSame($pem, $certificate->pem);
		$this->assertSame(strtolower((string) openssl_x509_fingerprint($pem, 'sha256')), $certificate->fingerprint);
	}//end testAPemWithItsNewlinesReplacedIsRebuilt()

	/**
	 * Anything that is not one PEM certificate is null.
	 *
	 * @return void
	 */
	public function testWhatIsNotACertificateIsNull(): void {
		$parser = new PemCertificateParser();

		$this->assertNull($parser->parse(pem: ''), 'empty');
		$this->assertNull($parser->parse(pem: 'MIICKTCCAc+gAwIBAgIU'), 'no armour');
		$this->assertNull($parser->parse(pem: "-----BEGIN CERTIFICATE-----\n \n-----END CERTIFICATE-----"), 'empty body');
		$this->assertNull($parser->parse(pem: "-----BEGIN CERTIFICATE-----\n!!!!\n-----END CERTIFICATE-----"), 'not base64');
		$this->assertNull($parser->parse(pem: "-----BEGIN CERTIFICATE-----\naGVsbG8gd29ybGQ=\n-----END CERTIFICATE-----"), 'base64, not a certificate');
	}//end testWhatIsNotACertificateIsNull()
}//end class
