<?php

/**
 * Unit tests for SendDecision: the outcome of the outbound identity send check.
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

use OCA\Integriq\Outbound\Identity\SendDecision;
use PHPUnit\Framework\TestCase;

/**
 * The decision's fluent setters, copy and array form.
 */
class SendDecisionTest extends TestCase {

	public function testANewDecisionCarriesNoReason(): void {
		$decision = new SendDecision(address: 'a@example.org', category: 'newsletter');
		$this->assertSame(
			[
				'send' => true,
				'overridden' => false,
				'code' => '',
				'reason' => '',
				'unsubscribe' => null,
				'address' => 'a@example.org',
				'category' => 'newsletter',
			],
			$decision->toArray(send: true)
		);

	}//end testANewDecisionCarriesNoReason()

	public function testBecauseSetsCodeAndReasonAndReturnsTheSameDecision(): void {
		$decision = new SendDecision(address: 'a@example.org', category: 'c');
		$this->assertSame($decision, $decision->because(code: 'suppressed', reason: 'on the suppression list'));
		$array = $decision->toArray(send: false);
		$this->assertFalse($array['send']);
		$this->assertSame('suppressed', $array['code']);
		$this->assertSame('on the suppression list', $array['reason']);

	}//end testBecauseSetsCodeAndReasonAndReturnsTheSameDecision()

	public function testForAddressCopiesAndLeavesTheOriginal(): void {
		$decision = new SendDecision(address: 'old@example.org', category: 'c');
		$decision->because(code: 'ok', reason: 'r');
		$decision->overridden = true;
		$decision->unsubscribe = ['url' => 'https://u'];
		$copy = $decision->forAddress(address: 'new@example.org');
		$this->assertNotSame($decision, $copy);
		$this->assertSame('old@example.org', $decision->address);
		$this->assertSame('new@example.org', $copy->address);
		$array = $copy->toArray(send: true);
		$this->assertTrue($array['overridden']);
		$this->assertSame('ok', $array['code']);
		$this->assertSame(['url' => 'https://u'], $array['unsubscribe']);
		$this->assertSame('c', $array['category']);

	}//end testForAddressCopiesAndLeavesTheOriginal()
}//end class
