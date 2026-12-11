<?php

/**
 * CatalogStatusListener: a Source write refreshes the catalog cards it backs.
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 *
 * @category EventListener
 * @package  OCA\Integriq\EventListener
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://www.Integriq.nl
 */

declare(strict_types=1);

namespace OCA\Integriq\EventListener;

use OCA\Integriq\Service\Catalog\CatalogStatusRefresher;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Db\RegisterMapper;
use OCA\OpenRegister\Db\SchemaMapper;
use OCA\OpenRegister\Event\ObjectCreatedEvent;
use OCA\OpenRegister\Event\ObjectUpdatedEvent;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use Psr\Log\LoggerInterface;

/**
 * Refreshes the stored status of the catalog cards a saved Source backs.
 *
 * A mock-seeded card is available while its Source is switched on. Without
 * this, switching the Source on (from the Sources page, the API or the card's
 * own Instantiate) left the card on "dormant" until the next upgrade (#1187).
 *
 * @spec openspec/specs/connector-catalog/spec.md#scenario-status-badge-reflects-a-mock-seeded-available-item
 */
class CatalogStatusListener implements IEventListener {

	/**
	 * Constructor.
	 *
	 * @param CatalogStatusRefresher $refresher      Writes the cards' status back.
	 * @param RegisterMapper         $registerMapper Resolves an object's register slug.
	 * @param SchemaMapper           $schemaMapper   Resolves an object's schema slug.
	 * @param LoggerInterface        $logger         Logger for resolution failures.
	 */
	public function __construct(
		private readonly CatalogStatusRefresher $refresher,
		private readonly RegisterMapper $registerMapper,
		private readonly SchemaMapper $schemaMapper,
		private readonly LoggerInterface $logger,
	) {

	}//end __construct()

	/**
	 * Handle a created or updated OpenRegister object.
	 *
	 * @param Event $event The fired event.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/connector-catalog/spec.md#scenario-status-badge-reflects-a-mock-seeded-available-item
	 */
	public function handle(Event $event): void {
		$object = null;
		if ($event instanceof ObjectUpdatedEvent === true) {
			$object = $event->getNewObject();
		} else if ($event instanceof ObjectCreatedEvent === true) {
			$object = $event->getObject();
		}

		if ($object instanceof ObjectEntity === false || $this->isIntegriqSource(object: $object) === false) {
			return;
		}

		// The slug is the object's own (@self.slug); fall back to one in the data.
		$slug = ($object->getSlug() ?? ($object->getObject()['slug'] ?? ''));
		if (is_string($slug) === false || $slug === '') {
			return;
		}

		$this->refresher->refreshForSource(sourceSlug: $slug);
	}//end handle()

	/**
	 * Whether the object is an integriq `source`.
	 *
	 * @param ObjectEntity $object The object.
	 *
	 * @return bool
	 */
	private function isIntegriqSource(ObjectEntity $object): bool {
		try {
			$registerSlug = $this->registerMapper->find($object->getRegister())->getSlug();
			$schemaSlug = $this->schemaMapper->find($object->getSchema())->getSlug();
		} catch (\Throwable $e) {
			$this->logger->debug('CatalogStatusListener: could not resolve register/schema slug: ' . $e->getMessage());
			return false;
		}

		return $registerSlug === 'integriq' && $schemaSlug === 'source';
	}//end isIntegriqSource()
}//end class
