<?php

/**
 * OutboundSecurityServiceTail2Test
 *
 * The failure paths of verification and encryption that only an exception can
 * reach: a CA bundle OpenSSL cannot load under a host error handler that turns
 * warnings into exceptions, and a recipient key OpenSSL rejects outright.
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
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Service\ObjectService as ORObjectService;
use OCP\ICertificateManager;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * Tests for the exception paths of verify() and encrypt().
 */
#[CoversClass(\OCA\Integriq\Outbound\Identity\OutboundSecurityService::class)]
class OutboundSecurityServiceTail2Test extends TestCase {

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
	 * Temporary files to remove after each test.
	 *
	 * @var array<int,string>
	 */
	private array $files = [];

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
	 * Remove the temporary CA bundles.
	 *
	 * @return void
	 */
	protected function tearDown(): void {
		foreach ($this->files as $file) {
			if (is_file($file) === true) {
				unlink($file);
			}
		}

		parent::tearDown();

	}//end tearDown()

	/**
	 * The service, with a recipient-key lookup and an optional CA bundle.
	 *
	 * @param array<int,ObjectEntity> $keys     The recipient_key rows the lookup returns.
	 * @param string|null             $caBundle The CA bundle file contents, or null for none.
	 *
	 * @return OutboundSecurityService The service.
	 */
	private function service(array $keys = [], ?string $caBundle = null): OutboundSecurityService {
		$objects = $this->createMock(ORObjectService::class);
		$objects->method('findAll')->willReturn(['results' => $keys]);

		$identities = $this->createMock(SenderIdentityService::class);
		$identities->method('signingMaterial')->willReturn(
			['key' => self::$privateKey, 'state' => SenderIdentityService::SIGNING_KEY_AVAILABLE]
		);

		$certificates = null;
		if ($caBundle !== null) {
			$file = (string)tempnam(sys_get_temp_dir(), 'ca');
			file_put_contents($file, $caBundle);
			$this->files[] = $file;
			$certificates = $this->createMock(ICertificateManager::class);
			$certificates->method('getAbsoluteBundlePath')->willReturn($file);
		}

		return new OutboundSecurityService(objectService: $objects, identities: $identities, certificateManager: $certificates);

	}//end service()

	/**
	 * A recipient key OpenSSL refuses with an exception (a NUL byte in the
	 * material) leaves the message signed but not encrypted, rather than
	 * letting the ValueError escape.
	 *
	 * @return void
	 */
	public function testARecipientKeyOpenSslThrowsOnLeavesTheMessageSignedOnly(): void {
		$row = new ObjectEntity();
		$row->setObject(['address' => 'dana@example.org', 'publicKey' => "file://\0broken"]);

		$result = $this->service(keys: [$row])->protect(
			identity: ['signOutgoing' => true, 'smimeCertificate' => self::$certificate],
			identityId: 'identity-1',
			recipient: 'dana@example.org',
			message: "Subject: hello\r\n\r\nA message body."
		);

		$this->assertTrue($result['signed']);
		$this->assertFalse($result['encrypted']);
		$this->assertSame('Signed, not encrypted: the recipient key could not be used.', $result['detail']);
		$this->assertStringContainsString('application/x-pkcs7-signature', $result['payload']);

	}//end testARecipientKeyOpenSslThrowsOnLeavesTheMessageSignedOnly()

	/**
	 * A CA bundle OpenSSL cannot load raises a warning; under a host handler
	 * that turns warnings into exceptions, verification reports the failure
	 * instead of throwing.
	 *
	 * @return void
	 */
	public function testAnUnloadableCaBundleUnderAThrowingHandlerReportsTheFailure(): void {
		$service = $this->service(caBundle: 'this is not a certificate');

		set_error_handler(
			static function (int $severity, string $message): bool {
				throw new \ErrorException($message, 0, $severity);
			}
		);

		try {
			$outcome = $service->verify(message: "Subject: hello\r\n\r\nNot signed.");
		} finally {
			restore_error_handler();
		}

		$this->assertFalse($outcome['verified']);
		$this->assertStringStartsWith('Verification failed: ', $outcome['detail']);
		$this->assertStringContainsString('openssl_pkcs7_verify', $outcome['detail']);

	}//end testAnUnloadableCaBundleUnderAThrowingHandlerReportsTheFailure()

}//end class
