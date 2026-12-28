<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 */

namespace OCA\Integriq\Tests\Unit\Event;

use OCA\Integriq\Event\ConnectionCallRequestedEvent;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(\OCA\Integriq\Event\ConnectionCallRequestedEvent::class)]
final class ConnectionCallRequestedEventTest extends TestCase {

	public function testItCarriesTheCorrelationId(): void {
		$event = new ConnectionCallRequestedEvent(sourceApp: 'pipelinq', connectionKey: 'rdw', correlationId: 'corr-1');
		$this->assertSame('corr-1', $event->getCorrelationId());
	}

	public function testTheCorrelationIdDefaultsToEmpty(): void {
		$this->assertSame('', (new ConnectionCallRequestedEvent(sourceApp: 'a', connectionKey: 'b'))->getCorrelationId());
	}
}
