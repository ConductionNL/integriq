<?php

/**
 * Unit tests for the abstract StufEnvelopeReceivedEvent contract, through
 * its StufProviderRequestReceivedEvent subclass: the carried source app and
 * raw XML, and the first-answer-wins hand-off to the dispatching controller.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Event
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Event;

use OCA\Integriq\Event\StufProviderRequestReceivedEvent;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(\OCA\Integriq\Event\StufEnvelopeReceivedEvent::class)]
class StufEnvelopeReceivedEventTest extends TestCase {

	public function testCarriesTheSourceAppAndRawXml(): void {
		$event = new StufProviderRequestReceivedEvent('zaken', '<a/>', 'src', 'svc');

		$this->assertSame('zaken', $event->getSourceApp());
		$this->assertSame('<a/>', $event->getRawXml());
	}

	public function testIsNotHandledUntilAnswered(): void {
		$event = new StufProviderRequestReceivedEvent('zaken', '<a/>', 'src', 'svc');

		$this->assertFalse($event->isHandled());
		$this->assertNull($event->getStatusCode());
		$this->assertSame('', $event->getBody());
	}

	public function testAnswerMarksHandledAndKeepsStatusAndBody(): void {
		$event = new StufProviderRequestReceivedEvent('zaken', '<a/>', 'src', 'svc');
		$event->answer(202, '<ok/>');

		$this->assertTrue($event->isHandled());
		$this->assertSame(202, $event->getStatusCode());
		$this->assertSame('<ok/>', $event->getBody());
	}

	public function testAnAnswerOfZeroStillCountsAsHandled(): void {
		$event = new StufProviderRequestReceivedEvent('zaken', '<a/>', 'src', 'svc');
		$event->answer(0, '');

		$this->assertTrue($event->isHandled());
		$this->assertSame(0, $event->getStatusCode());
	}

	public function testALaterAnswerReplacesTheEarlierOne(): void {
		$event = new StufProviderRequestReceivedEvent('zaken', '<a/>', 'src', 'svc');
		$event->answer(200, 'first');
		$event->answer(500, 'second');

		$this->assertSame(500, $event->getStatusCode());
		$this->assertSame('second', $event->getBody());
	}
}
