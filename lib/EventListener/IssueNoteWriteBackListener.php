<?php

/**
 * Defers posting a public note on a synced case as a comment on its issue.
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
use OCA\Integriq\Service\IssueTrackerSync\InboundWriteGuard;
use OCA\Integriq\Service\IssueTrackerSync\IssueSyncSettings;
use OCA\OpenRegister\Event\ObjectNoteAddedEvent;
use OCA\OpenRegister\Service\Deferral\ListenerDeferralService;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;

/**
 * Only a note the case worker flagged `public` reaches the issue; OpenRegister's default,
 * `internal`, stays in the case (REQ-ITS-005 scenario "An internal note stays in the case"). Which
 * case the note hangs on is read in the deferred job, so the note's save does no extra read.
 * A note the inbound sync files from a GitHub comment is skipped (REQ-ITS-007).
 *
 * @template-implements IEventListener<Event>
 *
 * @spec openspec/changes/issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-case-changes-write-back-to-the-issue-req-its-005
 */
final class IssueNoteWriteBackListener implements IEventListener {
	/**
	 * The visibility that lets a note leave the case.
	 */
	private const PUBLIC_VISIBILITY = 'public';

	/**
	 * Constructor.
	 *
	 * @param IssueSyncSettings       $settings The stored configuration.
	 * @param ListenerDeferralService $deferral Runs the write in a background job.
	 * @param InboundWriteGuard       $guard    Tells a note of the inbound sync apart.
	 */
	public function __construct(
		private readonly IssueSyncSettings $settings,
		private readonly ListenerDeferralService $deferral,
		private readonly InboundWriteGuard $guard=new InboundWriteGuard(),
	) {
	}//end __construct()

	/**
	 * Handle a new note.
	 *
	 * @param Event $event The event.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-case-changes-write-back-to-the-issue-req-its-005
	 */
	public function handle(Event $event): void {
		if ($event instanceof ObjectNoteAddedEvent === false || $event->getVisibility() !== self::PUBLIC_VISIBILITY || $this->guard->active() === true) {
			return;
		}

		if ($this->settings->current()->repositories !== []) {
			$this->deferral->defer(jobClass: IssueWriteBackJob::class, entry: ['caseId' => $event->getObjectUuid(), 'noteId' => $event->getNoteId()]);
		}
	}//end handle()
}//end class
