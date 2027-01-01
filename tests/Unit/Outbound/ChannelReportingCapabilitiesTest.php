<?php

/**
 * Unit tests for ChannelReportingCapabilities.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Outbound
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @link https://conduction.nl
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Outbound;

use OCA\Integriq\Outbound\ChannelReportingCapabilities;
use OCA\Integriq\Outbound\RecipientState;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Tests what each outbound channel reports back about a message.
 */
#[CoversClass(ChannelReportingCapabilities::class)]
class ChannelReportingCapabilitiesTest extends TestCase {

	/**
	 * The capabilities under test.
	 *
	 * @var ChannelReportingCapabilities
	 */
	private ChannelReportingCapabilities $capabilities;

	/**
	 * Build the capabilities.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		$this->capabilities = new ChannelReportingCapabilities();

	}//end setUp()

	/**
	 * Each channel with whether it reports delivery and whether it reports reading.
	 *
	 * @return array<string, array{string, bool, bool}>
	 */
	public static function channels(): array {
		return [
			'mail'         => ['mail', false, false],
			'sms'          => ['sms', true, false],
			'notifynl'     => ['notifynl', true, false],
			'digitalPost'  => ['digitalPost', true, true],
			'berichtenbox' => ['berichtenbox', true, false],
			'messaging'    => ['messaging', true, true],
			'peppol'       => ['peppol', true, false],
			'webhook'      => ['webhook', true, false],
			'log'          => ['log', false, false],
		];

	}//end channels()

	/**
	 * Delivery and read reports follow the declared capabilities of each channel.
	 *
	 * @param string $channel  The channel.
	 * @param bool   $delivery Whether it reports delivery.
	 * @param bool   $read     Whether it reports reading.
	 *
	 * @return void
	 */
	#[DataProvider('channels')]
	public function testEachChannelReportsWhatItDeclares(string $channel, bool $delivery, bool $read): void {
		$this->assertSame(expected: $delivery, actual: $this->capabilities->reportsDelivery(channel: $channel));
		$this->assertSame(expected: $read, actual: $this->capabilities->reportsRead(channel: $channel));

	}//end testEachChannelReportsWhatItDeclares()

	/**
	 * A channel that is not declared reports nothing.
	 *
	 * @return void
	 */
	public function testAnUnknownChannelReportsNothing(): void {
		$this->assertFalse(condition: $this->capabilities->reportsDelivery(channel: 'carrier-pigeon'));
		$this->assertFalse(condition: $this->capabilities->reportsRead(channel: 'carrier-pigeon'));
		$this->assertSame(
			expected: RecipientState::UNSUPPORTED,
			actual: $this->capabilities->initialDeliveryState(channel: 'carrier-pigeon')
		);

	}//end testAnUnknownChannelReportsNothing()

	/**
	 * The initial states wait for a report only where the channel can give one.
	 *
	 * @return void
	 */
	public function testInitialStatesWaitForAReportOnlyWhereTheChannelCanGiveOne(): void {
		$this->assertSame(
			expected: RecipientState::NOT_REPORTED,
			actual: $this->capabilities->initialDeliveryState(channel: 'sms')
		);
		$this->assertSame(
			expected: RecipientState::UNSUPPORTED,
			actual: $this->capabilities->initialReadState(channel: 'sms')
		);
		$this->assertSame(
			expected: RecipientState::NOT_REPORTED,
			actual: $this->capabilities->initialReadState(channel: 'digitalPost')
		);
		$this->assertSame(
			expected: RecipientState::UNSUPPORTED,
			actual: $this->capabilities->initialDeliveryState(channel: 'mail')
		);
		$this->assertSame(
			expected: RecipientState::UNSUPPORTED,
			actual: $this->capabilities->initialReadState(channel: 'log')
		);

	}//end testInitialStatesWaitForAReportOnlyWhereTheChannelCanGiveOne()

	/**
	 * Every declared channel is described once, with its two flags.
	 *
	 * @return void
	 */
	public function testDescribeAllListsEveryDeclaredChannelWithItsFlags(): void {
		$described = $this->capabilities->describeAll();

		$this->assertCount(expectedCount: count(self::channels()), haystack: $described);
		$this->assertSame(
			expected: ['channel' => 'berichtenbox', 'delivery' => true, 'read' => false],
			actual: $described[4]
		);
		$this->assertSame(
			expected: ['channel' => 'messaging', 'delivery' => true, 'read' => true],
			actual: $described[5]
		);
		$this->assertSame(
			expected: array_column(array: self::channels(), column_key: 0),
			actual: array_column(array: $described, column_key: 'channel')
		);

	}//end testDescribeAllListsEveryDeclaredChannelWithItsFlags()
}//end class
