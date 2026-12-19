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
use OCA\Integriq\Service\IssueTrackerSync\CaseChangeDetector;
use OCA\Integriq\Service\IssueTrackerSync\InboundWriteGuard;
use OCA\Integriq\Service\IssueTrackerSync\IssueSyncSettings;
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
 * @spec openspec/changes/issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-case-changes-write-back-to-the-issue-req-its-005
 */
final class IssueCaseWriteBackListener implements IEventListener {
	/**
	 * Constructor.
	 *
	 * @param IssueSyncSettings       $settings The stored configuration.
	 * @param CaseChangeDetector      $detector Finds the fields that write back.
	 * @param ListenerDeferralService $deferral Runs the write in a background job.
	 * @param InboundWriteGuard       $guard    Tells a save of the inbound sync apart.
	 */
	public function __construct(
		private readonly IssueSyncSettings $settings,
		private readonly CaseChangeDetector $detector,
		private readonly ListenerDeferralService $deferral,
		private readonly InboundWriteGuard $guard=new InboundWriteGuard(),
	) {
	}//end __construct()

	/**
	 * Handle an object update.
	 *
	 * @param Event $event The event.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-case-changes-write-back-to-the-issue-req-its-005
	 */
	public function handle(Event $event): void {
		if ($event instanceof ObjectUpdatedEvent === false || $event->getOldObject() === null || $this->guard->active() === true) {
			return;
		}

		$config = $this->settings->current();
		if ($config->repositories === []) {
			return;
		}

		$before = (array) $event->getOldObject()->getObject();
		$change = $this->detector->detect(config: $config, before: $before, after: (array) $event->getNewObject()->getObject());
		if ($change !== null) {
			$this->deferral->defer(jobClass: IssueWriteBackJob::class, entry: $change);
		}
	}//end handle()
}//end class
