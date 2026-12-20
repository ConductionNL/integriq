<?php

/**
 * Key material for the outbound content guard: PEM blocks, SSH keys and base64 DER blobs.
 *
 * @category Service
 * @package  OCA\Integriq\Service\OutboundContentGuard
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * @link https://www.integriq.nl
 */

declare(strict_types=1);

namespace OCA\Integriq\Service\OutboundContentGuard;

/**
 * Ported from jira-migration `scrubber/detectors.py` (`find_key_material`). A PEM block
 * cut off before its END line is redacted to the end of the text.
 *
 * @spec openspec/changes/case-publish-to-github/specs/outbound-content-guard/spec.md#requirement-secrets-and-key-material-block-a-publish-req-ocg-002
 */
final class KeyMaterialDetector implements ContentDetector {
	private const PEM = '/-----BEGIN ([A-Z0-9 ]{1,40})-----.*?(?:-----END \1-----|\z)/s';

	private const SSH = '/\b(?:ssh-(?:rsa|dss|ed25519)|ecdsa-sha2-nistp(?:256|384|521)|sk-ssh-ed25519@openssh\.com)\s+AAAA[A-Za-z0-9+\/]{40,}={0,3}/';

	private const DER = '/(?<![A-Za-z0-9+\/])MI[A-Za-z0-9+\/]{150,}={0,2}/';

	/**
	 * A detector.
	 *
	 * @param RegexHits $regex Turns pattern matches into hits.
	 *
	 * @spec openspec/changes/case-publish-to-github/specs/outbound-content-guard/spec.md#requirement-secrets-and-key-material-block-a-publish-req-ocg-002
	 */
	public function __construct(
		private readonly RegexHits $regex=new RegexHits(),
	) {
	}//end __construct()

	/**
	 * The key material in a text.
	 *
	 * @param string $text The outbound text.
	 *
	 * @return list<ContentHit>
	 *
	 * @spec openspec/changes/case-publish-to-github/specs/outbound-content-guard/spec.md#requirement-secrets-and-key-material-block-a-publish-req-ocg-002
	 */
	public function find(string $text): array {
		$hits = [];
		preg_match_all(self::PEM, $text, $pem, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);
		foreach ($pem as $match) {
			$hits[] = new ContentHit(type: self::pemType(label: $match[1][0]), start: $match[0][1], end: ($match[0][1] + strlen($match[0][0])));
		}

		$ssh = $this->regex->matches(pattern: self::SSH, text: $text, type: 'ssh_key');

		return array_merge($hits, $ssh, $this->regex->matches(pattern: self::DER, text: $text, type: 'der_blob'));
	}//end find()

	/**
	 * A private key or a certificate, by the PEM label.
	 *
	 * @param string $label The word between BEGIN and the dashes.
	 *
	 * @return string
	 */
	private static function pemType(string $label): string {
		foreach (['PRIVATE', 'ENCRYPTED', 'OPENSSH'] as $word) {
			if (str_contains($label, $word) === true) {
				return 'private_key';
			}
		}

		return 'certificate';
	}//end pemType()
}//end class
