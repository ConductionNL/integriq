<?php

/**
 * Integriq DeliveryPackageDeliverListener.
 *
 * Delivers a built package when it is moved to delivered, on OpenRegister's
 * own save path (change publication-regime-mappings-from-decidiq).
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
use OCA\Integriq\Service\Publication\DeliveryPackageDelivery;
use OCA\Integriq\Service\Publication\PublicationBindingTable;
use OCA\Integriq\Service\Publication\SavedObjectSchema;
use OCA\OpenRegister\Event\ObjectUpdatingEvent;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;

/**
 * A built package saved as delivered is sent; the answer decides what is saved.
 *
 * Accepted: the package is saved `delivered` with the register's reference
 * and `deliveredAt`. Not accepted: it is saved `refused` with the delivery
 * error, and the reference is left empty. Only the built-to-delivered move
 * sends anything, so a package is never delivered twice.
 *
 * @template-implements IEventListener<Event>
 *
 * @spec openspec/changes/publication-regime-mappings-from-decidiq/specs/woo-index-mapping/spec.md#requirement-a-delivery-package-carries-sealed-document-versions-to-the-national-register-req-woom-006
 */
class DeliveryPackageDeliverListener implements IEventListener {

	/**
	 * Constructor.
	 *
	 * @param DeliveryPackageDelivery $delivery Sends the package.
	 * @param SavedObjectSchema       $saved    Reads the saved object.
	 * @param ITimeFactory            $time     The clock.
	 */
	public function __construct(
		private readonly DeliveryPackageDelivery $delivery,
		private readonly SavedObjectSchema $saved,
		private readonly ITimeFactory $time,
	) {

	}//end __construct()

	/**
	 * Deliver a package moved from built to delivered.
	 *
	 * @param Event $event The updating event.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/publication-regime-mappings-from-decidiq/specs/woo-index-mapping/spec.md#requirement-a-delivery-package-carries-sealed-document-versions-to-the-national-register-req-woom-006
	 */
	public function handle(Event $event): void {
		if (($event instanceof ObjectUpdatingEvent) === false || $event->getOldObject() === null) {
			return;
		}

		$entity = $event->getNewObject();
		$package = (array)$entity->getObject();
		$before = (array)$event->getOldObject()->getObject();
		if (($package['status'] ?? '') !== 'delivered' || ($before['status'] ?? '') !== 'built'
			|| $this->saved->isIn(object: $entity, register: PublicationBindingTable::REGISTER, schema: DeliveryPackageBuild::SCHEMA) === false
		) {
			return;
		}

		$outcome = $this->delivery->deliver(package: $package, uuid: (string)$entity->getUuid());
		$event->setModifiedData($this->modifications(outcome: $outcome));

	}//end handle()

	/**
	 * The fields to write for a delivery outcome.
	 *
	 * @param array<string, mixed> $outcome The delivery outcome.
	 *
	 * @return array<string, mixed>
	 */
	private function modifications(array $outcome): array {
		if ($outcome['error'] !== '') {
			return [
				'status' => 'refused',
				'remoteReference' => '',
				'validationErrors' => [['code' => 'delivery-failed', 'version' => '', 'message' => $outcome['error']]],
			];
		}

		return [
			'remoteReference' => $outcome['reference'],
			'validationErrors' => [],
			'deliveredAt' => $this->time->getDateTime()->format(DATE_ATOM),
		];
	}//end modifications()
}//end class
