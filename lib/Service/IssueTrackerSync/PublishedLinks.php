<?php

/**
 * Which case an issue was published from, and which issue a case was published as.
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

use OCA\Integriq\Kernel\AppIdentity;
use OCP\IAppConfig;

/**
 * Kept in lazy app-config entries (the prefixes live on IssueSyncState, beside the sync's own):
 * the case of a just-created issue, so its `opened` webhook does not become a second case, and the
 * issue of a published case, so a publish retried after a failed case save links instead of
 * creating a second issue.
 *
 * @spec openspec/changes/archive/2026-12-20-case-publish-to-github/specs/issue-tracker-sync/spec.md#requirement-a-case-is-published-as-a-new-issue-req-its-010
 */
final class PublishedLinks {
	/**
	 * Links over the app config.
	 *
	 * @param IAppConfig $appConfig The app config.
	 *
	 * @spec openspec/changes/archive/2026-12-20-case-publish-to-github/specs/issue-tracker-sync/spec.md#requirement-a-case-is-published-as-a-new-issue-req-its-010
	 */
	public function __construct(
		private readonly IAppConfig $appConfig,
	) {
	}//end __construct()

	/**
	 * Record that the issue was created from this case, the moment the tracker answers the create
	 * and before the case is saved with its link. The inbound leg reads it so the issue's own
	 * `opened` webhook, arriving between the two, does not become a second case; a publish retried
	 * after a failed case save reads the issue back and links instead of creating another.
	 *
	 * @param string               $caseId The published case.
	 * @param array<string, mixed> $issue  The new issue: `reference`, and when known its repository, number and URL.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-12-20-case-publish-to-github/specs/issue-tracker-sync/spec.md#requirement-a-case-is-published-as-a-new-issue-req-its-010
	 */
	public function record(string $caseId, array $issue): void {
		$key = IssueSyncState::PUBLISHED_CASE_PREFIX.sha1((string) $issue['reference']);
		$this->appConfig->setValueString(AppIdentity::APP_ID, $key, $caseId, lazy: true);
		if (isset($issue['number']) === true) {
			$this->appConfig->setValueString(AppIdentity::APP_ID, IssueSyncState::CASE_ISSUE_PREFIX.sha1($caseId), (string) json_encode($issue), lazy: true);
		}
	}//end record()

	/**
	 * The issue a case was already published as, or null: the reference, repository, number and URL
	 * recorded the moment the tracker answered the create.
	 *
	 * @param string $caseId The case.
	 *
	 * @return array{reference: string, repository: string, number: int, url: string}|null
	 *
	 * @spec openspec/changes/archive/2026-12-20-case-publish-to-github/specs/issue-tracker-sync/spec.md#requirement-a-case-is-published-as-a-new-issue-req-its-010
	 */
	public function issueOf(string $caseId): ?array {
		$raw  = $this->appConfig->getValueString(AppIdentity::APP_ID, IssueSyncState::CASE_ISSUE_PREFIX.sha1($caseId), '', lazy: true);
		$data = json_decode($raw, true);
		if (is_array($data) === false || is_string($data['reference'] ?? null) === false || is_numeric($data['number'] ?? null) === false) {
			return null;
		}

		return [
			'reference'  => $data['reference'],
			'repository' => (string) ($data['repository'] ?? ''),
			'number'     => (int) $data['number'],
			'url'        => (string) ($data['url'] ?? ''),
		];
	}//end issueOf()

	/**
	 * The case an issue was published from, or null for an issue the sync did not create.
	 *
	 * @param string $reference The issue reference.
	 *
	 * @return string|null The case id.
	 *
	 * @spec openspec/changes/archive/2026-12-20-case-publish-to-github/specs/issue-tracker-sync/spec.md#requirement-a-case-is-published-as-a-new-issue-req-its-010
	 */
	public function caseOf(string $reference): ?string {
		$caseId = $this->appConfig->getValueString(AppIdentity::APP_ID, IssueSyncState::PUBLISHED_CASE_PREFIX.sha1($reference), '', lazy: true);

		if ($caseId === '') {
			return null;
		}

		return $caseId;
	}//end caseOf()
}//end class
