<?php

/**
 * Integriq: a saved or deleted mailbox source rewrites the mail_message read rules.
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @category EventListener
 * @package  OCA\Integriq\EventListener
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git-id>
 *
 * @link https://conduction.nl
 *
 * @spec openspec/specs/mail-intake/spec.md#requirement-a-mailbox-s-handler-group-reads-that-mailbox-s-mail-req-mail-010
 */

declare(strict_types=1);

namespace OCA\Integriq\EventListener;

use OCA\Integriq\Service\Mail\MailHandlerAccess;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Event\ObjectCreatedEvent;
use OCA\OpenRegister\Event\ObjectDeletedEvent;
use OCA\OpenRegister\Event\ObjectUpdatedEvent;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;

/**
 * Rewrites the handler groups' read rules when a mailbox source changes.
 *
 * @template-implements IEventListener<Event>
 *
 * @spec openspec/specs/mail-intake/spec.md#requirement-a-mailbox-s-handler-group-reads-that-mailbox-s-mail-req-mail-010
 */
class MailHandlerAccessListener implements IEventListener {

	/**
	 * Constructor.
	 *
	 * @param MailHandlerAccess $access Writes the rules.
	 */
	public function __construct(
		private readonly MailHandlerAccess $access,
	) {
	}//end __construct()

	/**
	 * Rewrite the rules when a mailbox source is created, updated or deleted.
	 *
	 * An update that turns a mailbox into another type also rewrites, so its rule goes.
	 *
	 * @param Event $event The object event.
	 *
	 * @return void
	 */
	public function handle(Event $event): void {
		$objects = match (true) {
			$event instanceof ObjectCreatedEvent, $event instanceof ObjectDeletedEvent => [$event->getObject()],
			$event instanceof ObjectUpdatedEvent => [$event->getNewObject(), $event->getOldObject()],
			default => [],
		};

		foreach ($objects as $object) {
			if ($object instanceof ObjectEntity && MailHandlerAccess::isMailboxSource(object: (array)$object->getObject()) === true) {
				$this->access->apply();
				return;
			}
		}
	}//end handle()
}//end class
