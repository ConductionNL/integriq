<?php

/**
 * Integriq's entity readers for OpenRegister's entity-read step.
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @category Flow
 * @package  OCA\Integriq\Flow
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 * @version GIT: <git_id>
 * @link https://www.Integriq.nl
 *
 * @spec openspec/changes/source-entity-reader/specs/source-webhooks/spec.md#requirement-a-flow-reads-a-sources-state-through-the-entity-reader-req-swh-002
 */

declare(strict_types=1);

namespace OCA\Integriq\Flow;

use OCA\OpenRegister\Service\Flow\RegisterFlowEntityReadersEvent;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;

/**
 * Registers the `integriq.source` reader when OpenRegister collects entity readers.
 *
 * @template-implements IEventListener<RegisterFlowEntityReadersEvent>
 *
 * @spec openspec/changes/source-entity-reader/specs/source-webhooks/spec.md#requirement-a-flow-reads-a-sources-state-through-the-entity-reader-req-swh-002
 */
class FlowEntityReaderListener implements IEventListener {

	/**
	 * Constructor.
	 *
	 * @param SourceEntityReader $sourceReader Reads a source's state.
	 */
	public function __construct(
		private readonly SourceEntityReader $sourceReader,
	) {
	}//end __construct()

	/**
	 * Contribute the readers.
	 *
	 * @param Event $event The dispatched event.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/source-entity-reader/specs/source-webhooks/spec.md#requirement-a-flow-reads-a-sources-state-through-the-entity-reader-req-swh-002
	 */
	public function handle(Event $event): void {
		if (($event instanceof RegisterFlowEntityReadersEvent) === false) {
			return;
		}

		$event->registerReader(entityType: SourceEntityReader::ENTITY_TYPE, reader: $this->sourceReader);
	}//end handle()
}//end class
