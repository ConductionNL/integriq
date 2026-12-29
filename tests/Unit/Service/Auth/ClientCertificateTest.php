<?php

/**
 * Unit tests for ClientCertificate: the value object keeps what it was given
 * and is valid only inside its validity window, both ends inclusive.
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
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(\OCA\Integriq\Service\Auth\ClientCertificate::class)]
final class ClientCertificateTest extends TestCase {

	/**
	 * A certificate valid from 1000 to 2000.
	 *
	 * @return ClientCertificate
	 */
	private function certificate(): ClientCertificate {
		return new ClientCertificate(
			pem: 'PEM',
			fingerprint: 'ab12',
			subject: 'CN=client',
			issuer: 'CN=issuer',
			validFrom: 1000,
			validTo: 2000,
			oin: '00000001234567890000'
		);
	}//end certificate()

	/**
	 * The constructor keeps every field as given; the OIN defaults to null.
	 *
	 * @return void
	 */
	public function testTheFieldsAreKept(): void {
		$certificate = $this->certificate();

		$this->assertSame('PEM', $certificate->pem);
		$this->assertSame('ab12', $certificate->fingerprint);
		$this->assertSame('CN=client', $certificate->subject);
		$this->assertSame('CN=issuer', $certificate->issuer);
		$this->assertSame(1000, $certificate->validFrom);
		$this->assertSame(2000, $certificate->validTo);
		$this->assertSame('00000001234567890000', $certificate->oin);
		$this->assertNull((new ClientCertificate('p', 'f', 's', 'i', 1, 2))->oin);
	}//end testTheFieldsAreKept()

	/**
	 * Valid inside the window and on both boundaries, invalid one second outside.
	 *
	 * @return void
	 */
	public function testValidityWindowIsInclusive(): void {
		$certificate = $this->certificate();

		$this->assertFalse($certificate->isValidAt(now: 999));
		$this->assertTrue($certificate->isValidAt(now: 1000));
		$this->assertTrue($certificate->isValidAt(now: 1500));
		$this->assertTrue($certificate->isValidAt(now: 2000));
		$this->assertFalse($certificate->isValidAt(now: 2001));
	}//end testValidityWindowIsInclusive()
}//end class
