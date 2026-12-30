<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 */

namespace OCA\Integriq\Tests\Unit\Event;

use OCA\Integriq\Event\MappingExecutionRequestedEvent;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(\OCA\Integriq\Event\MappingExecutionRequestedEvent::class)]
final class MappingExecutionRequestedEventTest extends TestCase {

	public function testItCarriesTheCorrelationId(): void {
		$event = new MappingExecutionRequestedEvent(mappingSlug: 'woo', input: [], sourceApp: 'opencatalogi', correlationId: 'corr-2');
		$this->assertSame('corr-2', $event->getCorrelationId());
	}
}
