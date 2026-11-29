<?php

/**
 * Integriq expired-certificate test fixture.
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Support;

use phpseclib3\Crypt\PublicKeyLoader;
use phpseclib3\Crypt\RSA;
use phpseclib3\File\X509;
use RuntimeException;

/**
 * Signs a certificate whose validity window lies wholly in the past.
 *
 * PHP 8.4's openssl_csr_sign() refuses a negative day count, which is how
 * the tests used to make an expired certificate; phpseclib sets the window
 * directly, so the fixture works on every PHP version the app supports.
 */
final class ExpiredCertificate {

	/**
	 * A PEM certificate for the subject key, expired yesterday.
	 *
	 * @param string      $commonName    The subject's common name.
	 * @param string      $subjectKeyPem The subject's private key (its public half is certified).
	 * @param string      $issuerKeyPem  The issuer's private key; the subject key for a self-signed certificate.
	 * @param string|null $issuerCertPem The issuer's certificate, or null for a self-signed certificate.
	 *
	 * @return string The PEM certificate.
	 */
	public static function pem(string $commonName, string $subjectKeyPem, string $issuerKeyPem, ?string $issuerCertPem = null): string {
		$subjectKey = PublicKeyLoader::load($subjectKeyPem);
		$issuerKey = PublicKeyLoader::load($issuerKeyPem);
		if ($issuerKey instanceof RSA) {
			$issuerKey = $issuerKey->withPadding(RSA::SIGNATURE_PKCS1);
		}

		$subject = new X509();
		$subject->setDN(['id-at-commonName' => $commonName]);
		$subject->setPublicKey($subjectKey->getPublicKey());

		$issuer = new X509();
		if ($issuerCertPem === null) {
			$issuer->setDN(['id-at-commonName' => $commonName]);
		} else {
			$issuer->loadX509($issuerCertPem);
		}

		$issuer->setPrivateKey($issuerKey);

		$certificate = new X509();
		$certificate->setStartDate('-2 days');
		$certificate->setEndDate('-1 day');
		$certificate->setSerialNumber((string)random_int(1000, 999999), 10);

		$signed = $certificate->sign($issuer, $subject, 'sha256WithRSAEncryption');
		if ($signed === false) {
			throw new RuntimeException('The expired test certificate could not be signed.');
		}

		return $certificate->saveX509($signed);
	}//end pem()
}//end class
