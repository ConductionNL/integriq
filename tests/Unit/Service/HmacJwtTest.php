<?php

/**
 * The compact HMAC JWS signer for outbound credentials.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @link https://conduction.nl
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service;

use OCA\Integriq\Service\HmacJwt;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Exception\BadRequestException;

/**
 * Tests for HmacJwt.
 */
#[CoversClass(HmacJwt::class)]
class HmacJwtTest extends TestCase {

	/**
	 * Decode one base64url part.
	 *
	 * @param string $part The encoded part.
	 *
	 * @return string
	 */
	private static function decode(string $part): string {
		return (string) base64_decode(strtr($part, '-_', '+/'), true);
	}//end decode()

	/**
	 * Only the three HMAC algorithms are handled.
	 *
	 * @return void
	 */
	public function testHandlesOnlyHmacAlgorithms(): void {
		$this->assertTrue(HmacJwt::handles(algorithm: 'HS256'));
		$this->assertTrue(HmacJwt::handles(algorithm: 'HS384'));
		$this->assertTrue(HmacJwt::handles(algorithm: 'HS512'));
		$this->assertFalse(HmacJwt::handles(algorithm: 'RS256'));
		$this->assertFalse(HmacJwt::handles(algorithm: 'hs256'));
	}//end testHandlesOnlyHmacAlgorithms()

	/**
	 * The algorithms with their hash.
	 *
	 * @return array<string, array{string, string}>
	 */
	public static function algorithms(): array {
		return [
			'HS256' => ['HS256', 'sha256'],
			'HS384' => ['HS384', 'sha384'],
			'HS512' => ['HS512', 'sha512'],
		];
	}//end algorithms()

	/**
	 * A token signs header and payload with the raw (even short) secret, unpadded base64url.
	 *
	 * @param string $algorithm The JWT algorithm.
	 * @param string $hash      The matching hash.
	 *
	 * @return void
	 */
	#[DataProvider('algorithms')]
	public function testSignsWithTheRawSecret(string $algorithm, string $hash): void {
		$token = HmacJwt::sign(payload: ['iss' => 'a/b', 'n' => 'é'], secret: 'short', algorithm: $algorithm);

		$parts = explode('.', $token);
		$this->assertCount(3, $parts);
		$this->assertSame(expected: '{"alg":"' . $algorithm . '","typ":"JWT"}', actual: self::decode(part: $parts[0]));
		$this->assertSame(expected: ['iss' => 'a/b', 'n' => 'é'], actual: json_decode(self::decode(part: $parts[1]), true));
		$this->assertSame(
			expected: hash_hmac($hash, $parts[0] . '.' . $parts[1], 'short', true),
			actual: self::decode(part: $parts[2])
		);
		$this->assertDoesNotMatchRegularExpression('/[=+\/]/', $token);
	}//end testSignsWithTheRawSecret()

	/**
	 * A thumbprint is carried in the header, unescaped.
	 *
	 * @return void
	 */
	public function testThumbprintGoesInTheHeader(): void {
		$token  = HmacJwt::sign(payload: [], secret: 's', algorithm: 'HS256', x5t: 'ab/cd');
		$header = self::decode(part: explode('.', $token)[0]);

		$this->assertSame(expected: '{"alg":"HS256","typ":"JWT","x5t":"ab/cd"}', actual: $header);
	}//end testThumbprintGoesInTheHeader()

	/**
	 * An empty secret is refused.
	 *
	 * @return void
	 */
	public function testEmptySecretIsRefused(): void {
		$this->expectException(BadRequestException::class);
		$this->expectExceptionMessage('No JWK key could be formed with given data');
		HmacJwt::sign(payload: [], secret: '', algorithm: 'HS256');
	}//end testEmptySecretIsRefused()

	/**
	 * A non-HMAC algorithm is refused.
	 *
	 * @return void
	 */
	public function testNonHmacAlgorithmIsRefused(): void {
		$this->expectException(BadRequestException::class);
		HmacJwt::sign(payload: [], secret: 'secret', algorithm: 'RS256');
	}//end testNonHmacAlgorithmIsRefused()
}//end class
