<?php

/**
 * A FollowSink over OpenRegister's follows.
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

use OCA\OpenRegister\Kernel\Contracts\Notifications\ObjectFollowsInterface;
use OCP\IUserManager;

/**
 * A {@see FollowSink} over OpenRegister's follows port, the route the example
 * sets take too. The follow hangs on the case's register and schema, with the
 * default notify switch, and an existing follow is left as it is, so a user who
 * turned notifications off keeps them off.
 *
 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-jira-watchers-follow-the-case-req-jts-015
 */
final class OpenRegisterFollowSink implements FollowSink {
	/**
	 * Constructor.
	 *
	 * @param ObjectFollowsInterface $follows OpenRegister's follows.
	 * @param IUserManager           $users   Knows which users exist.
	 */
	public function __construct(
		private readonly ObjectFollowsInterface $follows,
		private readonly IUserManager $users,
	) {
	}//end __construct()

	/**
	 * Make the user follow the case, unless they already do.
	 *
	 * @param array{register: string, schema: string, id: string} $case   The case.
	 * @param string                                             $userId The Nextcloud user.
	 *
	 * @return string `followed`, `present` or `refused`.
	 *
	 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-jira-watchers-follow-the-case-req-jts-015
	 */
	public function follow(array $case, string $userId): string {
		if ($this->users->userExists($userId) === false) {
			return 'refused';
		}

		if ($this->follows(caseUuid: $case['id'], userId: $userId) === true) {
			return 'present';
		}

		$this->follows->restoreFollow(
			userId: $userId,
			follow: ['objectUuid' => $case['id'], 'register' => $case['register'], 'schema' => $case['schema'], 'notify' => null]
		);
		return 'followed';
	}//end follow()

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
	public function follows(string $caseUuid, string $userId): bool {
		return $this->follows->isFollowing(userId: $userId, objectUuid: $caseUuid);
	}//end follows()
}//end class
