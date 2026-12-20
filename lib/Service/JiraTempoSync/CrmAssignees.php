<?php

/**
 * Jira assignees as accounts that exist on the target instance.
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
 * Port of `Assignees` in jira-migration `importer/pipelines/crm.py`.
 *
 * The pipelinq `assignee` has format `user`: a slug of the Jira display name is
 * not a uid and the object API refuses it. With the instance's accounts known,
 * an assignee matches on e-mail (from the Jira actor, else from the Jira user
 * list), then on display name, case-insensitively; no match leaves the record
 * unassigned and is counted. Without the accounts (an offline dry run) the
 * display-name slug of `map_user` is kept and the report says unverified.
 *
 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-ids-are-identical-to-the-python-importers-req-jts-003
 */
final class CrmAssignees {
	/**
	 * Atlassian account id => the importer's uid slug (`build_user_map`).
	 *
	 * @var array<string, string>
	 */
	private array $userMap = [];

	/**
	 * Atlassian account id => e-mail address.
	 *
	 * @var array<string, string>
	 */
	private array $emailOf = [];

	/**
	 * Lower-cased e-mail => instance uid.
	 *
	 * @var array<string, string>
	 */
	private array $byEmail = [];

	/**
	 * Lower-cased display name => instance uid.
	 *
	 * @var array<string, string>
	 */
	private array $byName = [];

	/**
	 * Whether the instance's accounts are known.
	 *
	 * @var bool
	 */
	private bool $verified;

	/**
	 * Handles that matched an account.
	 *
	 * @var array<string, true>
	 */
	private array $matched = [];

	/**
	 * Handles that matched none.
	 *
	 * @var array<string, true>
	 */
	private array $unmatched = [];

	/**
	 * Index the Jira users and, when known, the instance's accounts.
	 *
	 * @param array<int, array<string, mixed>>      $jiraUsers     Jira users (`accountId`, `displayName`, `emailAddress`).
	 * @param array<int, array<string, mixed>>|null $instanceUsers Instance accounts (`uid`, `email`, `displayName`), or null.
	 */
	public function __construct(array $jiraUsers, array|null $instanceUsers) {
		foreach ($jiraUsers as $user) {
			$accountId = (string)($user['accountId'] ?? '');
			if ($accountId === '') {
				continue;
			}

			$slug = trim((string)preg_replace('/[^a-z0-9]+/', '-', strtolower((string)($user['displayName'] ?? ''))), '-');
			$this->userMap[$accountId] = $slug;
			if ($slug === '') {
				$this->userMap[$accountId] = $accountId;
			}

			if ((string)($user['emailAddress'] ?? '') !== '') {
				$this->emailOf[$accountId] = (string)$user['emailAddress'];
			}
		}

		$this->verified = ($instanceUsers !== null);
		foreach ($instanceUsers ?? [] as $account) {
			$this->indexAccount(account: $account);
		}
	}//end __construct()

	/**
	 * The importer's account id => uid map.
	 *
	 * @return array<string, string> The map.
	 *
	 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-ids-are-identical-to-the-python-importers-req-jts-003
	 */
	public function userMap(): array {
		return $this->userMap;
	}//end userMap()

	/**
	 * The uid for a Jira actor, or null.
	 *
	 * @param mixed $actor The Jira user object.
	 *
	 * @return string|null The uid.
	 *
	 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-ids-are-identical-to-the-python-importers-req-jts-003
	 */
	public function uid(mixed $actor): string|null {
		if (is_array($actor) === false || $actor === []) {
			return null;
		}

		if ($this->verified === false) {
			return (new JiraIssueCaseMapper())->user(userMap: $this->userMap, actor: $actor);
		}

		$handle = (string)($actor['accountId'] ?? '');
		$found  = $this->lookup(actor: $actor, accountId: $handle);
		if ($handle === '') {
			$handle = (string)($actor['displayName'] ?? '');
		}

		if ($found === null) {
			$this->unmatched[$handle] = true;
			return null;
		}

		$this->matched[$handle] = true;
		return $found;
	}//end uid()

	/**
	 * Counts for the run log (never names).
	 *
	 * @return array{verified: bool, matched: int, unmatched: int} The report.
	 *
	 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-ids-are-identical-to-the-python-importers-req-jts-003
	 */
	public function report(): array {
		return ['verified' => $this->verified, 'matched' => count($this->matched), 'unmatched' => count($this->unmatched)];
	}//end report()

	/**
	 * The instance uid by e-mail (the actor's, else the Jira user list's), then by display name.
	 *
	 * @param array<string, mixed> $actor     The Jira user object.
	 * @param string               $accountId Its Atlassian account id.
	 *
	 * @return string|null The uid.
	 */
	private function lookup(array $actor, string $accountId): string|null {
		$email = trim((string)($actor['emailAddress'] ?? ''));
		if ($email === '') {
			$email = trim($this->emailOf[$accountId] ?? '');
		}

		if ($email !== '' && isset($this->byEmail[mb_strtolower($email)]) === true) {
			return $this->byEmail[mb_strtolower($email)];
		}

		$name = mb_strtolower(trim((string)($actor['displayName'] ?? '')));
		if ($name !== '') {
			return ($this->byName[$name] ?? null);
		}

		return null;
	}//end lookup()

	/**
	 * Index one instance account; the first account wins a shared e-mail or name.
	 *
	 * @param array<string, mixed> $account The account.
	 *
	 * @return void
	 */
	private function indexAccount(array $account): void {
		$uid = (string)($account['uid'] ?? '');
		if ($uid === '') {
			return;
		}

		$email = mb_strtolower(trim((string)($account['email'] ?? '')));
		if ($email !== '' && isset($this->byEmail[$email]) === false) {
			$this->byEmail[$email] = $uid;
		}

		$name = mb_strtolower(trim((string)($account['displayName'] ?? '')));
		if ($name !== '' && isset($this->byName[$name]) === false) {
			$this->byName[$name] = $uid;
		}
	}//end indexAccount()
}//end class
