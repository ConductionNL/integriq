<?php

/**
 * Unit tests for PeerCertificateReader.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service;

use OCA\Integriq\Service\PeerCertificateReader;
use OpenSSLCertificate;
use PHPUnit\Framework\TestCase;

/**
 * Tests for reading a host's certificate end date.
 */
class PeerCertificateReaderTest extends TestCase {

	/**
	 * The end date of a certificate is read in UTC.
	 *
	 * @return void
	 */
	public function testEndOfReadsTheNotAfterOfACertificate(): void {
		$certificate = $this->selfSigned(days: 30);

		$end = PeerCertificateReader::endOf(certificate: $certificate);

		$this->assertNotNull($end);
		$this->assertSame('+00:00', $end->format('P'));
		$expected = openssl_x509_parse($certificate)['validTo_time_t'];
		$this->assertSame($expected, $end->getTimestamp());

	}//end testEndOfReadsTheNotAfterOfACertificate()

	/**
	 * Text that is no certificate has no end date.
	 *
	 * @return void
	 */
	public function testEndOfAnswersNullForSomethingThatIsNoCertificate(): void {
		$this->assertNull(PeerCertificateReader::endOf(certificate: 'not a certificate'));

	}//end testEndOfAnswersNullForSomethingThatIsNoCertificate()

	/**
	 * The handshake goes to the location's host and port, 443 when the URL names none.
	 *
	 * @return void
	 */
	public function testNotAfterConnectsToTheLocationsHostAndPort(): void {
		$certificate = $this->selfSigned(days: 10);
		$reader = new class($certificate) extends PeerCertificateReader {
			/**
			 * The host and port of every handshake.
			 *
			 * @var array<int, string>
			 */
			public array $handshakes = [];

			/**
			 * Constructor.
			 *
			 * @param OpenSSLCertificate $certificate What every handshake presents.
			 */
			public function __construct(private readonly OpenSSLCertificate $certificate) {
			}

			/**
			 * Record the handshake instead of making it.
			 *
			 * @param string $host           The host.
			 * @param int    $port           The port.
			 * @param float  $timeoutSeconds The timeout.
			 *
			 * @return OpenSSLCertificate|null The certificate.
			 */
			protected function fetchPeerCertificate(string $host, int $port, float $timeoutSeconds): ?OpenSSLCertificate {
				$this->handshakes[] = $host . ':' . $port;
				return $this->certificate;
			}
		};

		$this->assertNotNull($reader->notAfter(location: 'https://cloud.example.nl/index.php'));
		$this->assertNotNull($reader->notAfter(location: 'https://cloud.example.nl:8443'));
		$this->assertSame(['cloud.example.nl:443', 'cloud.example.nl:8443'], $reader->handshakes);

	}//end testNotAfterConnectsToTheLocationsHostAndPort()

	/**
	 * A location that is not https is not read at all.
	 *
	 * @return void
	 */
	public function testNotAfterIgnoresALocationThatIsNotHttps(): void {
		$reader = new class extends PeerCertificateReader {
			/**
			 * Fail when a handshake is attempted.
			 *
			 * @param string $host           The host.
			 * @param int    $port           The port.
			 * @param float  $timeoutSeconds The timeout.
			 *
			 * @return OpenSSLCertificate|null Never returns.
			 */
			protected function fetchPeerCertificate(string $host, int $port, float $timeoutSeconds): ?OpenSSLCertificate {
				throw new \LogicException('No handshake expected for ' . $host);
			}
		};

		$this->assertNull($reader->notAfter(location: 'http://cloud.example.nl'));
		$this->assertNull($reader->notAfter(location: 'not a url'));

	}//end testNotAfterIgnoresALocationThatIsNotHttps()

	/**
	 * A failed handshake reads as no end date, not as an error.
	 *
	 * @return void
	 */
	public function testNotAfterAnswersNullWhenTheHandshakeFails(): void {
		$reader = new PeerCertificateReader();

		$this->assertNull($reader->notAfter(location: 'https://127.0.0.1:1', timeoutSeconds: 0.5));

	}//end testNotAfterAnswersNullWhenTheHandshakeFails()

	/**
	 * A self-signed certificate valid for the given number of days.
	 *
	 * @param int $days How long it is valid.
	 *
	 * @return OpenSSLCertificate The certificate.
	 */
	private function selfSigned(int $days): OpenSSLCertificate {
		$key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
		$csr = openssl_csr_new(['commonName' => 'cloud.example.nl'], $key);
		$certificate = openssl_csr_sign($csr, null, $key, $days);
		$this->assertInstanceOf(OpenSSLCertificate::class, $certificate);

		return $certificate;
	}//end selfSigned()
}//end class
