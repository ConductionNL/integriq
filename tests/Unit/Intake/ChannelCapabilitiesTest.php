<?php

/**
 * Unit tests for ChannelCapabilities.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Intake
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Intake;

use OCA\Integriq\Intake\ChannelCapabilities;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * The capability value object answers what it was built with.
 */
#[CoversClass(ChannelCapabilities::class)]
final class ChannelCapabilitiesTest extends TestCase {

	/**
	 * Every getter reflects its constructor argument and toArray() agrees.
	 *
	 * @return void
	 */
	public function testGettersAndArrayReflectTheConstructorArguments(): void {
		$caps = new ChannelCapabilities(
			channelId: 'whatsapp',
			label: 'WhatsApp',
			canReply: true,
			supportsLocation: true,
			supportsMedia: false,
			fields: ['phone'],
		);

		$this->assertSame('whatsapp', $caps->getChannelId());
		$this->assertSame('WhatsApp', $caps->getLabel());
		$this->assertTrue($caps->canReply());
		$this->assertTrue($caps->supportsLocation());
		$this->assertFalse($caps->supportsMedia());
		$this->assertSame(['phone'], $caps->getFields());
		$this->assertSame(
			[
				'channelId' => 'whatsapp',
				'label' => 'WhatsApp',
				'canReply' => true,
				'supportsLocation' => true,
				'supportsMedia' => false,
				'fields' => ['phone'],
			],
			$caps->toArray()
		);
	}//end testGettersAndArrayReflectTheConstructorArguments()

	/**
	 * Defaults are conservative: no reply, no location, media off.
	 *
	 * @return void
	 */
	public function testDefaultsAreAllOff(): void {
		$caps = new ChannelCapabilities(channelId: 'mail', label: 'Mail', supportsMedia: true);

		$this->assertFalse($caps->canReply());
		$this->assertFalse($caps->supportsLocation());
		$this->assertTrue($caps->supportsMedia());
		$this->assertSame([], $caps->getFields());
	}//end testDefaultsAreAllOff()
}//end class
