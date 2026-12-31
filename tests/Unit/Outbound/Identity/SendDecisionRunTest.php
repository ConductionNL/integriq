<?php

/**
 * Unit tests for SendDecisionRun: the shared context of one opt-out decision request.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Outbound\Identity
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Outbound\Identity;

use OCA\Integriq\Outbound\Identity\AddressedRecipient;
use OCA\Integriq\Outbound\Identity\SendDecisionRun;
use PHPUnit\Framework\TestCase;

/**
 * Log context and the per-recipient decision.
 */
class SendDecisionRunTest extends TestCase {

	public function testLogContextNamesTheRequest(): void {
		$run = new SendDecisionRun(channel: 'email', category: 'reminder');
		$run->sourceApp = 'pipelinq';
		$run->correlationId = 'c-1';
		$run->probe = true;
		$this->assertSame(
			['channel' => 'email', 'category' => 'reminder', 'sourceApp' => 'pipelinq', 'correlationId' => 'c-1', 'probe' => true],
			$run->logContext()
		);

	}//end testLogContextNamesTheRequest()

	public function testADecisionStartsForTheRecipientKeyAndCategory(): void {
		$run = new SendDecisionRun(channel: 'sms', category: 'alerts');
		$decision = $run->decisionFor(new AddressedRecipient(key: '+31600000000', recipient: []));
		$this->assertSame('+31600000000', $decision->address);
		$this->assertSame('alerts', $decision->category);
		$this->assertSame('', $decision->code);

	}//end testADecisionStartsForTheRecipientKeyAndCategory()

	public function testARecipientWithoutKeyGetsAnEmptyAddress(): void {
		$run = new SendDecisionRun(channel: 'sms', category: 'alerts');
		$this->assertSame('', $run->decisionFor(new AddressedRecipient(key: null, recipient: []))->address);

	}//end testARecipientWithoutKeyGetsAnEmptyAddress()
}//end class
