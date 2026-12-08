<?php

/**
 * Tests for the view updated-or-created listener's filtering.
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * @category Tests
 * @package  OCA\Integriq\Tests\Unit\EventListener
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://www.integriq.nl
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\EventListener;

use OCA\Integriq\EventListener\ViewUpdatedOrCreatedEventListener;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Event\ObjectCreatedEvent;
use OCA\OpenRegister\Event\ObjectUpdatedEvent;
use OCP\EventDispatcher\Event;
use PHPUnit\Framework\TestCase;

/**
 * Only an object event carrying a new object gets as far as reading it.
 *
 * @covers \OCA\Integriq\EventListener\ViewUpdatedOrCreatedEventListener
 */
class ViewUpdatedOrCreatedEventListenerTest extends TestCase {

	/**
	 * An updated object is read for its register and schema.
	 *
	 * @return void
	 */
	public function testAnUpdatedObjectIsInspected(): void {
		$object = $this->createMock(originalClassName: ObjectEntity::class);
		$object->expects($this->once())->method('getRegister')->willReturn('2');

		(new ViewUpdatedOrCreatedEventListener())->handle(new ObjectUpdatedEvent($object));

	}//end testAnUpdatedObjectIsInspected()

	/**
	 * A created event has no new object, so the object is never read.
	 *
	 * @return void
	 */
	public function testACreatedEventWithoutANewObjectIsIgnored(): void {
		$object = $this->createMock(originalClassName: ObjectEntity::class);
		$object->expects($this->never())->method('getRegister');
		$object->expects($this->never())->method('getSchema');

		(new ViewUpdatedOrCreatedEventListener())->handle(new ObjectCreatedEvent($object));

	}//end testACreatedEventWithoutANewObjectIsIgnored()

	/**
	 * Any other event is ignored before anything is read.
	 *
	 * @return void
	 */
	public function testAnUnrelatedEventIsIgnored(): void {
		$event = $this->getMockBuilder(className: Event::class)->addMethods(['getNewObject'])->getMock();
		$event->expects($this->never())->method('getNewObject');

		(new ViewUpdatedOrCreatedEventListener())->handle($event);

	}//end testAnUnrelatedEventIsIgnored()

}//end class
