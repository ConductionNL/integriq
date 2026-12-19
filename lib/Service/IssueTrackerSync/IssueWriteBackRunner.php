<?php

/**
 * Writes one deferred case change back to its issue with the configured GitHub App.
 *
 * @category Service
 * @package  OCA\Integriq\Service\IssueTrackerSync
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

namespace OCA\Integriq\Service\IssueTrackerSync;

use GuzzleHttp\Client;
use GuzzleHttp\ClientInterface;

/**
 * Reads the configuration when the deferred job runs, so a repository taken out of scope or a
 * dry run switched on in the meantime is honoured, then hands the change to OutboundIssueSync.
 *
 * @spec openspec/changes/issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-case-changes-write-back-to-the-issue-req-its-005
 */
final class IssueWriteBackRunner {
	/**
	 * Constructor.
	 *
	 * @param IssueSyncSettings    $settings The stored configuration.
	 * @param GitHubAdapterFactory $adapters Builds the adapter for the App credential.
	 * @param OutboundIssueSync    $outbound The writer.
	 * @param IssueNoteComment     $comments Turns a deferred note into its comment.
	 */
	public function __construct(
		private readonly IssueSyncSettings $settings,
		private readonly GitHubAdapterFactory $adapters,
		private readonly OutboundIssueSync $outbound,
		private readonly IssueNoteComment $comments,
	) {
	}//end __construct()

	/**
	 * Write one deferred entry: a field change (CaseChangeDetector) or a note (caseId, noteId).
	 *
	 * @param array<string, mixed> $change The entry.
	 * @param ClientInterface|null $http   The HTTP client; null for a new Guzzle client.
	 *
	 * @return array<string, mixed> The fields sent or planned, or `comment` for a posted note; empty when nothing was written.
	 *
	 * @throws RequestBudgetPaused When the request budget is under its floor.
	 *
	 * @spec openspec/changes/issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-case-changes-write-back-to-the-issue-req-its-005
	 */
	public function run(array $change, ?ClientInterface $http=null): array {
		$config  = $this->settings->current();
		$adapter = $this->adapters->adapterFor(config: $config, http: ($http ?? new Client(['timeout' => 30])));
		if ($adapter === null) {
			return [];
		}

		if (isset($change['noteId']) === true) {
			return $this->postNote(adapter: $adapter, config: $config, entry: $change);
		}

		return $this->outbound->writeBack(adapter: $adapter, config: $config, change: $change);
	}//end run()

	/**
	 * Post a deferred note as a comment.
	 *
	 * @param IssueTrackerAdapter  $adapter The tracker adapter.
	 * @param IssueSyncConfig      $config  The sync configuration.
	 * @param array<string, mixed> $entry   The case and the note.
	 *
	 * @return array<string, mixed> `comment` with the body when posted or planned, else empty.
	 */
	private function postNote(IssueTrackerAdapter $adapter, IssueSyncConfig $config, array $entry): array {
		$note    = ['caseId' => (string) ($entry['caseId'] ?? ''), 'noteId' => (string) $entry['noteId']];
		$comment = $this->comments->commentFor(config: $config, entry: $note);
		if ($comment === null || $this->outbound->postComment(adapter: $adapter, config: $config, comment: $comment) === false) {
			return [];
		}

		return ['comment' => $comment['body']];
	}//end postNote()
}//end class
