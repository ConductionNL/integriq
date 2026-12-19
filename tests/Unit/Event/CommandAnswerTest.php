<?php

/**
 * Unit tests for the CommandAnswer trait: how a command event is answered or refused.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Event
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

use OCA\Integriq\Event\CommandAnswer;
use PHPUnit\Framework\TestCase;

/**
 * An answer and a refusal exclude each other; the last one wins.
 */
class CommandAnswerTest extends TestCase {

	/**
	 * An event using the trait, with answer() made callable.
	 *
	 * @return object The event.
	 */
	private function event(): object {
		return new class {
			use CommandAnswer;

			public function answerWith(array $result): void {
				$this->answer(result: $result);
			}
		};

	}//end event()

	public function testAnUnansweredEventIsNotHandled(): void {
		$event = $this->event();
		$this->assertFalse($event->isHandled());
		$this->assertNull($event->getResult());
		$this->assertNull($event->getRefusal());

	}//end testAnUnansweredEventIsNotHandled()

	public function testAnAnswerHandlesTheEvent(): void {
		$event = $this->event();
		$event->answerWith(['id' => 'x']);
		$this->assertTrue($event->isHandled());
		$this->assertSame(['id' => 'x'], $event->getResult());
		$this->assertNull($event->getRefusal());

	}//end testAnAnswerHandlesTheEvent()

	public function testARefusalClearsAnEarlierAnswer(): void {
		$event = $this->event();
		$event->answerWith(['id' => 'x']);
		$event->refuse(code: 'forbidden', reason: 'Not yours');
		$this->assertTrue($event->isHandled());
		$this->assertNull($event->getResult());
		$this->assertSame(['code' => 'forbidden', 'reason' => 'Not yours'], $event->getRefusal());

	}//end testARefusalClearsAnEarlierAnswer()

	public function testAnAnswerClearsAnEarlierRefusal(): void {
		$event = $this->event();
		$event->refuse(code: 'busy', reason: 'Try later');
		$event->answerWith(['ok' => true]);
		$this->assertNull($event->getRefusal());
		$this->assertSame(['ok' => true], $event->getResult());

	}//end testAnAnswerClearsAnEarlierRefusal()
}//end class
