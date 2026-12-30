<?php

/**
 * MessageGateway: message-type and required-element checks before the transport.
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Gateway\Adapter;

use OCA\Integriq\Gateway\Adapter\MessageGateway;
use OCA\Integriq\Gateway\GatewayDelivery;
use OCA\Integriq\Gateway\GatewayTransport;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * The shared validate-then-send behaviour of every message gateway.
 */
#[CoversClass(MessageGateway::class)]
final class MessageGatewayTest extends TestCase {

	/**
	 * A gateway carrying two message types over the given transport.
	 *
	 * @param GatewayTransport $transport The transport.
	 *
	 * @return MessageGateway The gateway.
	 */
	private function gateway(GatewayTransport $transport): MessageGateway {
		return new class($transport) extends MessageGateway {
			/**
			 * The gateway id.
			 *
			 * @return string
			 */
			public function gatewayId(): string {
				return 'testgw';
			}//end gatewayId()

			/**
			 * The carried message types and their required elements.
			 *
			 * @return array<string, list<string>>
			 */
			public function schemas(): array {
				return ['Melding' => ['kenmerk', 'onderwerp'], 'Status' => ['kenmerk']];
			}//end schemas()
		};
	}//end gateway()

	/**
	 * An unknown message type is refused, naming what the gateway carries.
	 *
	 * @return void
	 */
	public function testAnUnknownMessageTypeIsRefusedNamingTheCarriedTypes(): void {
		$gateway = $this->gateway($this->createMock(GatewayTransport::class));

		$this->assertSame(
			['"Brief" is not a message type the testgw gateway carries. It carries: Melding, Status.'],
			$gateway->validate(messageType: 'Brief', message: [])
		);
	}//end testAnUnknownMessageTypeIsRefusedNamingTheCarriedTypes()

	/**
	 * Every missing, null or empty required element is named; zero counts as present.
	 *
	 * @return void
	 */
	public function testEveryMissingOrEmptyElementIsNamed(): void {
		$gateway = $this->gateway($this->createMock(GatewayTransport::class));

		$this->assertSame(
			[
				'The required element "kenmerk" is missing from this Melding message.',
				'The required element "onderwerp" is missing from this Melding message.',
			],
			$gateway->validate(messageType: 'Melding', message: ['kenmerk' => '', 'onderwerp' => null])
		);
		$this->assertSame([], $gateway->validate(messageType: 'Status', message: ['kenmerk' => 0]));
	}//end testEveryMissingOrEmptyElementIsNamed()

	/**
	 * An invalid message is not sent: the transport is never called.
	 *
	 * @return void
	 */
	public function testAnInvalidMessageIsNotSent(): void {
		$transport = $this->createMock(GatewayTransport::class);
		$transport->expects($this->never())->method('send');

		$delivery = $this->gateway($transport)->send(messageType: 'Melding', message: ['kenmerk' => 'k-1']);

		$this->assertFalse($delivery->isDelivered());
		$this->assertFalse($delivery->wasTransmitted());
		$this->assertFalse($delivery->isReplayable());
		$this->assertSame('The required element "onderwerp" is missing from this Melding message.', $delivery->getReason());
		$this->assertSame('testgw', $delivery->toArray()['gateway']);
	}//end testAnInvalidMessageIsNotSent()

	/**
	 * Several refusals are joined with a space into one reason.
	 *
	 * @return void
	 */
	public function testSeveralRefusalsAreJoinedIntoOneReason(): void {
		$delivery = $this->gateway($this->createMock(GatewayTransport::class))->send(messageType: 'Melding', message: []);

		$this->assertSame(
			'The required element "kenmerk" is missing from this Melding message. The required element "onderwerp" is missing from this Melding message.',
			$delivery->getReason()
		);
	}//end testSeveralRefusalsAreJoinedIntoOneReason()

	/**
	 * A valid message goes to the transport with its type, body and config.
	 *
	 * @return void
	 */
	public function testAValidMessageGoesToTheTransport(): void {
		$expected = GatewayDelivery::delivered('testgw', 'id-1');
		$transport = $this->createMock(GatewayTransport::class);
		$transport->expects($this->once())
			->method('send')
			->with('testgw', ['messageType' => 'Status', 'message' => ['kenmerk' => 'k-2']], ['timeout' => 5])
			->willReturn($expected);

		$delivery = $this->gateway($transport)->send(messageType: 'Status', message: ['kenmerk' => 'k-2'], config: ['timeout' => 5]);

		$this->assertSame($expected, $delivery);
	}//end testAValidMessageGoesToTheTransport()
}//end class
