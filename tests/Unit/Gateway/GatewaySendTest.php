<?php

/**
 * Integriq — GatewaySend tests.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Gateway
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

namespace OCA\Integriq\Tests\Unit\Gateway;

use Error;
use OCA\Integriq\Gateway\GatewaySend;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * A gateway send names the gateway and the transport it goes over, and neither changes afterwards.
 *
 * @spec openspec/changes/statutory-gateways-and-frameworks/specs/statutory-gateways/spec.md#requirement-corv-and-ggk-ship-as-sector-gateways-req-sg-003
 */
#[CoversClass(GatewaySend::class)]
final class GatewaySendTest extends TestCase {

	/**
	 * The gateway and transport are the ones the send was made with.
	 *
	 * @return void
	 */
	public function testItNamesTheGatewayAndTransport(): void {
		$send = new GatewaySend(gatewayId: 'corv', transport: 'digikoppeling-ebms');

		$this->assertSame(expected: 'corv', actual: $send->gatewayId);
		$this->assertSame(expected: 'digikoppeling-ebms', actual: $send->transport);
	}//end testItNamesTheGatewayAndTransport()

	/**
	 * The transport cannot be switched after the send is made.
	 *
	 * @return void
	 */
	public function testTheTransportCannotBeChanged(): void {
		$send = new GatewaySend(gatewayId: 'ggk', transport: 'digikoppeling-ebms');

		$this->expectException(exception: Error::class);
		$send->transport = 'https';
	}//end testTheTransportCannotBeChanged()
}//end class
