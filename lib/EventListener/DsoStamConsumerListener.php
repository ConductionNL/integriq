<?php

/**
 * Integriq DsoStamConsumerListener.
 *
 * Refuses a second `dso-stam` consumer on OpenRegister's own create and
 * update path. One gemeente has one STAM koppeling per environment, and two
 * consumers would make "which account does the intake act as" ambiguous.
 * The Open Formulieren connection (`open-formulieren`) follows the same rule,
 * for the same reason.
 *
 * @category EventListener
 * @package  OCA\Integriq\EventListener
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @link https://conduction.nl
 *
 * @spec openspec/changes/archive/2026-11-23-dso-intake-through-an-integriq-connection/specs/consumer-management/spec.md#scenario-a-second-dso-stam-consumer-is-refused
 */

declare(strict_types=1);

namespace OCA\Integriq\EventListener;

use OCA\Integriq\Service\Intake\WebhookProfilesInterface;
use OCA\Integriq\Service\Portal\PortalConnectionInterface;
use OCA\Integriq\Service\OpenFormulieren\OpenFormulierenConnection;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Db\RegisterMapper;
use OCA\OpenRegister\Db\SchemaMapper;
use OCA\OpenRegister\Event\ObjectCreatingEvent;
use OCA\OpenRegister\Event\ObjectUpdatingEvent;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use OCP\IL10N;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * At most one dso-stam consumer per instance.
 *
 * @template-implements IEventListener<Event>
 *
 * @spec openspec/changes/archive/2026-11-23-dso-intake-through-an-integriq-connection/specs/consumer-management/spec.md#scenario-a-second-dso-stam-consumer-is-refused
 *
 * @SuppressWarnings(PHPMD.StaticAccess) WebhookProfiles is a final catalogue of pure lookups; there is nothing to inject.
 */
class DsoStamConsumerListener implements IEventListener {

	/**
	 * Constructor.
	 *
	 * @param PortalConnectionInterface   $connection     Lists the existing dso-stam consumers.
	 * @param RegisterMapper  $registerMapper Resolves the object's register slug.
	 * @param SchemaMapper    $schemaMapper   Resolves the object's schema slug.
	 * @param IL10N           $l10n           Translates the refusal.
	 * @param LoggerInterface $logger         Diagnostics.
	 * @param WebhookProfilesInterface $webhookProfiles The fixed webhook profiles.
	 *
	 * @spec openspec/changes/archive/2026-11-23-dso-intake-through-an-integriq-connection/tasks.md#task-1
	 */
	public function __construct(
		private readonly PortalConnectionInterface $connection,
		private readonly RegisterMapper $registerMapper,
		private readonly SchemaMapper $schemaMapper,
		private readonly IL10N $l10n,
		private readonly LoggerInterface $logger,
		private readonly WebhookProfilesInterface $webhookProfiles,
	) {

	}//end __construct()

	/**
	 * Refuse the save when another consumer of the same intake type already exists.
	 *
	 * @param Event $event The creating or updating event.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-11-23-dso-intake-through-an-integriq-connection/tasks.md#task-1
	 * @spec openspec/changes/archive/2026-11-17-openformulieren-intake-through-an-integriq-connection/tasks.md#task-1
	 */
	public function handle(Event $event): void {
		if (($event instanceof ObjectCreatingEvent) === false && ($event instanceof ObjectUpdatingEvent) === false) {
			return;
		}

		$entity = $this->savedObject(event: $event);
		$type = strtolower((string)($entity->getObject()['authorizationType'] ?? ''));
		$webhook = $this->webhookProfiles->forAuthorizationType(authorizationType: $type);
		$known = [PortalConnectionInterface::AUTHORIZATION_TYPE, OpenFormulierenConnection::AUTHORIZATION_TYPE];
		if ((in_array($type, $known, true) === false && $webhook === null)
			|| $this->isIntegriqConsumer(object: $entity) === false
		) {
			return;
		}

		[$code, $message] = $this->refusal(type: $type, webhookLabel: $webhook?->label);

		foreach ($this->connection->findConsumers(authorizationType: $type) as $existing) {
			if ($existing->getUuid() === $entity->getUuid()) {
				continue;
			}

			$event->setErrors(
				[
					'code' => $code,
					'message' => $message,
					'status' => 409,
				]
			);
			$event->stopPropagation();
			return;
		}

	}//end handle()

	/**
	 * The error code and message that refuse a second consumer of a type.
	 *
	 * @param string      $type         The consumer type, lower case.
	 * @param string|null $webhookLabel The webhook's label, when a webhook profile runs on the type.
	 *
	 * @return array{0: string, 1: string} The code and the message.
	 *
	 * @spec openspec/changes/archive/2026-10-07-public-webhooks-on-the-consumer-model/specs/consumer-management/spec.md#scenario-one-consumer-per-webhook
	 */
	private function refusal(string $type, ?string $webhookLabel): array {
		if ($type === OpenFormulierenConnection::AUTHORIZATION_TYPE) {
			return [
				'openformulieren_connection_exists',
				$this->l10n->t('Only one Open Formulieren connection is allowed. Edit the existing one instead.'),
			];
		}

		if ($webhookLabel !== null) {
			return [
				'webhook_connection_exists',
				$this->l10n->t('Only one %s connection is allowed. Edit the existing one instead.', [$webhookLabel]),
			];
		}

		return ['dso_connection_exists', $this->l10n->t('Only one DSO connection is allowed. Edit the existing one instead.')];

	}//end refusal()

	/**
	 * The object being saved.
	 *
	 * @param ObjectCreatingEvent|ObjectUpdatingEvent $event The event.
	 *
	 * @return ObjectEntity The new object.
	 */
	private function savedObject(ObjectCreatingEvent|ObjectUpdatingEvent $event): ObjectEntity {
		if ($event instanceof ObjectCreatingEvent) {
			return $event->getObject();
		}

		return $event->getNewObject();

	}//end savedObject()

	/**
	 * Whether the object is a consumer in the integriq register.
	 *
	 * @param ObjectEntity $object The object being saved.
	 *
	 * @return bool
	 */
	private function isIntegriqConsumer(ObjectEntity $object): bool {
		try {
			$registerSlug = $this->registerMapper->find($object->getRegister())->getSlug();
			$schemaSlug = $this->schemaMapper->find($object->getSchema())->getSlug();
		} catch (Throwable $failure) {
			$this->logger->debug('[integriq] intake consumer check: could not resolve register/schema: ' . $failure->getMessage());
			return false;
		}

		return $registerSlug === PortalConnectionInterface::REGISTER && $schemaSlug === PortalConnectionInterface::SCHEMA_CONSUMER;

	}//end isIntegriqConsumer()
}//end class
