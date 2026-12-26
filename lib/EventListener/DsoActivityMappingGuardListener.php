<?php

/**
 * Integriq DsoActivityMappingGuardListener.
 *
 * Refuses a `dso_activity_mapping` row the schema cannot refuse on its own,
 * on OpenRegister's own create and update path, so the refusal holds
 * whichever page or API saves the row (change dso-activity-mapping-table,
 * design D1).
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
 * @link https://www.integriq.nl
 *
 * @spec openspec/changes/archive/2026-12-07-dso-activity-mapping-table/tasks.md#task-2.2
 */

declare(strict_types=1);

namespace OCA\Integriq\EventListener;

use OCA\Integriq\Service\Portal\ActivityMappingTableInterface;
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
 * Two rules on a DSO activity mapping row.
 *
 * A row names an imowId or an activityId, or it can never match: the schema
 * cannot say "one of the two", because OpenRegister reads a schema-level
 * `anyOf` as schema composition and does not enforce it. And two active rows
 * may not share an imowId: the first would win at intake and the second would
 * never be used, while it looks configured.
 *
 * @template-implements IEventListener<Event>
 *
 * @spec openspec/changes/archive/2026-12-07-dso-activity-mapping-table/tasks.md#task-2.2
 */
class DsoActivityMappingGuardListener implements IEventListener {

	/**
	 * Constructor.
	 *
	 * @param ActivityMappingTableInterface $table          Lists the existing rows.
	 * @param RegisterMapper   $registerMapper Resolves the object's register slug.
	 * @param SchemaMapper     $schemaMapper   Resolves the object's schema slug.
	 * @param IL10N            $l10n           Translates the refusal.
	 * @param LoggerInterface  $logger         Diagnostics.
	 */
	public function __construct(
		private readonly ActivityMappingTableInterface $table,
		private readonly RegisterMapper $registerMapper,
		private readonly SchemaMapper $schemaMapper,
		private readonly IL10N $l10n,
		private readonly LoggerInterface $logger,
	) {

	}//end __construct()

	/**
	 * Refuse a row without an identifier, or an active row whose imowId another active row has.
	 *
	 * @param Event $event The creating or updating event.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-12-07-dso-activity-mapping-table/tasks.md#task-2.2
	 */
	public function handle(Event $event): void {
		if (($event instanceof ObjectCreatingEvent) === false && ($event instanceof ObjectUpdatingEvent) === false) {
			return;
		}

		$entity = $this->savedObject(event: $event);
		if ($this->isMappingRow(object: $entity) === false) {
			return;
		}

		$problem = $this->problemWith(row: (array)$entity->getObject(), uuid: (string)$entity->getUuid());
		if ($problem !== null) {
			$this->refuse(event: $event, code: $problem['code'], message: $problem['message'], status: $problem['status']);
		}

	}//end handle()

	/**
	 * What is wrong with a mapping row, if anything.
	 *
	 * @param array<string, mixed> $row  The row as it will be saved.
	 * @param string               $uuid The row's own uuid, ignored when looking for a duplicate.
	 *
	 * @return array{code: string, message: string, status: int}|null The refusal, null when the row is fine.
	 */
	private function problemWith(array $row, string $uuid): ?array {
		if ($this->hasIdentifier(row: $row) === false) {
			return [
				'code' => 'dso_activity_identifier_missing',
				'message' => $this->l10n->t('Fill in the imow-id or the activity id. A row without either never matches a verzoek.'),
				'status' => 400,
			];
		}

		return $this->duplicateProblem(row: $row, uuid: $uuid);

	}//end problemWith()

	/**
	 * The refusal for a row whose imowId another active row already maps, if it does.
	 *
	 * @param array<string, mixed> $row  The row as it will be saved.
	 * @param string               $uuid The row's own uuid, ignored when looking for a duplicate.
	 *
	 * @return array{code: string, message: string, status: int}|null The refusal, null when the imowId is free.
	 */
	private function duplicateProblem(array $row, string $uuid): ?array {
		if ($this->isDuplicate(row: $row, uuid: $uuid) === false) {
			return null;
		}

		return [
			'code' => 'dso_activity_imow_id_taken',
			'message' => $this->l10n->t('Another active row already maps imow-id %s. Edit that row, or deactivate it first.', [trim((string)$row['imowId'])]),
			'status' => 409,
		];
	}//end duplicateProblem()

	/**
	 * Whether a row names an imowId or an activityId.
	 *
	 * @param array<string, mixed> $row The row being saved.
	 *
	 * @return bool
	 */
	private function hasIdentifier(array $row): bool {
		return trim((string)($row['imowId'] ?? '')) !== '' || trim((string)($row['activityId'] ?? '')) !== '';

	}//end hasIdentifier()

	/**
	 * Whether an active row with an imowId collides with another active row.
	 *
	 * @param array<string, mixed> $row  The row being saved.
	 * @param string               $uuid The uuid of the row being saved.
	 *
	 * @return bool
	 */
	private function isDuplicate(array $row, string $uuid): bool {
		$imowId = trim((string)($row['imowId'] ?? ''));
		if ($imowId === '' || ($row['isActive'] ?? true) === false) {
			return false;
		}

		return $this->isTaken(imowId: $imowId, uuid: $uuid);

	}//end isDuplicate()

	/**
	 * Whether another active row already has this imowId.
	 *
	 * @param string $imowId The imowId of the row being saved.
	 * @param string $uuid   The uuid of the row being saved.
	 *
	 * @return bool
	 */
	private function isTaken(string $imowId, string $uuid): bool {
		foreach ($this->table->activeRows() as $existing) {
			if ((string)$existing['id'] !== $uuid && trim((string)($existing['imowId'] ?? '')) === $imowId) {
				return true;
			}
		}

		return false;

	}//end isTaken()

	/**
	 * Stop the save with an error.
	 *
	 * The caller gets HTTP 422 whatever `status` says: OpenRegister's object
	 * API answers every refused create or update with 422 and passes these
	 * fields on under `errors` (design D1). `status` names the code the
	 * refusal means, for the day OpenRegister reads it on the save path.
	 *
	 * @param ObjectCreatingEvent|ObjectUpdatingEvent $event   The event.
	 * @param string                                  $code    The error code.
	 * @param string                                  $message The translated message.
	 * @param int                                     $status  The status the refusal means (400 or 409).
	 *
	 * @return void
	 */
	private function refuse(ObjectCreatingEvent|ObjectUpdatingEvent $event, string $code, string $message, int $status): void {
		$event->setErrors(['code' => $code, 'message' => $message, 'status' => $status]);
		$event->stopPropagation();

	}//end refuse()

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
	 * Whether the object is a dso_activity_mapping row in the integriq register.
	 *
	 * @param ObjectEntity $object The object being saved.
	 *
	 * @return bool
	 */
	private function isMappingRow(ObjectEntity $object): bool {
		try {
			$registerSlug = $this->registerMapper->find($object->getRegister())->getSlug();
			$schemaSlug = $this->schemaMapper->find($object->getSchema())->getSlug();
		} catch (Throwable $failure) {
			$this->logger->debug('[integriq] dso activity mapping check: could not resolve register/schema: ' . $failure->getMessage());
			return false;
		}

		return $registerSlug === ActivityMappingTableInterface::REGISTER && $schemaSlug === ActivityMappingTableInterface::SCHEMA;

	}//end isMappingRow()
}//end class
