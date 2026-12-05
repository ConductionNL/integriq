<?php

/**
 * Contributes the connector set to OpenRegister's shareable configuration types.
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Registered as a lazy service listener, the same way as the flow nodes: on an
 * instance whose OpenRegister has no configuration sharing nothing dispatches
 * the event and this class is never loaded.
 *
 * @category Service
 * @package  OCA\Integriq\Service\Sharing
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git_id>
 *
 * @link https://www.Integriq.nl
 *
 * @spec openspec/changes/platform-connector-set-sharing/specs/configuration-export-import/spec.md
 */

declare(strict_types=1);

namespace OCA\Integriq\Service\Sharing;

use OCA\OpenRegister\Service\Config\RegisterShareableConfigTypesEvent;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;

/**
 * Registers the connector set type when OpenRegister builds its catalogue.
 *
 * @template-implements IEventListener<RegisterShareableConfigTypesEvent>
 *
 * @spec openspec/changes/platform-connector-set-sharing/specs/configuration-export-import/spec.md#requirement-a-connector-set-is-shared-through-openregisters-configuration-sharing-req-cshr-001
 */
class ConnectorSetShareListener implements IEventListener {
	/**
	 * Constructor.
	 *
	 * @param ConnectorSetShareableType $type The connector set type.
	 */
	public function __construct(
		private readonly ConnectorSetShareableType $type,
	) {

	}//end __construct()

	/**
	 * Contribute the type.
	 *
	 * @param Event $event The dispatched event.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/platform-connector-set-sharing/specs/configuration-export-import/spec.md#requirement-a-connector-set-is-shared-through-openregisters-configuration-sharing-req-cshr-001
	 */
	public function handle(Event $event): void {
		if (($event instanceof RegisterShareableConfigTypesEvent) === false) {
			return;
		}

		$event->registerType(type: $this->type);
	}//end handle()
}//end class
