<?php

/**
 * Unit tests for IntakeMessageAssignedEvent: the command a handler sends to
 * the app that owns the picked case.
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
 * @spec openspec/specs/intake-channels/spec.md#requirement-a-handler-works-a-message-from-the-shared-inbox-req-ic-021
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Event;

use OCA\Integriq\Event\IntakeMessageAssignedEvent;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * The event carries the message, the case and the uuid, and records whether a listener took it in.
 */
#[CoversClass(IntakeMessageAssignedEvent::class)]
class IntakeMessageAssignedEventTest extends TestCase {

	/**
	 * The event hands back what it was built with.
	 *
	 * @return void
	 */
	public function testItCarriesTheMessageTheCaseAndTheUuid(): void {
		$message = ['text' => 'Hallo', 'assignedBy' => 'alice', 'assignedAt' => '2026-12-01T10:00:00+01:00'];
		$event = new IntakeMessageAssignedEvent($message, 'ZAAK-42', 'msg-uuid-1');

		$this->assertSame($message, $event->getMessage());
		$this->assertSame('ZAAK-42', $event->getCaseRef());
		$this->assertSame('msg-uuid-1', $event->getMessageUuid());
	}//end testItCarriesTheMessageTheCaseAndTheUuid()

	/**
	 * Attachments come before media, and anything that is not a file record is left out.
	 *
	 * @return void
	 */
	public function testAttachmentsComeBeforeMediaAndNonRecordsAreDropped(): void {
		$event = new IntakeMessageAssignedEvent(
			[
				'media' => [['name' => 'clip.mp4'], 'not-a-file'],
				'attachments' => [['name' => 'a.pdf'], 7, ['name' => 'b.pdf']],
			],
			'ZAAK-42',
			'msg-uuid-1'
		);

		$this->assertSame(
			[['name' => 'a.pdf'], ['name' => 'b.pdf'], ['name' => 'clip.mp4']],
			$event->getAttachments()
		);
	}//end testAttachmentsComeBeforeMediaAndNonRecordsAreDropped()

	/**
	 * A message without files has no attachments.
	 *
	 * @return void
	 */
	public function testAMessageWithoutFilesHasNoAttachments(): void {
		$event = new IntakeMessageAssignedEvent(['text' => 'Hallo', 'attachments' => null], 'ZAAK-42', 'msg-uuid-1');

		$this->assertSame([], $event->getAttachments());
	}//end testAMessageWithoutFilesHasNoAttachments()

	/**
	 * The event is not linked until a listener answers.
	 *
	 * @return void
	 */
	public function testItIsLinkedOnlyOnceAListenerAnswers(): void {
		$event = new IntakeMessageAssignedEvent([], 'ZAAK-42', 'msg-uuid-1');

		$this->assertFalse($event->isLinked());
		$event->markLinked();
		$this->assertTrue($event->isLinked());
	}//end testItIsLinkedOnlyOnceAListenerAnswers()
}//end class
