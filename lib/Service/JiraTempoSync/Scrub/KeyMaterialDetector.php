<?php

/**
 * Key material detector of the private-mode scrub stage.
 *
 * @category Service
 * @package  OCA\Integriq\Service\JiraTempoSync\Scrub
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
 */

declare(strict_types=1);

namespace OCA\Integriq\Service\JiraTempoSync\Scrub;

/**
 * A port of jira-migration `scrubber/detectors.py` `find_key_material`.
 *
 * PEM blocks (a private, encrypted or OpenSSH key is `private_key`, anything else
 * `certificate`; an unterminated block runs to the end of the text), SSH public
 * keys, and base64 DER blobs (X.509, PKCS#12 and PKCS#8 all start with `MI`).
 * Returns spans only, as byte offsets.
 *
 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-the-sync-is-incremental-read-only-and-idempotent-req-jts-004
 */
final class KeyMaterialDetector {
	/**
	 * Every key-material span in a text.
	 *
	 * @param string $text The text.
	 *
	 * @return list<array{type: string, start: int, end: int}> The spans.
	 *
	 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-the-sync-is-incremental-read-only-and-idempotent-req-jts-004
	 */
	public function find(string $text): array {
		$hits = $this->pem(text: $text);
		$ssh = '/\b(?:ssh-(?:rsa|dss|ed25519)|ecdsa-sha2-nistp(?:256|384|521)|sk-ssh-ed25519@openssh\.com)\s+AAAA[A-Za-z0-9+\/]{40,}={0,3}/';
		foreach ([['ssh_key', $ssh], ['der_blob', '/(?<![A-Za-z0-9+\/])MI[A-Za-z0-9+\/]{150,}={0,2}/']] as [$type, $pattern]) {
			preg_match_all($pattern, $text, $found, PREG_OFFSET_CAPTURE);
			foreach ($found[0] as $match) {
				$hits[] = self::span(type: $type, match: $match);
			}
		}

		return $hits;
	}//end find()

	/**
	 * The PEM blocks: private keys and certificates.
	 *
	 * @param string $text The text.
	 *
	 * @return list<array{type: string, start: int, end: int}> The spans.
	 */
	private function pem(string $text): array {
		$hits = [];
		preg_match_all('/-----BEGIN ([A-Z0-9 ]{1,40})-----.*?(?:-----END \1-----|\z)/s', $text, $pem, PREG_OFFSET_CAPTURE | PREG_SET_ORDER);
		foreach ($pem as $match) {
			$type = 'certificate';
			if (preg_match('/PRIVATE|ENCRYPTED|OPENSSH/', $match[1][0]) === 1) {
				$type = 'private_key';
			}

			$hits[] = self::span(type: $type, match: $match[0]);
		}

		return $hits;
	}//end pem()

	/**
	 * A span from a match with its offset.
	 *
	 * @param string                $type  The type.
	 * @param array{0: string, 1: int} $match The match and its offset.
	 *
	 * @return array{type: string, start: int, end: int} The span.
	 */
	private static function span(string $type, array $match): array {
		return ['type' => $type, 'start' => $match[1], 'end' => ($match[1] + strlen($match[0]))];
	}//end span()
}//end class
