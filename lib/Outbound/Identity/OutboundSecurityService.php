<?php

/**
 * Integriq OutboundSecurityService.
 *
 * Signs outgoing mail with the identity's key, and encrypts it when a public
 * key is known for the recipient. When no recipient key is known the message
 * is signed and not encrypted, and the record says which of the two happened,
 * so nobody assumes an encryption they did not get.
 *
 * S/MIME runs through openssl, which is present on every Nextcloud host. PGP
 * needs the gnupg extension: where it is absent, this says so rather than
 * quietly signing with nothing.
 *
 * @category Outbound
 * @package  OCA\Integriq\Outbound\Identity
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * @link https://www.integriq.nl
 *
 * @spec openspec/changes/archive/2026-11-26-outbound-sender-identity-and-deliverability/specs/outbound-sender-identity/spec.md
 */

declare(strict_types=1);

namespace OCA\Integriq\Outbound\Identity;

use OCA\Integriq\Outbound\MessageRecorder;
use OCA\Integriq\Service\Helper\QuietCall;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Service\ObjectService as ORObjectService;
use OCP\ICertificateManager;
use Throwable;

/**
 * Signs and encrypts outgoing mail, and verifies signed inbound mail.
 *
 * @SuppressWarnings(PHPMD.StaticAccess) -- openssl is a function API.
 *
 * @spec openspec/changes/archive/2026-11-26-outbound-sender-identity-and-deliverability/specs/outbound-sender-identity/spec.md
 */
class OutboundSecurityService {

	/**
	 * The schema one recipient public key is stored under.
	 *
	 * @var string
	 */
	public const SCHEMA_KEY = 'recipient_key';

	/**
	 * Constructor.
	 *
	 * @param ORObjectService $objectService Reads the recipient keys.
	 * @param SenderIdentityService $identities Resolves an identity's signing key through the broker.
	 * @param ICertificateManager|null $certificateManager The instance's CA bundle, the trust anchors a
	 *                                                     signature is verified against (integriq#2107).
	 *                                                     Without it nothing verifies.
	 */
	public function __construct(
		private readonly ORObjectService $objectService,
		private readonly SenderIdentityService $identities,
		private readonly ?ICertificateManager $certificateManager = null,
	) {

	}//end __construct()

	/**
	 * Protect one message for one recipient.
	 *
	 * @param array<string,mixed> $identity The sending identity.
	 * @param string $identityId The identity's uuid, so its signing key can be resolved.
	 * @param string $recipient The recipient address.
	 * @param string $message The MIME message to protect.
	 *
	 * @return array{signed:bool,encrypted:bool,payload:string,detail:string} What happened, and
	 *         the protected payload. `detail` always says why something did not happen.
	 */
	public function protect(array $identity, string $identityId, string $recipient, string $message): array {
		$result = ['signed' => false, 'encrypted' => false, 'payload' => $message, 'detail' => ''];

		if (($identity['signOutgoing'] ?? false) !== true) {
			$result['detail'] = 'This identity does not sign.';
			return $result;
		}

		$certificate = trim((string)($identity['smimeCertificate'] ?? ''));
		if ($certificate === '') {
			$result['detail'] = 'This identity is set to sign but carries no S/MIME certificate.';
			return $result;
		}

		// REQ-OSI-011: an unresolvable credential and an unconfigured identity are
		// NOT the same answer. They used to share one message, which is precisely
		// how a write-only field the signing path could no longer read would look
		// like an operator's mistake — while the message went out unsigned.
		$material = $this->identities->signingMaterial(identity: $identity, identityId: $identityId);
		if ($material['state'] === SenderIdentityService::SIGNING_KEY_UNRESOLVABLE) {
			$result['detail'] = 'This identity names a signing credential that could not be resolved; '
				. 'the message was not sent signed.';
			return $result;
		}

		if ($material['state'] !== SenderIdentityService::SIGNING_KEY_AVAILABLE) {
			$result['detail'] = 'This identity is set to sign but carries no S/MIME private key.';
			return $result;
		}

		$privateKey = (string)$material['key'];

		$signed = $this->sign(message: $result['payload'], certificate: $certificate, privateKey: $privateKey);
		if ($signed === null) {
			$result['detail'] = 'Signing failed; the message was not sent signed.';
			return $result;
		}

		$result['signed'] = true;
		$result['payload'] = $signed;
		$result['detail'] = 'Signed.';

		$recipientKey = $this->recipientKey(recipient: $recipient);
		if ($recipientKey === null) {
			$result['detail'] = 'Signed, not encrypted: no public key is known for this recipient.';
			return $result;
		}

		$encrypted = $this->encrypt(message: $result['payload'], certificate: $recipientKey);
		if ($encrypted === null) {
			$result['detail'] = 'Signed, not encrypted: the recipient key could not be used.';
			return $result;
		}

		$result['encrypted'] = true;
		$result['payload'] = $encrypted;
		$result['detail'] = 'Signed and encrypted.';

		return $result;

	}//end protect()

	/**
	 * Verify a signed inbound message against the instance's trusted CAs.
	 *
	 * `verified` means the signer's certificate chains to a CA in Nextcloud's
	 * CA bundle, not merely that the message carries a consistent signature: a
	 * self-signed certificate made by whoever sent the mail does not verify
	 * (integriq#2107, PKCS7_NOVERIFY is no longer used).
	 *
	 * @param string $message The MIME message as it arrived.
	 *
	 * @return array{verified:bool,detail:string} What the verification found.
	 *
	 * @spec openspec/specs/outbound-sender-identity/spec.md
	 */
	public function verify(string $message): array {
		if (function_exists('openssl_pkcs7_verify') === false) {
			return ['verified' => false, 'detail' => 'This host cannot verify S/MIME signatures.'];
		}

		$trustAnchors = $this->trustAnchors();
		if ($trustAnchors === null) {
			return ['verified' => false, 'detail' => 'No CA bundle is available, so no signature can be verified.'];
		}

		$input = $this->tempFile(contents: $message);
		$signers = $this->tempFile(contents: '');
		try {
			$outcome = @openssl_pkcs7_verify($input, 0, $signers, [$trustAnchors]);
		} catch (Throwable $exception) {
			$this->remove(paths: [$input, $signers]);
			return ['verified' => false, 'detail' => 'Verification failed: ' . $exception->getMessage()];
		}

		$certificates = (string)@file_get_contents($signers);
		$this->remove(paths: [$input, $signers]);

		if ($outcome !== true) {
			return ['verified' => false, 'detail' => 'The signature did not verify against a trusted CA.'];
		}

		$detail = 'Signature verified.';
		if ($certificates !== '') {
			$detail = 'Signature verified: the sender certificate chains to a trusted CA.';
		}

		return [
			'verified' => true,
			'detail' => $detail,
		];

	}//end verify()

	/**
	 * The CA bundle file to verify against, or null when there is none.
	 *
	 * @return string|null
	 *
	 * @spec openspec/specs/outbound-sender-identity/spec.md
	 */
	private function trustAnchors(): ?string {
		if ($this->certificateManager === null) {
			return null;
		}

		try {
			$path = $this->certificateManager->getAbsoluteBundlePath();
		} catch (Throwable) {
			return null;
		}

		if ($path === '' || is_readable($path) === false) {
			return null;
		}

		return $path;

	}//end trustAnchors()

	/**
	 * The public key known for one recipient, if any.
	 *
	 * @param string $recipient The recipient address.
	 *
	 * @return string|null The PEM certificate, or null.
	 */
	public function recipientKey(string $recipient): ?string {
		$matches = $this->objectService->findAll(
			config: [
				'filters' => [
					'register' => MessageRecorder::REGISTER,
					'schema' => self::SCHEMA_KEY,
					'address' => strtolower(trim($recipient)),
				],
			]
		);

		$results = ($matches['results'] ?? $matches);
		if (is_array($results) === false) {
			return null;
		}

		foreach ($results as $row) {
			if (($row instanceof ObjectEntity) === false) {
				continue;
			}

			$key = $row->getObject();
			if (strtolower((string)($key['address'] ?? '')) !== strtolower(trim($recipient))) {
				continue;
			}

			$material = trim((string)($key['publicKey'] ?? ''));
			if ($material !== '') {
				return $material;
			}
		}

		return null;

	}//end recipientKey()

	/**
	 * Sign a message with the identity's S/MIME material.
	 *
	 * @param string $message The message.
	 * @param string $certificate The PEM certificate.
	 * @param string $privateKey The PEM private key.
	 *
	 * @return string|null The signed message, or null when signing failed.
	 */
	private function sign(string $message, string $certificate, string $privateKey): ?string {
		if (function_exists('openssl_pkcs7_sign') === false) {
			return null;
		}

		$input = $this->tempFile(contents: $message);
		$output = $this->tempFile(contents: '');
		try {
			$signed = @openssl_pkcs7_sign($input, $output, $certificate, $privateKey, []);
		} catch (Throwable) {
			$signed = false;
		}

		$payload = null;
		if ($signed === true) {
			$payload = (string)@file_get_contents($output);
		}
		$this->remove(paths: [$input, $output]);

		if (($payload === null || $payload === '')) {
			return null;
		}

		return $payload;

	}//end sign()

	/**
	 * Encrypt a message to a recipient's certificate.
	 *
	 * @param string $message The message.
	 * @param string $certificate The recipient's PEM certificate.
	 *
	 * @return string|null The encrypted message, or null when encryption failed.
	 */
	private function encrypt(string $message, string $certificate): ?string {
		if (function_exists('openssl_pkcs7_encrypt') === false) {
			return null;
		}

		$input = $this->tempFile(contents: $message);
		$output = $this->tempFile(contents: '');
		try {
			$encrypted = @openssl_pkcs7_encrypt($input, $output, $certificate, []);
		} catch (Throwable) {
			$encrypted = false;
		}

		$payload = null;
		if ($encrypted === true) {
			$payload = (string)@file_get_contents($output);
		}
		$this->remove(paths: [$input, $output]);

		if (($payload === null || $payload === '')) {
			return null;
		}

		return $payload;

	}//end encrypt()

	/**
	 * Write one temporary file.
	 *
	 * @param string $contents What to put in it.
	 *
	 * @return string The path.
	 */
	private function tempFile(string $contents): string {
		$path = (string)tempnam(sys_get_temp_dir(), 'integriq-smime-');
		file_put_contents($path, $contents);

		return $path;

	}//end tempFile()

	/**
	 * Remove temporary files, key material and all.
	 *
	 * @param array<int,string> $paths The paths.
	 *
	 * @return void
	 */
	private function remove(array $paths): void {
		foreach ($paths as $path) {
			if ($path !== '' && file_exists($path) === true) {
				(new QuietCall())->run(static fn (): bool => unlink($path));
			}
		}

	}//end remove()

}//end class
