<?php

/**
 * Tests for MailHandlerAccessListener: a mailbox source change rewrites the handler groups' rules.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\EventListener
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @link https://www.Integriq.nl
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\EventListener;

use OCA\Integriq\EventListener\MailHandlerAccessListener;
use OCA\Integriq\Service\Mail\MailHandlerAccess;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Event\ObjectCreatedEvent;
use OCA\OpenRegister\Event\ObjectDeletedEvent;
use OCA\OpenRegister\Event\ObjectUpdatedEvent;
use OCP\EventDispatcher\Event;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 *
 * @spec openspec/specs/mail-intake/spec.md#requirement-a-mailbox-s-handler-group-reads-that-mailbox-s-mail-req-mail-011
 */
#[CoversClass(\OCA\Integriq\EventListener\MailHandlerAccessListener::class)]
class MailHandlerAccessListenerTest extends TestCase {

	/**
	 * An object of the given type.
	 *
	 * @param string $type The source type.
	 *
	 * @return ObjectEntity
	 */
	private function object(string $type): ObjectEntity {
		$entity = new ObjectEntity();
		$entity->setObject(['type' => $type]);
		return $entity;
	}//end object()

	/**
	 * The listener with an access double expecting the given number of applies.
	 *
	 * @param int $applies How often apply() runs.
	 *
	 * @return MailHandlerAccessListener
	 */
	private function listener(int $applies): MailHandlerAccessListener {
		// Only apply() is doubled: the mailbox check is the real one.
		$access = $this->getMockBuilder(MailHandlerAccess::class)->disableOriginalConstructor()->onlyMethods(['apply'])->getMock();
		$access->expects($this->exactly($applies))->method('apply')->willReturn(true);
		return new MailHandlerAccessListener(access: $access);
	}//end listener()

	/**
	 * Creating or deleting a mailbox source rewrites the rules once.
	 *
	 * @return void
	 */
	public function testCreatedAndDeletedMailboxRewrite(): void {
		$this->listener(1)->handle(new ObjectCreatedEvent($this->object('mailbox')));
		$this->listener(1)->handle(new ObjectDeletedEvent($this->object('mailbox')));
	}//end testCreatedAndDeletedMailboxRewrite()

	/**
	 * An update that turns a mailbox into another type rewrites too, and only once when both are mailboxes.
	 *
	 * @return void
	 */
	public function testUpdatedMailboxRewritesOnce(): void {
		$this->listener(1)->handle(new ObjectUpdatedEvent($this->object('api'), $this->object('mailbox')));
		$this->listener(1)->handle(new ObjectUpdatedEvent($this->object('mailbox'), $this->object('mailbox')));
	}//end testUpdatedMailboxRewritesOnce()

	/**
	 * Another source type, a missing old object or an unrelated event rewrites nothing.
	 *
	 * @return void
	 */
	public function testOtherObjectsAndEventsAreIgnored(): void {
		$this->listener(0)->handle(new ObjectCreatedEvent($this->object('api')));
		$this->listener(0)->handle(new ObjectUpdatedEvent($this->object('api'), null));
		$this->listener(0)->handle(new Event());
	}//end testOtherObjectsAndEventsAreIgnored()
}//end class
