<?php

/**
 * Integriq OrganisationIdentifierBindingGuardListener.
 *
 * One active organisation identifier binding per governance body, refused on
 * OpenRegister's own save path (change publication-regime-mappings-from-decidiq).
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
 */

declare(strict_types=1);

namespace OCA\Integriq\EventListener;

use OCA\Integriq\Service\Object\SavedObjectSchema;
use OCA\Integriq\Service\Publication\PublicationBindingTable;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use OCP\IL10N;

/**
 * A second active binding for one body is refused with 409, naming the first.
 *
 * The schema cannot carry a uniqueness rule over active rows, so it is held
 * here, on the create and update path every screen and API writes through.
 *
 * @template-implements IEventListener<Event>
 *
 * @spec openspec/changes/publication-regime-mappings-from-decidiq/specs/woo-index-mapping/spec.md#requirement-a-governance-body-is-bound-to-its-national-organisation-identifier-req-woom-005
 */
class OrganisationIdentifierBindingGuardListener implements IEventListener {

	/**
	 * Constructor.
	 *
	 * @param PublicationBindingTable $table The binding rows.
	 * @param SavedObjectSchema       $saved Reads and places the saved object.
	 * @param IL10N                   $l10n  Translations.
	 */
	public function __construct(
		private readonly PublicationBindingTable $table,
		private readonly SavedObjectSchema $saved,
		private readonly IL10N $l10n,
	) {

	}//end __construct()

	/**
	 * Refuse a second active binding for one body.
	 *
	 * @param Event $event The creating or updating event.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/publication-regime-mappings-from-decidiq/specs/woo-index-mapping/spec.md#requirement-a-governance-body-is-bound-to-its-national-organisation-identifier-req-woom-005
	 */
	public function handle(Event $event): void {
		$entity = $this->saved->savedBy(event: $event);
		if ($entity === null
			|| $this->saved->isIn(object: $entity, register: PublicationBindingTable::REGISTER, schema: PublicationBindingTable::SCHEMA_IDENTIFIER) === false
		) {
			return;
		}

		$row = (array)$entity->getObject();
		$body = trim((string)($row['body'] ?? ''));
		if ($body === '' || ($row['isActive'] ?? true) === false) {
			return;
		}

		$existing = $this->table->identifierFor(body: $body);
		if ($existing === null || (string)$existing['id'] === (string)$entity->getUuid()) {
			return;
		}

		$event->setErrors(
			[
				'code' => 'organisation_identifier_body_taken',
				'message' => $this->l10n->t(
					'Body %1$s already has an active identifier binding (%2$s). Edit that binding, or deactivate it first.',
					[$body, (string)$existing['id']]
				),
				'status' => 409,
				'existing' => (string)$existing['id'],
			]
		);
		$event->stopPropagation();

	}//end handle()
}//end class
