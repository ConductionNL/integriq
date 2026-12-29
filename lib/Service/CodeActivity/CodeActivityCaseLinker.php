<?php

/**
 * Links code-activity events to the case of the issue they name.
 *
 * @category Service
 * @package  OCA\Integriq\Service\CodeActivity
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

namespace OCA\Integriq\Service\CodeActivity;

use OCA\Integriq\Service\IssueTrackerSync\IssueCaseStore;
use OCA\Integriq\Service\IssueTrackerSync\IssueSyncConfig;

/**
 * Sets `caseUuid` on each event: the case of the first issue it names that is
 * synced, or null when it names none.
 *
 * The lookup goes through the issue sync's own case store, by the external key
 * the sync wrote, so a case is found here exactly when the sync would find it.
 * One delivery often names the same issue many times (a push of several
 * commits), so each key is looked up once per call.
 *
 * @spec openspec/changes/github-code-activity/specs/code-activity/spec.md#requirement-code-activity-is-linked-to-the-case-of-the-issue-it-names
 */
final class CodeActivityCaseLinker {

	/**
	 * Constructor.
	 *
	 * @param IssueCaseStore $cases The issue sync's case store.
	 */
	public function __construct(
		private readonly IssueCaseStore $cases,
	) {
	}//end __construct()

	/**
	 * The events, each with its `caseUuid`.
	 *
	 * @param IssueSyncConfig                  $config The sync configuration (register and schema of a case).
	 * @param list<array<string, mixed>>       $events Events from {@see CodeActivityEventMapper}.
	 *
	 * @return list<array<string, mixed>>
	 *
	 * @spec openspec/changes/github-code-activity/specs/code-activity/spec.md#requirement-code-activity-is-linked-to-the-case-of-the-issue-it-names
	 */
	public function link(IssueSyncConfig $config, array $events): array {
		$found  = [];
		$linked = [];
		foreach ($events as $event) {
			$event['caseUuid'] = null;
			foreach ((array) ($event['issueKeys'] ?? []) as $key) {
				$key = (string) $key;
				if (array_key_exists($key, $found) === false) {
					$found[$key] = $this->caseIdOf(config: $config, key: $key);
				}

				if ($found[$key] !== null) {
					$event['caseUuid'] = $found[$key];
					break;
				}
			}

			$linked[] = $event;
		}

		return $linked;
	}//end link()

	/**
	 * The id of the case with this external key, or null.
	 *
	 * @param IssueSyncConfig $config The sync configuration.
	 * @param string          $key    The external key.
	 *
	 * @return string|null
	 */
	private function caseIdOf(IssueSyncConfig $config, string $key): ?string {
		$case = $this->cases->findByReference(config: $config, reference: $key);
		if ($case === null) {
			return null;
		}

		$id = trim((string) ($case['id'] ?? ''));

		if ($id === '') {
			return null;
		}

		return $id;
	}//end caseIdOf()
}//end class
