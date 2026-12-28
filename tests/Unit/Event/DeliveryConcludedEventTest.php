<?php

/**
 * Unit tests for the DeliveryConcludedEvent.
 *
 * @category Test
 * @package  OCA\Integriq\Tests
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Event;

use OCA\Integriq\Event\DeliveryConcludedEvent;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(\OCA\Integriq\Event\DeliveryConcludedEvent::class)]
final class DeliveryConcludedEventTest extends TestCase {

	/**
	 * Every constructor value is read back unchanged, the conclusion time included.
	 *
	 * @return void
	 */
	public function testEveryValueIsReadBack(): void {
		$event = new DeliveryConcludedEvent(
			sourceApp: 'dossiq',
			correlationId: 'corr-1',
			subjectId: 'subj-1',
			channel: 'email',
			status: DeliveryConcludedEvent::STATUS_ABANDONED,
			eventId: 'evt-1',
			messageId: 'msg-1',
			attempts: 3,
			error: 'timeout',
			concludedAt: '2026-12-08T10:00:00+00:00',
		);

		$this->assertSame('dossiq', $event->getSourceApp());
		$this->assertSame('corr-1', $event->getCorrelationId());
		$this->assertSame('subj-1', $event->getSubjectId());
		$this->assertSame('email', $event->getChannel());
		$this->assertSame(DeliveryConcludedEvent::STATUS_ABANDONED, $event->getStatus());
		$this->assertSame('evt-1', $event->getEventId());
		$this->assertSame('msg-1', $event->getMessageId());
		$this->assertSame(3, $event->getAttempts());
		$this->assertSame('timeout', $event->getError());
		$this->assertSame('2026-12-08T10:00:00+00:00', $event->getConcludedAt());

	}//end testEveryValueIsReadBack()
}//end class
