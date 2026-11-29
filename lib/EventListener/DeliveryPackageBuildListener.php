<?php

/**
 * Integriq DeliveryPackageBuildListener.
 *
 * Runs the build step when a delivery package is moved to built, on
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

use OCA\Integriq\Service\Publication\DeliveryPackageBuild;
use OCA\Integriq\Service\Publication\PublicationBindingTable;
use OCA\Integriq\Service\Publication\SavedObjectSchema;
use OCA\OpenRegister\Event\ObjectCreatingEvent;
use OCA\OpenRegister\Event\ObjectUpdatingEvent;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;

/**
 * A package saved as built is checked; one that does not build is saved refused.
 *
 * The save is not rejected: the package is recorded as `refused` with its
 * validation errors, so the lifecycle keeps why it did not build. A package
 * that builds gets its errors cleared and `builtAt` stamped. A package
 * already built, or saved in any other state, is left alone.
 *
 * @template-implements IEventListener<Event>
 *
 * @spec openspec/changes/publication-regime-mappings-from-decidiq/specs/woo-index-mapping/spec.md#requirement-a-delivery-package-carries-sealed-document-versions-to-the-national-register-req-woom-006
 */
class DeliveryPackageBuildListener implements IEventListener {

	/**
	 * Constructor.
	 *
	 * @param DeliveryPackageBuild $build The build step.
	 * @param SavedObjectSchema    $saved Reads the saved object.
	 * @param ITimeFactory         $time  The clock.
	 */
	public function __construct(
		private readonly DeliveryPackageBuild $build,
		private readonly SavedObjectSchema $saved,
		private readonly ITimeFactory $time,
	) {

	}//end __construct()

	/**
	 * Build a package moved to built.
	 *
	 * @param Event $event The creating or updating event.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/publication-regime-mappings-from-decidiq/specs/woo-index-mapping/spec.md#requirement-a-delivery-package-carries-sealed-document-versions-to-the-national-register-req-woom-006
	 */
	public function handle(Event $event): void {
		$entity = $this->saved->savedBy(event: $event);
		if ($entity === null || ($event instanceof ObjectCreatingEvent || $event instanceof ObjectUpdatingEvent) === false) {
			return;
		}

		$package = (array)$entity->getObject();
		if (($package['status'] ?? '') !== 'built' || $this->wasBuilt(event: $event) === true
			|| $this->saved->isIn(object: $entity, register: PublicationBindingTable::REGISTER, schema: DeliveryPackageBuild::SCHEMA) === false
		) {
			return;
		}

		$errors = $this->build->errors(package: $package);
		if ($errors !== []) {
			$event->setModifiedData(['status' => 'refused', 'validationErrors' => $errors]);
			return;
		}

		$event->setModifiedData(['validationErrors' => [], 'builtAt' => $this->time->getDateTime()->format(DATE_ATOM)]);

	}//end handle()

	/**
	 * Whether the stored package was already built.
	 *
	 * @param Event $event The creating or updating event.
	 *
	 * @return bool
	 */
	private function wasBuilt(Event $event): bool {
		if (($event instanceof ObjectUpdatingEvent) === false || $event->getOldObject() === null) {
			return false;
		}

		return (((array)$event->getOldObject()->getObject())['status'] ?? '') === 'built';

	}//end wasBuilt()
}//end class
