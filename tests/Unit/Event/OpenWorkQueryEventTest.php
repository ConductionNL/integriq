<?php

/**
 * Unit tests for the OpenWorkQueryEvent.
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

use OCA\Integriq\Event\OpenWorkQueryEvent;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(\OCA\Integriq\Event\OpenWorkQueryEvent::class)]
final class OpenWorkQueryEventTest extends TestCase {

	/**
	 * The event carries the account it asks about, and starts unanswered.
	 *
	 * @return void
	 */
	public function testTheEventCarriesTheAccountId(): void {
		$event = new OpenWorkQueryEvent(userId: 'leaver');

		$this->assertSame('leaver', $event->getUserId());
		$this->assertSame([], $event->getAnswers());

	}//end testTheEventCarriesTheAccountId()
}//end class
