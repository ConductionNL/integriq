<?php

/**
 * Unit tests for PushDelivery: one push attempt's message, subscription and request.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service\Event
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @link https://www.conduction.nl
 *
 * @spec openspec/specs/events-cloudevents/spec.md#requirement-push-delivery-with-status-tracking-and-retry-sweep-req-002
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\Event;

use OCA\Integriq\Service\Event\PushDelivery;
use OCA\OpenRegister\Db\ObjectEntity;
use PHPUnit\Framework\TestCase;

/**
 * An attempt starts with its message, empty request parts, an undecided signature and its start time.
 */
final class PushDeliveryTest extends TestCase {

	/**
	 * The message is kept and every request part starts empty or undecided.
	 *
	 * @return void
	 */
	public function testStartsWithItsMessageAndEmptyRequestParts(): void {
		$message = new ObjectEntity();

		$delivery = new PushDelivery(message: $message, trace: null);

		$this->assertSame(expected: $message, actual: $delivery->message);
		$this->assertNull(actual: $delivery->trace);
		$this->assertSame(expected: [], actual: $delivery->messageData);
		$this->assertSame(expected: [], actual: $delivery->subscriptionData);
		$this->assertFalse(condition: $delivery->rawBody);
		$this->assertSame(expected: [], actual: $delivery->headers);
		$this->assertNull(actual: $delivery->signed);
	}//end testStartsWithItsMessageAndEmptyRequestParts()

	/**
	 * The start time is taken when the attempt is created, not later.
	 *
	 * @return void
	 */
	public function testTheStartTimeIsTakenAtCreation(): void {
		$before   = microtime(as_float: true);
		$delivery = new PushDelivery(message: new ObjectEntity(), trace: null);
		$after    = microtime(as_float: true);

		$this->assertGreaterThanOrEqual(expected: $before, actual: $delivery->startedAt);
		$this->assertLessThanOrEqual(expected: $after, actual: $delivery->startedAt);
	}//end testTheStartTimeIsTakenAtCreation()

	/**
	 * The stages fill the request parts in as they go.
	 *
	 * @return void
	 */
	public function testTheStagesCanFillInTheRequest(): void {
		$delivery = new PushDelivery(message: new ObjectEntity(), trace: null);

		$delivery->messageData      = ['id' => 'm1'];
		$delivery->subscriptionData = ['url' => 'https://example.test/hook'];
		$delivery->rawBody          = '{"id":"m1"}';
		$delivery->headers          = ['Content-Type' => 'application/json'];
		$delivery->signed           = true;

		$this->assertSame(expected: ['id' => 'm1'], actual: $delivery->messageData);
		$this->assertSame(expected: 'https://example.test/hook', actual: $delivery->subscriptionData['url']);
		$this->assertSame(expected: '{"id":"m1"}', actual: $delivery->rawBody);
		$this->assertSame(expected: ['Content-Type' => 'application/json'], actual: $delivery->headers);
		$this->assertTrue(condition: $delivery->signed);
	}//end testTheStagesCanFillInTheRequest()

	/**
	 * The message and the start time are fixed once the attempt exists.
	 *
	 * @return void
	 */
	public function testTheMessageAndStartTimeAreReadOnly(): void {
		$delivery = new PushDelivery(message: new ObjectEntity(), trace: null);

		$this->expectException(exception: \Error::class);
		$delivery->startedAt = 0.0;
	}//end testTheMessageAndStartTimeAreReadOnly()
}//end class
