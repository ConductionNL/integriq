<?php

/**
 * Keeps humaniq leave requests in step with the changed Tempo leave bookings.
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

use Throwable;

/**
 * Re-coalesces the leave of each person whose leave bookings changed.
 *
 * A leave range's id hangs on its first day, so a changed booking is never mapped
 * alone: for every person and year with a changed leave booking, the person's
 * whole year is read from `/worklogs/user/{accountId}` and mapped with
 * {@see (new TempoLeaveMapper())->requests()} (REQ-JTS-006). Unchanged ranges are then
 * skipped by the upsert. A range that a removed booking shortened at its start
 * gets a new id; the old one stays until the reconcile (task 3.2) marks it.
 *
 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-tempo-leave-becomes-humaniq-leave-requests-req-jts-006
 */
final class LeaveSync {
	/**
	 * Constructor.
	 *
	 * @param TempoWorklogPager $pager    Reads a person's year.
	 * @param ObjectUpserter    $upserter Writes leave requests.
	 */
	public function __construct(
		private readonly TempoWorklogPager $pager,
		private readonly ObjectUpserter $upserter,
	) {
	}//end __construct()

	/**
	 * Sync the leave of the people with changed leave bookings.
	 *
	 * @param list<array<string, mixed>> $changed The worklogs read in this run.
	 * @param array<string, mixed>       $target  `{register, schema}` of leave requests.
	 * @param array<string, string>      $userMap Atlassian account id => Nextcloud user id.
	 * @param bool                       $dryRun  Compare only.
	 *
	 * @return array{complete: bool, years: int, created: int, updated: int, unchanged: int, failed: int} Counts.
	 *
	 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-tempo-leave-becomes-humaniq-leave-requests-req-jts-006
	 */
	public function sync(array $changed, array $target, array $userMap, bool $dryRun): array {
		$counts = ['complete' => true, 'years' => 0, 'created' => 0, 'updated' => 0, 'unchanged' => 0, 'failed' => 0];
		foreach (self::personYears(worklogs: $changed) as [$accountId, $year]) {
			$read = $this->pager->fetchUserYear(accountId: $accountId, year: $year);
			$counts['years']++;
			if ($read->complete === false) {
				$counts['complete'] = false;
				continue;
			}

			foreach ((new TempoLeaveMapper())->requests(worklogs: $read->items, userMap: $userMap) as $request) {
				$change = $this->write(target: $target, payload: $request, dryRun: $dryRun);
				$counts[$change]++;
			}
		}

		return $counts;
	}//end sync()

	/**
	 * The people and years of the changed leave bookings.
	 *
	 * @param list<array<string, mixed>> $worklogs The worklogs.
	 *
	 * @return list<array{0: string, 1: int}> Account id and year.
	 */
	private static function personYears(array $worklogs): array {
		$found = [];
		foreach ($worklogs as $worklog) {
			$accountId = ($worklog['author']['accountId'] ?? null);
			$date      = (string)($worklog['startDate'] ?? '');
			if ((new TempoLeaveMapper())->isLeave(worklog: $worklog) === false || is_string($accountId) === false || $accountId === '') {
				continue;
			}

			if (preg_match('/^(\d{4})-\d{2}-\d{2}$/', $date, $match) !== 1) {
				continue;
			}

			$found[$accountId . "\0" . $match[1]] = [$accountId, (int)$match[1]];
		}

		return array_values($found);
	}//end personYears()

	/**
	 * Upsert one request, counting a failure instead of stopping.
	 *
	 * @param array<string, mixed> $target  `{register, schema}`.
	 * @param array<string, mixed> $payload The request.
	 * @param bool                 $dryRun  Compare only.
	 *
	 * @return string The change, or `failed`.
	 */
	private function write(array $target, array $payload, bool $dryRun): string {
		try {
			return $this->upserter->upsert(
				register: (string)($target['register'] ?? ''),
				schema: (string)($target['schema'] ?? ''),
				payload: $payload,
				dryRun: $dryRun
			);
		} catch (Throwable) {
			return 'failed';
		}
	}//end write()
}//end class
