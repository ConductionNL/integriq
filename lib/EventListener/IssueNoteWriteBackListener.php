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
use OCA\Integriq\Service\IssueTrackerSync\IssueWriteBackEntries;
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
 * @spec openspec/changes/archive/2026-12-20-issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-case-changes-write-back-to-the-issue-req-its-005
 */
final class IssueNoteWriteBackListener implements IEventListener {
	/**
	 * The visibility that lets a note leave the case.
	 */
	private const PUBLIC_VISIBILITY = 'public';

	/**
	 * Constructor.
	 *
	 * @param ListenerDeferralService $deferral Moves the comment's GitHub write out of the note's save.
	 * @param IssueWriteBackEntries   $entries  Decides whether a note writes back.
	 */
	public function __construct(
		private readonly ListenerDeferralService $deferral,
		private readonly IssueWriteBackEntries $entries,
	) {
	}//end __construct()

	/**
	 * Handle a note added to an object.
	 *
	 * @param Event $event The event; only a public ObjectNoteAddedEvent counts.
	 *
	 * @return void Nothing; the comment is written by the deferred job.
	 *
	 * @spec openspec/changes/archive/2026-12-20-issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-case-changes-write-back-to-the-issue-req-its-005
	 */
	public function handle(Event $event): void {
		if ($event instanceof ObjectNoteAddedEvent === false || $event->getVisibility() !== self::PUBLIC_VISIBILITY) {
			return;
		}

		$entry = $this->entries->forNote(caseId: $event->getObjectUuid(), noteId: $event->getNoteId());
		if ($entry !== null) {
			$this->deferral->defer(jobClass: IssueWriteBackJob::class, entry: $entry);
		}
	}//end handle()
}//end class
