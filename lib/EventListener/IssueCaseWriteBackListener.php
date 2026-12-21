<?php

/**
 * Defers writing a synced case change back to its issue.
 *
 * @category EventListener
 * @package  OCA\Integriq\EventListener
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * @link https://www.integriq.nl
 */

declare(strict_types=1);

namespace OCA\Integriq\EventListener;

use OCA\Integriq\BackgroundJob\IssueWriteBackJob;
use OCA\Integriq\Service\IssueTrackerSync\IssueWriteBackEntries;
use OCA\OpenRegister\Event\ObjectUpdatedEvent;
use OCA\OpenRegister\Service\Deferral\ListenerDeferralService;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;

/**
 * On an updated case that carries a synced issue's reference, compares the two versions in memory
 * and defers the GitHub call to IssueWriteBackJob, so the case worker's save never waits on GitHub
 * (ADR-078). A save made by the inbound sync itself is skipped (REQ-ITS-007).
 *
 * @template-implements IEventListener<Event>
 *
 * @spec openspec/changes/archive/2026-12-20-issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-case-changes-write-back-to-the-issue-req-its-005
 */
final class IssueCaseWriteBackListener implements IEventListener {
	/**
	 * Constructor.
	 *
	 * @param IssueWriteBackEntries   $entries  Decides what of an update writes back.
	 * @param ListenerDeferralService $deferral Moves the GitHub write out of the user's save.
	 */
	public function __construct(
		private readonly IssueWriteBackEntries $entries,
		private readonly ListenerDeferralService $deferral,
	) {
	}//end __construct()

	/**
	 * Handle an object update.
	 *
	 * @param Event $event The event.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-12-20-issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-case-changes-write-back-to-the-issue-req-its-005
	 */
	public function handle(Event $event): void {
		if ($event instanceof ObjectUpdatedEvent === false || $event->getOldObject() === null) {
			return;
		}

		$versions = ['before' => (array) $event->getOldObject()->getObject(), 'after' => (array) $event->getNewObject()->getObject()];
		$change   = $this->entries->forUpdate(versions: $versions);
		if ($change !== null) {
			$this->deferral->defer(jobClass: IssueWriteBackJob::class, entry: $change);
		}
	}//end handle()
}//end class
