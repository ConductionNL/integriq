<?php

/**
 * Integriq PeerCertificateReader.
 *
 * Reads the end date of the TLS certificate a host presents.
 *
 * @category Service
 * @package  OCA\Integriq\Service
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git_id>
 *
 * @link https://www.Integriq.nl
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @spec openspec/changes/environment-status-sources/specs/environment-status-sources/spec.md#requirement-req-ess-001-a-probe-reports-a-down-source-as-data-with-latency-and-certificate-end
 */

declare(strict_types=1);

namespace OCA\Integriq\Service;

use DateTimeImmutable;
use DateTimeZone;
use OpenSSLCertificate;

/**
 * Reads the `notAfter` of the certificate an https host presents.
 *
 * The handshake does not verify the chain, on purpose: an expired or
 * self-signed certificate is exactly the one whose end date a probe must
 * still report. Nothing is sent over the connection; it is closed right
 * after the handshake. Only https locations are read, and only the host and
 * port of the location the caller passes, which is a source's own base URL.
 *
 * @spec openspec/changes/environment-status-sources/specs/environment-status-sources/spec.md#requirement-req-ess-001-a-probe-reports-a-down-source-as-data-with-latency-and-certificate-end
 */
class PeerCertificateReader {

	/**
	 * The port an https URL without one uses.
	 *
	 * @var int
	 */
	private const HTTPS_PORT = 443;

	/**
	 * The end date of the certificate the location's host presents.
	 *
	 * @param string $location       An https URL; only its host and port are used.
	 * @param float  $timeoutSeconds How long the handshake may take.
	 *
	 * @return DateTimeImmutable|null The end date in UTC, or null when the location is not https or no certificate could be read.
	 *
	 * @spec openspec/changes/environment-status-sources/specs/environment-status-sources/spec.md#requirement-req-ess-001-a-probe-reports-a-down-source-as-data-with-latency-and-certificate-end
	 */
	public function notAfter(string $location, float $timeoutSeconds=5.0): ?DateTimeImmutable {
		$parts = parse_url($location);
		if (is_array($parts) === false
			|| strtolower((string)($parts['scheme'] ?? '')) !== 'https'
			|| trim((string)($parts['host'] ?? '')) === ''
		) {
			return null;
		}

		$certificate = $this->fetchPeerCertificate(
			host: (string)$parts['host'],
			port: (int)($parts['port'] ?? self::HTTPS_PORT),
			timeoutSeconds: $timeoutSeconds
		);
		if ($certificate === null) {
			return null;
		}

		return self::endOf(certificate: $certificate);

	}//end notAfter()

	/**
	 * The end date of a certificate.
	 *
	 * @param OpenSSLCertificate|string $certificate A certificate, or its PEM.
	 *
	 * @return DateTimeImmutable|null The end date in UTC, or null when it does not parse.
	 *
	 * @spec openspec/changes/environment-status-sources/specs/environment-status-sources/spec.md#requirement-req-ess-001-a-probe-reports-a-down-source-as-data-with-latency-and-certificate-end
	 */
	public static function endOf(OpenSSLCertificate|string $certificate): ?DateTimeImmutable {
		$parsed = openssl_x509_parse($certificate);
		if (is_array($parsed) === false || is_int($parsed['validTo_time_t'] ?? null) === false) {
			return null;
		}

		return (new DateTimeImmutable('@' . $parsed['validTo_time_t']))->setTimezone(new DateTimeZone('UTC'));

	}//end endOf()

	/**
	 * Open a TLS connection to the host and take the certificate it presents.
	 *
	 * @param string $host           The host name, also sent as SNI.
	 * @param int    $port           The port.
	 * @param float  $timeoutSeconds How long the handshake may take.
	 *
	 * @return OpenSSLCertificate|null The certificate, or null when the handshake failed.
	 *
	 * @spec openspec/changes/environment-status-sources/specs/environment-status-sources/spec.md#requirement-req-ess-001-a-probe-reports-a-down-source-as-data-with-latency-and-certificate-end
	 */
	protected function fetchPeerCertificate(string $host, int $port, float $timeoutSeconds): ?OpenSSLCertificate {
		$context = stream_context_create(
			[
				'ssl' => [
					'capture_peer_cert' => true,
					'verify_peer' => false,
					'verify_peer_name' => false,
					'SNI_enabled' => true,
					'peer_name' => $host,
				],
			]
		);

		$errorNumber = 0;
		$errorMessage = '';
		set_error_handler(static fn (): bool => true);
		try {
			$client = stream_socket_client(
				'ssl://' . $host . ':' . $port,
				$errorNumber,
				$errorMessage,
				$timeoutSeconds,
				STREAM_CLIENT_CONNECT,
				$context
			);
		} finally {
			restore_error_handler();
		}

		if ($client === false) {
			return null;
		}

		$params = stream_context_get_params($client);
		fclose($client);

		$certificate = ($params['options']['ssl']['peer_certificate'] ?? null);
		if (($certificate instanceof OpenSSLCertificate) === false) {
			return null;
		}

		return $certificate;

	}//end fetchPeerCertificate()
}//end class
