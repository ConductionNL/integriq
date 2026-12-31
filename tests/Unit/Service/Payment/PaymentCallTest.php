<?php

/**
 * PaymentCall unit tests
 *
 * One brokered call to a payment provider keeps its method, URL and JSON body
 * as given, and sends no body unless one is passed.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service\Payment
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @link https://www.Integriq.nl
 *
 * @spec openspec/specs/live-payment-providers/spec.md#scenario-the-mollie-provider-brokers-its-api-key
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\Payment;

use OCA\Integriq\Service\Payment\PaymentCall;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;

/**
 * Tests for PaymentCall.
 */
#[CoversClass(PaymentCall::class)]
final class PaymentCallTest extends TestCase {

	/**
	 * A call with a body keeps the method, the URL and the body as given.
	 *
	 * @return void
	 */
	public function testACallKeepsItsMethodUrlAndBody(): void {
		$body = ['amount' => ['currency' => 'EUR', 'value' => '10.00'], 'description' => 'Order 12'];
		$call = new PaymentCall(method: 'POST', url: 'https://api.mollie.com/v2/payments', json: $body);

		$this->assertSame(expected: 'POST', actual: $call->method);
		$this->assertSame(expected: 'https://api.mollie.com/v2/payments', actual: $call->url);
		$this->assertSame(expected: $body, actual: $call->json);
	}//end testACallKeepsItsMethodUrlAndBody()

	/**
	 * A call without a body sends none: the body is null, not an empty array.
	 *
	 * @return void
	 */
	public function testACallWithoutABodySendsNone(): void {
		$call = new PaymentCall(method: 'GET', url: 'https://api.mollie.com/v2/payments/tr_1');

		$this->assertNull(actual: $call->json);
	}//end testACallWithoutABodySendsNone()

	/**
	 * An empty body is kept as an empty body, distinct from no body.
	 *
	 * @return void
	 */
	public function testAnEmptyBodyIsKeptAsAnEmptyBody(): void {
		$call = new PaymentCall(method: 'PATCH', url: 'https://api.mollie.com/v2/payments/tr_1', json: []);

		$this->assertSame(expected: [], actual: $call->json);
	}//end testAnEmptyBodyIsKeptAsAnEmptyBody()

	/**
	 * The three fields are read-only, so a provider cannot change a call while it dispatches it.
	 *
	 * @return void
	 */
	public function testTheFieldsAreReadOnly(): void {
		foreach (['method', 'url', 'json'] as $field) {
			$this->assertTrue(condition: (new ReflectionProperty(PaymentCall::class, $field))->isReadOnly(), message: $field);
		}
	}//end testTheFieldsAreReadOnly()
}//end class
