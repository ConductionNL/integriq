<?php

/**
 * Tests for UnsubscribeMaterial, the opt-out parts a send carries per channel.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Outbound\Identity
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

namespace OCA\Integriq\Tests\Unit\Outbound\Identity;

use OCA\Integriq\Outbound\Identity\RecipientKey;
use OCA\Integriq\Outbound\Identity\UnsubscribeMaterial;
use PHPUnit\Framework\TestCase;

/**
 * Headers only on e-mail, the SMS text and the phone channels.
 *
 * @spec openspec/changes/archive/2026-11-26-outbound-sender-identity-and-deliverability/specs/outbound-sender-identity/spec.md
 */
final class UnsubscribeMaterialTest extends TestCase {
	/**
	 * E-mail carries its headers and URL; it is not a phone channel.
	 *
	 * @return void
	 */
	public function testEmailCarriesItsHeaders(): void {
		$headers  = ['List-Unsubscribe' => '<https://example.com/u/1>', 'List-Unsubscribe-Post' => 'List-Unsubscribe=One-Click'];
		$material = new UnsubscribeMaterial(
			material: ['url' => 'https://example.com/u/1', 'headers' => $headers, 'smsText' => 'STOP'],
			channel: RecipientKey::CHANNEL_EMAIL
		);

		self::assertSame('https://example.com/u/1', $material->url);
		self::assertSame($headers, $material->headers());
		self::assertFalse($material->isPhone());
	}//end testEmailCarriesItsHeaders()

	/**
	 * Every phone channel is a phone channel, carries the SMS text and no headers.
	 *
	 * @return void
	 */
	public function testPhoneChannelsCarryTheSmsTextAndNoHeaders(): void {
		foreach (RecipientKey::PHONE_CHANNELS as $channel) {
			$material = new UnsubscribeMaterial(material: ['smsText' => 'Stuur STOP', 'headers' => ['X' => 'y']], channel: $channel);

			self::assertTrue($material->isPhone(), $channel);
			self::assertSame('Stuur STOP', $material->smsText());
			self::assertSame([], $material->headers());
		}
	}//end testPhoneChannelsCarryTheSmsTextAndNoHeaders()

	/**
	 * Missing or malformed parts read empty.
	 *
	 * @return void
	 */
	public function testMissingPartsReadEmpty(): void {
		$material = new UnsubscribeMaterial(material: ['headers' => 'not a list'], channel: RecipientKey::CHANNEL_EMAIL);
		self::assertSame('', $material->url);
		self::assertSame('', $material->smsText());
		self::assertSame([], $material->headers());

		$post = new UnsubscribeMaterial(material: [], channel: RecipientKey::CHANNEL_DIGITAL_POST);
		self::assertFalse($post->isPhone());
		self::assertSame([], $post->headers());
	}//end testMissingPartsReadEmpty()
}//end class
