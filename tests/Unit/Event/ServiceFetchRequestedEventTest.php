<?php

/**
 * The service-fetch request event carries the answer or the refusal.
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
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Event;

use OCA\Integriq\Event\ServiceFetchRequestedEvent;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * Outputs and refusal replace each other.
 */
#[CoversClass(ServiceFetchRequestedEvent::class)]
class ServiceFetchRequestedEventTest extends TestCase {

	/**
	 * An unanswered request has neither outputs nor refusal.
	 *
	 * @return void
	 */
	public function testAnUnansweredRequestHasNoResult(): void {
		$event = new ServiceFetchRequestedEvent(app: 'pipelinq', fetch: 'brp-adres', inputs: ['bsn' => '1']);

		$this->assertSame('pipelinq', $event->getApp());
		$this->assertSame('brp-adres', $event->getFetch());
		$this->assertSame(['bsn' => '1'], $event->getInputs());
		$this->assertFalse($event->isHandled());
		$this->assertNull($event->getResult());
		$this->assertNull($event->getOutputs());
		$this->assertNull($event->getRefusalDetail());
	}//end testAnUnansweredRequestHasNoResult()

	/**
	 * A refusal after outputs clears the outputs and keeps the detail; outputs after a refusal clear it.
	 *
	 * @return void
	 */
	public function testOutputsAndRefusalReplaceEachOther(): void {
		$event = new ServiceFetchRequestedEvent(app: 'pipelinq', fetch: 'brp-adres');

		$event->setOutputs(outputs: ['straat' => 'Dorpsstraat'], fetchedAt: '2026-12-09T10:00:00+00:00');
		$this->assertSame(['straat' => 'Dorpsstraat'], $event->getOutputs());
		$this->assertTrue($event->isHandled());

		$event->refuse(refusal: 'source-unavailable', detail: 'timeout');
		$this->assertNull($event->getOutputs());
		$this->assertSame('source-unavailable', $event->getRefusal());
		$this->assertSame('timeout', $event->getRefusalDetail());
		$this->assertSame(['ok' => false, 'refusal' => 'source-unavailable', 'detail' => 'timeout'], $event->getResult());

		$event->setOutputs(outputs: ['straat' => 'Kerkweg'], fetchedAt: '2026-12-09T11:00:00+00:00');
		$this->assertNull($event->getRefusalDetail());
		$this->assertSame(['ok' => true, 'outputs' => ['straat' => 'Kerkweg'], 'fetchedAt' => '2026-12-09T11:00:00+00:00'], $event->getResult());
	}//end testOutputsAndRefusalReplaceEachOther()
}//end class
