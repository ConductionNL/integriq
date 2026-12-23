<?php

/**
 * Keeps a source's webhook registration state through any other write of the source.
 *
 * @category EventListener
 * @package  OCA\Integriq\EventListener
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git_id>
 *
 * @link https://www.Integriq.nl
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\EventListener;

use OCA\Integriq\Service\ConnectionStoreInterface;
use OCA\Integriq\Service\SourceWebhook\WebhookStateKeeper;
use OCA\Integriq\Service\SourceWebhook\WebhookStateWrites;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Db\RegisterMapper;
use OCA\OpenRegister\Db\SchemaMapper;
use OCA\OpenRegister\Event\ObjectUpdatingEvent;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * A source's `configuration.webhook.state` holds the provider's hook ids. A configuration
 * PATCH or a save of a stale copy would overwrite them and orphan the hooks at the provider,
 * so on OpenRegister's own save path the stored state is put back, unless the registration
 * itself is writing it.
 *
 * @spec openspec/changes/fix-webhook-registration-paths-and-refusals/specs/source-webhooks/spec.md#requirement-a-configuration-write-keeps-the-webhook-registration-state
 *
 * @template-implements IEventListener<Event>
 */
class WebhookStateGuardListener implements IEventListener {
	/**
	 * Puts the stored state back into a configuration.
	 *
	 * @var WebhookStateKeeper
	 */
	private readonly WebhookStateKeeper $keeper;

	/**
	 * Constructor.
	 *
	 * @param WebhookStateWrites $writes          The writes the registration makes.
	 * @param RegisterMapper     $registerMapper  Resolves the object's register.
	 * @param SchemaMapper       $schemaMapper    Resolves the object's schema.
	 * @param LoggerInterface    $logger          Logs a register or schema it cannot resolve.
	 */
	public function __construct(
		private readonly WebhookStateWrites $writes,
		private readonly RegisterMapper $registerMapper,
		private readonly SchemaMapper $schemaMapper,
		private readonly LoggerInterface $logger,
	) {
		$this->keeper = new WebhookStateKeeper();
	}//end __construct()

	/**
	 * Put the stored webhook state back into an updated source.
	 *
	 * @param Event $event The event.
	 *
	 * @return void
	 */
	public function handle(Event $event): void {
		if ($event instanceof ObjectUpdatingEvent === false || $event->getOldObject() === null) {
			return;
		}

		$saved = $event->getNewObject();
		$kept  = $this->keeper->kept(stored: (array) $event->getOldObject()->getObject(), saved: (array) $saved->getObject());
		if ($kept === null || $this->writes->allows(uuid: (string) $saved->getUuid()) === true || $this->isSource(object: $saved) === false) {
			return;
		}

		$event->setModifiedData(['configuration' => $kept]);
	}//end handle()

	/**
	 * Whether the object is one of integriq's sources.
	 *
	 * @param ObjectEntity $object The object.
	 *
	 * @return bool
	 */
	private function isSource(ObjectEntity $object): bool {
		try {
			$register = $this->registerMapper->find($object->getRegister())->getSlug();
			$schema   = $this->schemaMapper->find($object->getSchema())->getSlug();
		} catch (Throwable $failure) {
			$this->logger->warning('[integriq] webhook state guard: could not resolve register/schema: ' . $failure->getMessage());
			return false;
		}

		return $register === ConnectionStoreInterface::REGISTER && $schema === 'source';
	}//end isSource()
}//end class
