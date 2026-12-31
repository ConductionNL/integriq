<?php
/**
 * The single payment command: what a sibling app asks for and how integriq answers it.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Event
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @spec openspec/specs/live-payment-providers/spec.md#requirement-a-sibling-app-creates-a-payment-through-a-typed-command-req-lpp-007
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Event;

use OCA\Integriq\Event\PaymentRequestedEvent;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * The payment request, its optional parts and the answer slots.
 */
#[CoversClass(\OCA\Integriq\Event\PaymentRequestedEvent::class)]
class PaymentRequestedEventTest extends TestCase {

	/**
	 * A request carries what the caller sent, and the optional parts default to empty.
	 *
	 * @return void
	 */
	public function testARequestCarriesWhatTheCallerSentWithEmptyDefaults(): void {
		$event = new PaymentRequestedEvent(
			sourceApp: 'shillinq',
			subjectRef: 'INV-7',
			amountValue: '12.50',
			amountCurrency: 'EUR',
			description: 'Invoice 7',
			redirectUrl: 'https://example.test/back'
		);

		$this->assertSame(expected: 'shillinq', actual: $event->getSourceApp());
		$this->assertSame(expected: 'INV-7', actual: $event->getSubjectRef());
		$this->assertSame(expected: '12.50', actual: $event->getAmountValue());
		$this->assertSame(expected: 'EUR', actual: $event->getAmountCurrency());
		$this->assertSame(expected: 'Invoice 7', actual: $event->getDescription());
		$this->assertSame(expected: 'https://example.test/back', actual: $event->getRedirectUrl());
		$this->assertNull(actual: $event->getMethod());
		$this->assertNull(actual: $event->getTerminalId());
		$this->assertNull(actual: $event->getSourceSlug());
		$this->assertSame(expected: [], actual: $event->getMetadata());
		$this->assertSame(expected: '', actual: $event->getCorrelationId());
	}//end testARequestCarriesWhatTheCallerSentWithEmptyDefaults()

	/**
	 * The optional method, terminal, source, metadata and correlation id come back as given.
	 *
	 * @return void
	 */
	public function testTheOptionalPartsComeBackAsGiven(): void {
		$event = new PaymentRequestedEvent(
			sourceApp: 'shillinq',
			subjectRef: 'INV-7',
			amountValue: '12.50',
			amountCurrency: 'EUR',
			description: 'Invoice 7',
			redirectUrl: 'https://example.test/back',
			method: 'ideal',
			terminalId: 'T-1',
			sourceSlug: 'mollie',
			metadata: ['order' => '7'],
			correlationId: 'corr-1'
		);

		$this->assertSame(expected: 'ideal', actual: $event->getMethod());
		$this->assertSame(expected: 'T-1', actual: $event->getTerminalId());
		$this->assertSame(expected: 'mollie', actual: $event->getSourceSlug());
		$this->assertSame(expected: ['order' => '7'], actual: $event->getMetadata());
		$this->assertSame(expected: 'corr-1', actual: $event->getCorrelationId());
	}//end testTheOptionalPartsComeBackAsGiven()

	/**
	 * Before an answer the request is unhandled with no result and no refusal.
	 *
	 * @return void
	 */
	public function testAnUnansweredRequestIsUnhandled(): void {
		$event = new PaymentRequestedEvent('shillinq', 'INV-7', '1.00', 'EUR', 'x', 'https://example.test');

		$this->assertFalse(condition: $event->isHandled());
		$this->assertNull(actual: $event->getResult());
		$this->assertNull(actual: $event->getRefusal());
	}//end testAnUnansweredRequestIsUnhandled()

	/**
	 * A result is stored with its five fields and the handled flag is set separately.
	 *
	 * @return void
	 */
	public function testAResultCarriesItsFieldsAndHandledIsSetSeparately(): void {
		$event = new PaymentRequestedEvent('shillinq', 'INV-7', '1.00', 'EUR', 'x', 'https://example.test');

		$event->setResult('pi-1', 'tr_1', 'https://pay.test/c/1', 'open', false);
		$event->setHandled(true);

		$this->assertTrue(condition: $event->isHandled());
		$this->assertSame(
			expected: [
				'paymentIntentId'   => 'pi-1',
				'providerPaymentId' => 'tr_1',
				'checkoutUrl'       => 'https://pay.test/c/1',
				'paymentStatus'     => 'open',
				'dormant'           => false,
			],
			actual: $event->getResult()
		);
	}//end testAResultCarriesItsFieldsAndHandledIsSetSeparately()

	/**
	 * A refusal stores its code and reason, and every code it may use is a declared one.
	 *
	 * @return void
	 */
	public function testARefusalStoresCodeAndReason(): void {
		$event = new PaymentRequestedEvent('shillinq', 'INV-7', '1.00', 'EUR', 'x', 'https://example.test');

		$event->setRefusal('No payment source is enabled', 'no-source');

		$this->assertSame(
			expected: ['code' => 'no-source', 'reason' => 'No payment source is enabled'],
			actual: $event->getRefusal()
		);
		$this->assertContains(needle: 'no-source', haystack: PaymentRequestedEvent::REFUSAL_CODES);
		$this->assertSame(
			expected: ['invalid', 'no-source', 'provider-error', 'unsupported'],
			actual: PaymentRequestedEvent::REFUSAL_CODES
		);
	}//end testARefusalStoresCodeAndReason()
}//end class
