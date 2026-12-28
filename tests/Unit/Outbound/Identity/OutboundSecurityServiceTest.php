<?php

/**
 * Unit tests for OutboundSecurityService's working S/MIME path: signing with a
 * real (throwaway, self-signed) key pair, encrypting to a recipient key looked
 * up in OpenRegister, verifying a signed message, and how a recipient key is
 * chosen from the lookup.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Outbound\Identity
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Outbound\Identity;

use OCA\Integriq\Outbound\Identity\OutboundSecurityService;
use OCA\Integriq\Outbound\Identity\SenderIdentityService;
use OCA\Integriq\Outbound\MessageRecorder;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Service\ObjectService as ORObjectService;
use OCP\ICertificateManager;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use OCA\Integriq\Tests\Support\FunctionShadow;

/**
 * Tests for signing, encryption, verification and recipient-key lookup.
 */
#[CoversClass(\OCA\Integriq\Outbound\Identity\OutboundSecurityService::class)]
class OutboundSecurityServiceTest extends TestCase {

	/**
	 * PEM certificate of the throwaway key pair.
	 *
	 * @var string
	 */
	private static string $certificate = '';

	/**
	 * PEM private key of the throwaway key pair.
	 *
	 * @var string
	 */
	private static string $privateKey = '';

	/**
	 * OpenRegister object service mock.
	 *
	 * @var ORObjectService&MockObject
	 */
	private ORObjectService&MockObject $objectService;

	/**
	 * Create one self-signed key pair for the whole class.
	 *
	 * @return void
	 */
	public static function setUpBeforeClass(): void {
		$key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
		$csr = openssl_csr_new(['commonName' => 'sender.test', 'emailAddress' => 'sender@sender.test'], $key);
		$x509 = openssl_csr_sign($csr, null, $key, 1);
		openssl_x509_export($x509, self::$certificate);
		openssl_pkey_export($key, self::$privateKey);

	}//end setUpBeforeClass()

	/**
	 * Fresh mocks per test.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();
		$this->objectService = $this->createMock(ORObjectService::class);

	}//end setUp()

	/**
	 * Build the service with an identity service handing out the given key.
	 *
	 * @param string|null $key The private key to report as available.
	 *
	 * @return OutboundSecurityService The service.
	 */
	private function service(?string $key = null, ?string $caBundle = null): OutboundSecurityService {
		$identities = $this->createMock(SenderIdentityService::class);
		$identities->method('signingMaterial')->willReturn(
			['key' => ($key ?? self::$privateKey), 'state' => SenderIdentityService::SIGNING_KEY_AVAILABLE]
		);

		$certificates = null;
		if ($caBundle !== null) {
			$file = (string)tempnam(sys_get_temp_dir(), 'ca');
			file_put_contents($file, $caBundle);
			$certificates = $this->createMock(originalClassName: ICertificateManager::class);
			$certificates->method('getAbsoluteBundlePath')->willReturn($file);
		}

		return new OutboundSecurityService(objectService: $this->objectService, identities: $identities, certificateManager: $certificates);

	}//end service()

	/**
	 * A recipient_key row as OpenRegister returns it.
	 *
	 * @param array<string,mixed> $object The row's object data.
	 *
	 * @return ObjectEntity The entity.
	 */
	private function keyRow(array $object): ObjectEntity {
		$entity = new ObjectEntity();
		$entity->setObject($object);

		return $entity;

	}//end keyRow()

	/**
	 * Protect a message for dana@example.org with the signing identity.
	 *
	 * @param OutboundSecurityService $service The service.
	 *
	 * @return array{signed:bool,encrypted:bool,payload:string,detail:string} The outcome.
	 */
	private function protect(OutboundSecurityService $service): array {
		return $service->protect(
			identity: ['signOutgoing' => true, 'smimeCertificate' => self::$certificate],
			identityId: 'identity-1',
			recipient: 'dana@example.org',
			message: "Subject: hello\r\n\r\nA message body."
		);

	}//end protect()

	/**
	 * Without a recipient key the message is signed but not encrypted, and the
	 * signature verifies against the sender certificate.
	 *
	 * @return void
	 */
	public function testSignsWithoutEncryptingWhenNoRecipientKeyIsKnown(): void {
		$this->objectService->method('findAll')->willReturn(['results' => []]);
		$service = $this->service();

		$result = $this->protect(service: $service);

		$this->assertTrue($result['signed']);
		$this->assertFalse($result['encrypted']);
		$this->assertSame('Signed, not encrypted: no public key is known for this recipient.', $result['detail']);
		$this->assertStringContainsString('application/x-pkcs7-signature', $result['payload']);
		$this->assertStringContainsString('A message body.', $result['payload']);

		$this->assertSame(
			['verified' => false, 'detail' => 'No CA bundle is available, so no signature can be verified.'],
			$service->verify(message: $result['payload'])
		);

	}//end testSignsWithoutEncryptingWhenNoRecipientKeyIsKnown()

	/**
	 * A signature verifies only when the signer chains to a trusted CA: the same
	 * self-signed sender verifies with its certificate in the bundle, and does
	 * not with any other bundle (integriq#2107).
	 *
	 * @return void
	 */
	public function testASignatureVerifiesOnlyAgainstATrustedCa(): void {
		$this->objectService->method('findAll')->willReturn(['results' => []]);
		$signed = $this->protect(service: $this->service())['payload'];

		$this->assertSame(
			expected: ['verified' => true, 'detail' => 'Signature verified: the sender certificate chains to a trusted CA.'],
			actual: $this->service(caBundle: self::$certificate)->verify(message: $signed)
		);

		$otherKey = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
		$otherCsr = openssl_csr_new(['commonName' => 'other-ca.test'], $otherKey);
		openssl_x509_export(openssl_csr_sign($otherCsr, null, $otherKey, 1), $otherCa);

		$this->assertSame(
			expected: ['verified' => false, 'detail' => 'The signature did not verify against a trusted CA.'],
			actual: $this->service(caBundle: $otherCa)->verify(message: $signed)
		);

	}//end testASignatureVerifiesOnlyAgainstATrustedCa()

	/**
	 * With a usable recipient key the signed message is encrypted too.
	 *
	 * @return void
	 */
	public function testSignsAndEncryptsWithAUsableRecipientKey(): void {
		$this->objectService->method('findAll')->willReturn(
			['results' => [$this->keyRow(['address' => 'dana@example.org', 'publicKey' => self::$certificate])]]
		);

		$result = $this->protect(service: $this->service());

		$this->assertTrue($result['signed']);
		$this->assertTrue($result['encrypted']);
		$this->assertSame('Signed and encrypted.', $result['detail']);
		$this->assertStringContainsString('application/x-pkcs7-mime', $result['payload']);
		$this->assertStringNotContainsString('A message body.', $result['payload']);

	}//end testSignsAndEncryptsWithAUsableRecipientKey()

	/**
	 * An unusable recipient key leaves the message signed only.
	 *
	 * @return void
	 */
	public function testAnUnusableRecipientKeyLeavesTheMessageSignedOnly(): void {
		$this->objectService->method('findAll')->willReturn(
			['results' => [$this->keyRow(['address' => 'dana@example.org', 'publicKey' => 'not a certificate'])]]
		);

		$result = $this->protect(service: $this->service());

		$this->assertTrue($result['signed']);
		$this->assertFalse($result['encrypted']);
		$this->assertSame('Signed, not encrypted: the recipient key could not be used.', $result['detail']);
		$this->assertStringContainsString('application/x-pkcs7-signature', $result['payload']);

	}//end testAnUnusableRecipientKeyLeavesTheMessageSignedOnly()

	/**
	 * A private key that cannot sign returns the original message, unsigned,
	 * and never looks up a recipient key.
	 *
	 * @return void
	 */
	public function testAKeyThatCannotSignSendsTheMessageUnsigned(): void {
		$this->objectService->expects($this->never())->method('findAll');

		$result = $this->protect(service: $this->service(key: 'not a private key'));

		$this->assertSame(
			[
				'signed'    => false,
				'encrypted' => false,
				'payload'   => "Subject: hello\r\n\r\nA message body.",
				'detail'    => 'Signing failed; the message was not sent signed.',
			],
			$result
		);

	}//end testAKeyThatCannotSignSendsTheMessageUnsigned()

	/**
	 * Under an error handler that turns warnings into exceptions (as a host may
	 * install), a key that cannot sign still falls back to the unsigned message
	 * instead of letting the exception escape.
	 *
	 * @return void
	 */
	public function testASigningWarningRaisedAsAnExceptionStillFallsBackToUnsigned(): void {
		$this->objectService->expects($this->never())->method('findAll');
		$raised = [];
		set_error_handler(
			static function (int $severity, string $message) use (&$raised): bool {
				$raised[] = $message;
				throw new \ErrorException($message, 0, $severity);
			}
		);

		try {
			$result = $this->protect(service: $this->service(key: 'not a private key'));
		} finally {
			restore_error_handler();
		}

		$this->assertNotSame([], $raised, 'the handler must have turned the OpenSSL warning into an exception');
		$this->assertFalse($result['signed']);
		$this->assertSame("Subject: hello\r\n\r\nA message body.", $result['payload']);
		$this->assertSame('Signing failed; the message was not sent signed.', $result['detail']);

	}//end testASigningWarningRaisedAsAnExceptionStillFallsBackToUnsigned()

	/**
	 * A tampered or unsigned message does not verify.
	 *
	 * @return void
	 */
	public function testATamperedOrUnsignedMessageDoesNotVerify(): void {
		$this->objectService->method('findAll')->willReturn(['results' => []]);
		$service = $this->service(caBundle: self::$certificate);
		$signed  = $this->protect(service: $service)['payload'];

		$tampered = str_replace('A message body.', 'A forged body!!', $signed);

		$this->assertSame(
			['verified' => false, 'detail' => 'The signature did not verify against a trusted CA.'],
			$service->verify(message: $tampered)
		);
		$this->assertSame(
			['verified' => false, 'detail' => 'The signature did not verify against a trusted CA.'],
			$service->verify(message: "Subject: plain\r\n\r\nNot signed.")
		);

	}//end testATamperedOrUnsignedMessageDoesNotVerify()

	/**
	 * The lookup filters on the integriq register, the key schema and the
	 * normalised address, and returns the trimmed key of the first matching row.
	 *
	 * @return void
	 */
	public function testRecipientKeyQueriesTheNormalisedAddressAndSkipsUnusableRows(): void {
		$this->objectService->expects($this->once())
			->method('findAll')
			->with(
				[
					'filters' => [
						'register' => MessageRecorder::REGISTER,
						'schema'   => 'recipient_key',
						'address'  => 'dana@example.org',
					],
				]
			)
			->willReturn(
				[
					'results' => [
						['address' => 'dana@example.org', 'publicKey' => 'array, not an entity'],
						$this->keyRow(['address' => 'someone@else.org', 'publicKey' => 'KEY-OTHER']),
						$this->keyRow(['address' => 'Dana@Example.org', 'publicKey' => '   ']),
						$this->keyRow(['address' => 'DANA@example.org', 'publicKey' => "  KEY-DANA \n"]),
						$this->keyRow(['address' => 'dana@example.org', 'publicKey' => 'KEY-LATER']),
					],
				]
			);

		$this->assertSame('KEY-DANA', $this->service()->recipientKey(recipient: '  Dana@Example.ORG '));

	}//end testRecipientKeyQueriesTheNormalisedAddressAndSkipsUnusableRows()

	/**
	 * A plain list without a results wrapper is read as the rows themselves.
	 *
	 * @return void
	 */
	public function testRecipientKeyReadsAnUnwrappedList(): void {
		$this->objectService->method('findAll')->willReturn(
			[$this->keyRow(['address' => 'dana@example.org', 'publicKey' => 'KEY-DANA'])]
		);

		$this->assertSame('KEY-DANA', $this->service()->recipientKey(recipient: 'dana@example.org'));

	}//end testRecipientKeyReadsAnUnwrappedList()

	/**
	 * Non-array results and rows without a usable key give no key.
	 *
	 * @return void
	 */
	public function testRecipientKeyIsNullWhenNothingUsableIsFound(): void {
		$this->objectService->method('findAll')->willReturnOnConsecutiveCalls(
			['results' => 'not a list'],
			['results' => [$this->keyRow(['address' => 'dana@example.org'])]]
		);
		$service = $this->service();

		$this->assertNull($service->recipientKey(recipient: 'dana@example.org'));
		$this->assertNull($service->recipientKey(recipient: 'dana@example.org'));

	}//end testRecipientKeyIsNullWhenNothingUsableIsFound()
	/**
	 * A certificate manager that throws, or names an empty or unreadable bundle,
	 * leaves nothing to verify against.
	 *
	 * @return void
	 */
	public function testAnUnusableCaBundleVerifiesNothing(): void {
		$identities = $this->createMock(SenderIdentityService::class);
		$expected = ['verified' => false, 'detail' => 'No CA bundle is available, so no signature can be verified.'];

		$throwing = $this->createMock(originalClassName: ICertificateManager::class);
		$throwing->method('getAbsoluteBundlePath')->willThrowException(new \RuntimeException('no bundle'));
		$empty = $this->createMock(originalClassName: ICertificateManager::class);
		$empty->method('getAbsoluteBundlePath')->willReturn('');
		$missing = $this->createMock(originalClassName: ICertificateManager::class);
		$missing->method('getAbsoluteBundlePath')->willReturn(sys_get_temp_dir() . '/no-such-bundle-' . uniqid() . '.crt');

		foreach ([$throwing, $empty, $missing] as $manager) {
			$service = new OutboundSecurityService(objectService: $this->objectService, identities: $identities, certificateManager: $manager);
			$this->assertSame($expected, $service->verify(message: "Subject: x\r\n\r\nbody"));
		}

	}//end testAnUnusableCaBundleVerifiesNothing()

	protected function tearDown(): void {
		FunctionShadow::reset();
		parent::tearDown();
	}//end tearDown()

	/**
	 * Make function_exists() deny one OpenSSL function.
	 *
	 * @param string $function The function the host lacks.
	 *
	 * @return void
	 */
	private function hostLacks(string $function): void {
		FunctionShadow::override(
			'function_exists',
			static fn (array $args, callable $real): bool => $args[0] === $function ? false : $real(...$args)
		);
	}//end hostLacks()

	/**
	 * A host without openssl_pkcs7_verify says it cannot verify, even with a CA bundle.
	 *
	 * @return void
	 */
	public function testAHostWithoutPkcs7VerifyCannotVerify(): void {
		$this->objectService->method('findAll')->willReturn(['results' => []]);
		$signed = $this->protect(service: $this->service())['payload'];
		$this->hostLacks('openssl_pkcs7_verify');

		$this->assertSame(
			['verified' => false, 'detail' => 'This host cannot verify S/MIME signatures.'],
			$this->service(caBundle: self::$certificate)->verify(message: $signed)
		);
	}//end testAHostWithoutPkcs7VerifyCannotVerify()

	/**
	 * A host without openssl_pkcs7_sign sends the message unsigned.
	 *
	 * @return void
	 */
	public function testAHostWithoutPkcs7SignSendsTheMessageUnsigned(): void {
		$this->objectService->expects($this->never())->method('findAll');
		$this->hostLacks('openssl_pkcs7_sign');

		$result = $this->protect(service: $this->service());

		$this->assertFalse($result['signed']);
		$this->assertFalse($result['encrypted']);
		$this->assertSame('Signing failed; the message was not sent signed.', $result['detail']);
	}//end testAHostWithoutPkcs7SignSendsTheMessageUnsigned()

	/**
	 * A host without openssl_pkcs7_encrypt sends the message signed only, even with a usable recipient key.
	 *
	 * @return void
	 */
	public function testAHostWithoutPkcs7EncryptSendsTheMessageSignedOnly(): void {
		$this->objectService->method('findAll')->willReturn(
			['results' => [$this->keyRow(['address' => 'dana@example.org', 'publicKey' => self::$certificate])]]
		);
		$this->hostLacks('openssl_pkcs7_encrypt');

		$result = $this->protect(service: $this->service());

		$this->assertTrue($result['signed']);
		$this->assertFalse($result['encrypted']);
		$this->assertStringContainsString('application/x-pkcs7-signature', $result['payload']);
	}//end testAHostWithoutPkcs7EncryptSendsTheMessageSignedOnly()
}//end class
