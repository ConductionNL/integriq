<?php

/**
 * Unit tests for the push delivery, target write and digital post send holders.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @spec openspec/specs/digital-post-adapter/spec.md
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service;

use OCA\Integriq\Event\DigitalPostSendRequestedEvent;
use OCA\Integriq\Service\DigitalPost\DigitalPostSend;
use OCA\Integriq\Service\Event\PushDelivery;
use OCA\Integriq\Service\Synchronization\TargetWrite;
use OCA\OpenRegister\Db\ObjectEntity;
use PHPUnit\Framework\TestCase;

/**
 * Tests the delivery holders start in the state their services expect and keep what is written.
 */
class DeliveryHoldersTest extends TestCase
{
	/**
	 * A push delivery starts with nothing signed or sent and stamps its start time.
	 *
	 * @return void
	 */
	public function testPushDeliveryStartsEmptyAndStampsItsStart(): void
	{
		$before  = microtime(true);
		$message = new ObjectEntity();
		$message->setUuid('msg-1');

		$delivery = new PushDelivery(message: $message, trace: null);
		$after    = microtime(true);

		self::assertSame($message, $delivery->message);
		self::assertNull($delivery->trace);
		self::assertSame([], $delivery->messageData);
		self::assertSame([], $delivery->subscriptionData);
		self::assertFalse($delivery->rawBody);
		self::assertSame([], $delivery->headers);
		self::assertNull($delivery->signed);
		self::assertGreaterThanOrEqual($before, $delivery->startedAt);
		self::assertLessThanOrEqual($after, $delivery->startedAt);
	}//end testPushDeliveryStartsEmptyAndStampsItsStart()

	/**
	 * The body, headers and signed flag a service writes are kept.
	 *
	 * @return void
	 */
	public function testPushDeliveryKeepsWhatIsWritten(): void
	{
		$delivery = new PushDelivery(message: new ObjectEntity(), trace: null);

		$delivery->rawBody = '{"a":1}';
		$delivery->headers = ['X-Signature' => 'abc'];
		$delivery->signed  = true;

		self::assertSame('{"a":1}', $delivery->rawBody);
		self::assertSame(['X-Signature' => 'abc'], $delivery->headers);
		self::assertTrue($delivery->signed);
	}//end testPushDeliveryKeepsWhatIsWritten()

	/**
	 * A target write starts with empty arrays, an empty endpoint and no target id.
	 *
	 * @return void
	 */
	public function testTargetWriteStartsEmpty(): void
	{
		$write = new TargetWrite();

		self::assertSame([], $write->synchronization);
		self::assertSame([], $write->contract);
		self::assertSame('', $write->endpoint);
		self::assertSame([], $write->object);
		self::assertNull($write->trace);
		self::assertSame([], $write->target);
		self::assertSame([], $write->targetConfig);
		self::assertNull($write->targetId);
	}//end testTargetWriteStartsEmpty()

	/**
	 * The target id of a write may be a string or a number and is kept as written.
	 *
	 * @return void
	 */
	public function testTargetWriteKeepsTheTargetIdAsWritten(): void
	{
		$write = new TargetWrite();
		$write->endpoint = '/api/x';
		$write->targetId = 17;

		self::assertSame('/api/x', $write->endpoint);
		self::assertSame(17, $write->targetId);
	}//end testTargetWriteKeepsTheTargetIdAsWritten()

	/**
	 * A digital post send takes its provider id from the configuration, as a string.
	 *
	 * @return void
	 */
	public function testDigitalPostSendReadsTheProviderIdFromItsConfig(): void
	{
		$event = new DigitalPostSendRequestedEvent(
			sourceApp: 'integriq',
			sourceId: 's-1',
			recipient: 'r',
			subject: 'Hello',
			body: 'Body'
		);

		$send = new DigitalPostSend(event: $event, config: ['providerId' => 12]);

		self::assertSame($event, $send->event);
		self::assertSame('12', $send->providerId);
		self::assertSame([], $send->decision);
		self::assertSame('', $send->body);
		self::assertSame([], $send->message);
		self::assertSame('', $send->messageId);
		self::assertNull($send->logRow);
	}//end testDigitalPostSendReadsTheProviderIdFromItsConfig()

	/**
	 * Without a provider id in the configuration, the provider id is empty.
	 *
	 * @return void
	 */
	public function testDigitalPostSendWithoutProviderIdIsEmpty(): void
	{
		$event = new DigitalPostSendRequestedEvent(
			sourceApp: 'integriq',
			sourceId: 's-2',
			recipient: 'r',
			subject: 'Hello',
			body: 'Body'
		);

		$send = new DigitalPostSend(event: $event, config: []);

		self::assertSame('', $send->providerId);
	}//end testDigitalPostSendWithoutProviderIdIsEmpty()
}//end class
