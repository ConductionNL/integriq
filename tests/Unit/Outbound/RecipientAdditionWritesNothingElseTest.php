<?php

/**
 * Unit test: a message with a one-off addition writes nothing but its own record.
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
 * @spec openspec/specs/message-recipient-selection/spec.md#requirement-an-addition-applies-to-one-message-only-req-mrs-002
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Outbound;

use OCA\Integriq\Outbound\BodyRedactor;
use OCA\Integriq\Outbound\ChannelReportingCapabilities;
use OCA\Integriq\Outbound\MessageRecorder;
use OCA\Integriq\Outbound\RecipientResolver;
use OCA\Integriq\Tests\Helpers\ObjectServiceMockBuilder;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectSaveOptions;
use OCP\IL10N;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * Resolving, recording and handing over a message with an addition touches
 * only that message's own outbound_message record.
 */
#[CoversClass(\OCA\Integriq\Outbound\RecipientResolver::class)]
#[CoversClass(\OCA\Integriq\Outbound\MessageRecorder::class)]
class RecipientAdditionWritesNothingElseTest extends TestCase {

	/**
	 * A send with an added gemachtigde writes only the outbound_message record:
	 * no standing list, party record or subject is saved or deleted, and the
	 * caller's standing list comes back unchanged.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/message-recipient-selection/spec.md#scenario-nothing-outside-the-message-is-written
	 */
	public function testASendWithAnAdditionWritesOnlyItsOwnRecord(): void {
		$writes = [];
		$stored = [];
		$objects = ObjectServiceMockBuilder::make($this);
		$objects->expects($this->never())->method('deleteObject');
		$objects->method('saveObject')->willReturnCallback(
			function (array $object, ObjectSaveOptions $options) use (&$writes, &$stored) {
				$writes[] = [$options->target->register, $options->target->schema, $options->uuid];
				$stored = $object;
				return ObjectServiceMockBuilder::objectEntity($this, $object, 'message-uuid');
			}
		);
		$objects->method('find')->willReturnCallback(
			function () use (&$stored) {
				return ObjectServiceMockBuilder::objectEntity($this, $stored, 'message-uuid');
			}
		);

		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnArgument(0);
		$decision = [
			'standing' => [['address' => 'aanvrager@example.org', 'name' => 'Aanvrager']],
			'added' => [['address' => 'gemachtigde@example.org', 'name' => 'Gemachtigde']],
		];
		$asGiven = $decision;

		$selection = (new RecipientResolver($l10n))->resolve($decision, 'behandelaar');
		$recorder = new MessageRecorder($objects, new BodyRedactor(), new ChannelReportingCapabilities());
		$recorder->start(
			subjectRef: 'zaak-1',
			channel: 'email',
			subject: 'Beschikking',
			body: 'Uw beschikking',
			recipients: $selection['resolved'],
			options: ['recipientSelection' => $selection]
		);
		foreach (array_column($selection['resolved'], 'address') as $address) {
			$recorder->handedOver('message-uuid', $address, 'MAIL-' . $address);
		}

		$this->assertSame(['aanvrager@example.org', 'gemachtigde@example.org'], array_column($stored['recipients'], 'address'));
		$this->assertSame(MessageRecorder::STATUS_SENT, $stored['status']);
		$this->assertCount(3, $writes);
		foreach ($writes as [$register, $schema]) {
			$this->assertSame([MessageRecorder::REGISTER, MessageRecorder::SCHEMA], [$register, $schema]);
		}

		$this->assertSame(['message-uuid', 'message-uuid'], array_column(array_slice($writes, 1), 2));
		$this->assertSame($asGiven, $decision);

	}//end testASendWithAnAdditionWritesOnlyItsOwnRecord()
}//end class
