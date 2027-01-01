<?php

/**
 * How PemKeyFile turns a PEM private key into a signing JWK and leaves no key file behind.
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service;

use OCA\Integriq\Service\PemKeyFile;
use OCA\Integriq\Service\PemKeyFileRequest;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Throwable;

/**
 * @spec openspec/specs/authentication-twig/spec.md
 */
#[CoversClass(PemKeyFile::class)]
final class PemKeyFileTest extends TestCase {

	/**
	 * A freshly generated RSA private key, PEM-encoded.
	 *
	 * @var string
	 */
	private static string $pem = '';

	/**
	 * Generate one RSA key for the whole class.
	 *
	 * @return void
	 */
	public static function setUpBeforeClass(): void {
		$key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
		self::assertNotFalse($key);
		openssl_pkey_export($key, $pem);
		self::$pem = $pem;
	}//end setUpBeforeClass()

	/**
	 * A prefix no other test uses, so the temp directory can be searched for leftovers.
	 *
	 * @return string
	 */
	private function uniquePrefix(): string {
		return 'iq-pem-test-'.bin2hex(random_bytes(4)).'-';
	}//end uniquePrefix()

	/**
	 * The files in the temp directory that start with the prefix.
	 *
	 * @param string $prefix The temp-file prefix.
	 *
	 * @return array<int, string>
	 */
	private function leftovers(string $prefix): array {
		return glob(sys_get_temp_dir().DIRECTORY_SEPARATOR.$prefix.'*') ?: [];
	}//end leftovers()

	/**
	 * The key becomes a private RSA JWK carrying the kid, the algorithm and use `sig`, and the key file is removed.
	 *
	 * @return void
	 */
	public function testTheKeyBecomesASigningJwkWithItsKidAndAlgorithm(): void {
		$prefix = $this->uniquePrefix();

		$jwk = PemKeyFile::jwk(request: new PemKeyFileRequest(prefix: $prefix, pem: self::$pem, kid: 'key-1', algorithm: 'RS256'));

		self::assertNotNull($jwk);
		self::assertSame(expected: 'RSA', actual: $jwk->get('kty'));
		self::assertSame(expected: 'key-1', actual: $jwk->get('kid'));
		self::assertSame(expected: 'RS256', actual: $jwk->get('alg'));
		self::assertSame(expected: 'sig', actual: $jwk->get('use'));
		self::assertTrue(condition: $jwk->has('d'), message: 'the private part is kept, so the key can sign');
		self::assertSame(expected: [], actual: $this->leftovers(prefix: $prefix), message: 'no key file is left on disk');
	}//end testTheKeyBecomesASigningJwkWithItsKidAndAlgorithm()

	/**
	 * Without a kid or an algorithm the JWK carries neither, but is still marked for signing.
	 *
	 * @return void
	 */
	public function testWithoutKidOrAlgorithmOnlyUseIsSet(): void {
		$jwk = PemKeyFile::jwk(request: new PemKeyFileRequest(prefix: $this->uniquePrefix(), pem: self::$pem));

		self::assertNotNull($jwk);
		self::assertFalse(condition: $jwk->has('kid'));
		self::assertFalse(condition: $jwk->has('alg'));
		self::assertSame(expected: 'sig', actual: $jwk->get('use'));
	}//end testWithoutKidOrAlgorithmOnlyUseIsSet()

	/**
	 * A PEM that is not a key is refused, and its file is still removed.
	 *
	 * @return void
	 */
	public function testAMalformedPemIsRefusedAndLeavesNoFile(): void {
		$prefix = $this->uniquePrefix();
		$refused = false;

		try {
			PemKeyFile::jwk(request: new PemKeyFileRequest(prefix: $prefix, pem: "-----BEGIN PRIVATE KEY-----\nnot a key\n-----END PRIVATE KEY-----\n"));
		} catch (Throwable) {
			$refused = true;
		}

		self::assertTrue(condition: $refused, message: 'a malformed PEM must not become a key');
		self::assertSame(expected: [], actual: $this->leftovers(prefix: $prefix), message: 'the file is removed even when the read fails');
	}//end testAMalformedPemIsRefusedAndLeavesNoFile()
}//end class
