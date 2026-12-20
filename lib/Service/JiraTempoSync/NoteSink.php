<?php

/**
 * Files a note on a synced case.
 *
 * @category Service
 * @package  OCA\Integriq\Service\JiraTempoSync
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git_id>
 *
 * @link https://www.Integriq.nl
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Service\JiraTempoSync;

/**
 * Posts one note on a case, under a Nextcloud user or as the acting account.
 *
 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-jira-issues-become-dossiq-issue-cases-req-jts-007
 */
interface NoteSink {
	/**
	 * Post one note.
	 *
	 * @param string               $caseUuid The case.
	 * @param array<string, mixed> $note     `message` (at most 1,000 characters) and `author` (the Nextcloud user
	 *                                       it is filed under, or null).
	 *
	 * @return void
	 *
	 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-jira-issues-become-dossiq-issue-cases-req-jts-007
	 */
	public function post(string $caseUuid, array $note): void;

	/**
	 * The messages of the notes already on the case, oldest first.
	 *
	 * The idempotency key of a Jira comment note: a comment whose message is
	 * already on the case (counted, so two equal comments need two notes) is not
	 * posted again.
	 *
	 * @param string $caseUuid The case.
	 *
	 * @return list<string>|null The messages, or null when the notes cannot be read.
	 *
	 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-deliveries-only-name-what-changed-req-jts-010
	 */
	public function messages(string $caseUuid): array|null;
}//end interface
