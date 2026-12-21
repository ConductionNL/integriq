<?php

/**
 * Makes a Nextcloud user follow a synced case.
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
 * Makes a Nextcloud user follow a case, the platform follow that dossiq's
 * Follow control and People tab read.
 *
 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-jira-watchers-follow-the-case-req-jts-015
 */
interface FollowSink {
	/**
	 * Make the user follow the case, unless they already do.
	 *
	 * @param array{register: string, schema: string, id: string} $case   The case.
	 * @param string                                             $userId The Nextcloud user.
	 *
	 * @return string `followed`, `present` (already following) or `refused` (no such user).
	 *
	 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-jira-watchers-follow-the-case-req-jts-015
	 */
	public function follow(array $case, string $userId): string;

	/**
	 * Whether the user already follows the case.
	 *
	 * @param string $caseUuid The case.
	 * @param string $userId   The Nextcloud user.
	 *
	 * @return bool True when they follow it.
	 *
	 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-jira-watchers-follow-the-case-req-jts-015
	 */
	public function follows(string $caseUuid, string $userId): bool;
}//end interface
