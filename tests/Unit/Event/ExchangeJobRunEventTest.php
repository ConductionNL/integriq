<?php

/**
 * Unit tests for the abstract ExchangeJobRunEvent payload, through its
 * ExchangeRecordsReceivedEvent subclass: every constructor value is
 * readable back and the optional owner reference and scope default empty.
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

use OCA\Integriq\Event\ExchangeRecordsReceivedEvent;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(\OCA\Integriq\Event\ExchangeJobRunEvent::class)]
class ExchangeJobRunEventTest extends TestCase {

	public function testExposesEveryConstructorValue(): void {
		$event = new ExchangeRecordsReceivedEvent(
			jobId: 'job-1',
			ownerApp: 'dossiq',
			target: 'crm',
			direction: 'in',
			ownerRef: 'ref-9',
			scope: ['register' => 'r1'],
		);

		$this->assertSame('job-1', $event->getJobId());
		$this->assertSame('dossiq', $event->getOwnerApp());
		$this->assertSame('crm', $event->getTarget());
		$this->assertSame('in', $event->getDirection());
		$this->assertSame('ref-9', $event->getOwnerRef());
		$this->assertSame(['register' => 'r1'], $event->getScope());
	}

	public function testOwnerRefAndScopeDefaultToEmpty(): void {
		$event = new ExchangeRecordsReceivedEvent('job-2', 'dossiq', 'crm', 'out');

		$this->assertSame('', $event->getOwnerRef());
		$this->assertSame([], $event->getScope());
	}
}
