<?php

/**
 * CorvGateway: the CORV route's id and the three message types it carries.
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

// phpcs:disable CustomSniffs.Functions.NamedParameters.RequireNamedParameters -- PHPUnit assertion helpers use positional args.

namespace OCA\Integriq\Tests\Unit\Gateway\Adapter;

use OCA\Integriq\Gateway\Adapter\CorvGateway;
use OCA\Integriq\Gateway\Adapter\MessageGateway;
use OCA\Integriq\Gateway\GatewayTransport;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

/**
 * REQ-SG-003: CORV ships as a sector gateway with its own message schemas.
 *
 * @spec openspec/changes/statutory-gateways-and-frameworks/specs/statutory-gateways/spec.md#requirement-corv-and-ggk-ship-as-sector-gateways-req-sg-003
 */
#[CoversClass(CorvGateway::class)]
#[UsesClass(MessageGateway::class)]
final class CorvGatewayTest extends TestCase {

	/**
	 * A CORV gateway over a transport that is never reached.
	 *
	 * @return CorvGateway
	 */
	private function gateway(): CorvGateway {
		$transport = $this->createMock(GatewayTransport::class);
		$transport->expects($this->never())->method($this->anything());

		return new CorvGateway($transport);
	}//end gateway()

	/**
	 * The gateway is known as corv.
	 *
	 * @return void
	 */
	public function testTheGatewayIdIsCorv(): void {
		$this->assertSame('corv', $this->gateway()->gatewayId());
	}//end testTheGatewayIdIsCorv()

	/**
	 * The gateway carries exactly the three CORV message types, each with its required elements.
	 *
	 * @return void
	 */
	public function testItCarriesTheThreeCorvMessageTypes(): void {
		$this->assertSame(
			[
				'zorgmelding'         => ['bsn', 'melder', 'meldingsdatum', 'aanleiding'],
				'verzoekTotOnderzoek' => ['bsn', 'verzoeker', 'verzoekdatum', 'grond'],
				'terugmelding'        => ['zaakIdentificatie', 'resultaat', 'datum'],
			],
			$this->gateway()->schemas()
		);
	}//end testItCarriesTheThreeCorvMessageTypes()

	/**
	 * Each message type with its required elements, and a complete message for it.
	 *
	 * @return array<string,array{0:string,1:array<int,string>}>
	 */
	public static function messageTypes(): array {
		return [
			'zorgmelding'         => ['zorgmelding', ['bsn', 'melder', 'meldingsdatum', 'aanleiding']],
			'verzoekTotOnderzoek' => ['verzoekTotOnderzoek', ['bsn', 'verzoeker', 'verzoekdatum', 'grond']],
			'terugmelding'        => ['terugmelding', ['zaakIdentificatie', 'resultaat', 'datum']],
		];
	}//end messageTypes()

	/**
	 * A complete message validates, and an empty one names every required element.
	 *
	 * @param string            $type     The message type.
	 * @param array<int,string> $elements Its required elements.
	 *
	 * @return void
	 */
	#[DataProvider('messageTypes')]
	public function testEachMessageTypeRequiresItsOwnElements(string $type, array $elements): void {
		$gateway  = $this->gateway();
		$complete = array_fill_keys($elements, 'x');

		$this->assertSame([], $gateway->validate($type, $complete));

		$refusals = $gateway->validate($type, []);
		$this->assertCount(count($elements), $refusals);
		foreach ($elements as $index => $element) {
			$this->assertSame(
				sprintf('The required element "%s" is missing from this %s message.', $element, $type),
				$refusals[$index]
			);
		}
	}//end testEachMessageTypeRequiresItsOwnElements()

	/**
	 * A message type of another gateway is refused under the corv name, listing what CORV carries.
	 *
	 * @return void
	 */
	public function testAToewijzingIsNotACorvMessage(): void {
		$this->assertSame(
			['"toewijzing" is not a message type the corv gateway carries. It carries: zorgmelding, verzoekTotOnderzoek, terugmelding.'],
			$this->gateway()->validate('toewijzing', ['bsn' => '999993653'])
		);
	}//end testAToewijzingIsNotACorvMessage()
}//end class
