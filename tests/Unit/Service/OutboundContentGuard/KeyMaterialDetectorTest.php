<?php

/**
 * Tests for KeyMaterialDetector: PEM blocks, SSH public keys and DER blobs.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service\OutboundContentGuard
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

namespace OCA\Integriq\Tests\Unit\Service\OutboundContentGuard;

use OCA\Integriq\Service\OutboundContentGuard\KeyMaterialDetector;
use PHPUnit\Framework\TestCase;

/**
 * Key-shaped values are assembled at run time from harmless parts, so this file carries
 * nothing a secret scanner would flag.
 *
 * @spec openspec/changes/case-publish-to-github/specs/outbound-content-guard/spec.md#requirement-every-publish-passes-the-outbound-content-guard-req-ocg-001
 */
final class KeyMaterialDetectorTest extends TestCase {
	/**
	 * A PEM block with the given label and a filler body.
	 *
	 * @param string $label The PEM label.
	 * @param bool   $ended Whether the END line is there.
	 *
	 * @return string
	 */
	private static function pem(string $label, bool $ended=true): string {
		$dashes = str_repeat('-', 5);
		$block  = $dashes.'BEGIN '.$label.$dashes."\nZmlsbGVy\n";
		if ($ended === true) {
			$block .= $dashes.'END '.$label.$dashes;
		}

		return $block;
	}//end pem()

	/**
	 * Private, encrypted and OpenSSH blocks are private keys; anything else a certificate.
	 *
	 * @return void
	 */
	public function testTypesPemBlocksByLabel(): void {
		$detector = new KeyMaterialDetector();
		$types    = static fn (string $text): array => array_map(static fn ($hit): string => $hit->type, $detector->find(text: $text));

		self::assertSame(['private_key'], $types(self::pem(label: 'RSA PRIVATE KEY')));
		self::assertSame(['private_key'], $types(self::pem(label: 'ENCRYPTED KEY')));
		self::assertSame(['private_key'], $types(self::pem(label: 'OPENSSH KEY')));
		self::assertSame(['certificate'], $types(self::pem(label: 'CERTIFICATE')));
	}//end testTypesPemBlocksByLabel()

	/**
	 * A PEM hit spans the whole block, and an unterminated block runs to the end of the text.
	 *
	 * @return void
	 */
	public function testAPemHitSpansTheBlockOrRunsToTheEnd(): void {
		$detector = new KeyMaterialDetector();
		$block    = self::pem(label: 'CERTIFICATE');

		$hits = $detector->find(text: 'see '.$block.' done');
		self::assertSame([4, (4 + strlen($block))], [$hits[0]->start, $hits[0]->end]);

		$open = 'x '.self::pem(label: 'PRIVATE KEY', ended: false).'tail';
		$hits = $detector->find(text: $open);
		self::assertSame([2, strlen($open)], [$hits[0]->start, $hits[0]->end]);
	}//end testAPemHitSpansTheBlockOrRunsToTheEnd()

	/**
	 * An SSH public key line is an ssh_key; a short body is not.
	 *
	 * @return void
	 */
	public function testFindsSshKeys(): void {
		$detector = new KeyMaterialDetector();
		$body     = 'AAAA'.str_repeat('Qk', 25);

		$hits = $detector->find(text: 'key: ssh-'.'ed25519 '.$body.' user@host');
		self::assertSame(['ssh_key'], array_map(static fn ($hit): string => $hit->type, $hits));
		self::assertSame(5, $hits[0]->start);

		self::assertSame([], $detector->find(text: 'ssh-'.'rsa AAAAshort'));
	}//end testFindsSshKeys()

	/**
	 * A long base64 run starting with MI is a DER blob; inside a longer base64 run it is not.
	 *
	 * @return void
	 */
	public function testFindsDerBlobsOnlyAtAWordStart(): void {
		$detector = new KeyMaterialDetector();
		$blob     = 'M'.'I'.str_repeat('Ab', 80);

		$hits = $detector->find(text: 'blob '.$blob.' end');
		self::assertSame(['der_blob'], array_map(static fn ($hit): string => $hit->type, $hits));

		self::assertSame([], $detector->find(text: 'x'.$blob));
		self::assertSame([], $detector->find(text: 'M'.'I'.str_repeat('Ab', 10)));
	}//end testFindsDerBlobsOnlyAtAWordStart()

	/**
	 * Plain prose holds no key material.
	 *
	 * @return void
	 */
	public function testPlainTextHoldsNothing(): void {
		self::assertSame([], (new KeyMaterialDetector())->find(text: 'Just a normal sentence about keys and certificates.'));
	}//end testPlainTextHoldsNothing()
}//end class
