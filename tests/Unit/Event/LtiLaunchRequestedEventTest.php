<?php

/**
 * Integriq — LtiLaunchRequestedEvent tests.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Event
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * @link https://www.integriq.nl
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Event;

use OCA\Integriq\Event\LtiLaunchRequestedEvent;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * LtiLaunchRequestedEvent.
 */
#[CoversClass(\OCA\Integriq\Event\LtiLaunchRequestedEvent::class)]
class LtiLaunchRequestedEventTest extends TestCase {
	/**
	 * The event answers the app that asked.
	 *
	 * @return void
	 */
	public function testItNamesTheSourceApp(): void {
		$event = new LtiLaunchRequestedEvent(sourceApp: 'learniq', placementId: 'p-1', deploymentUuid: 'd-1', userId: 'alice');

		$this->assertSame('learniq', $event->getSourceApp());
		$this->assertSame('p-1', $event->getPlacementId());
		$this->assertFalse($event->isHandled());
	}//end testItNamesTheSourceApp()
}//end class
