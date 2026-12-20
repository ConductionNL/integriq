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
	 * @param list<array<string, mixed>>                                                         $changed The worklogs read in this run.
	 * @param array{target: array<string, mixed>, userMap: array<string, string>, dryRun: bool} $options `{register, schema}` of leave requests,
	 *                                                                                              Atlassian account id => Nextcloud user id,
	 *                                                                                              and compare only.
	 *
	 * @return array{complete: bool, years: int, created: int, updated: int, unchanged: int, failed: int} Counts.
	 *
	 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-tempo-leave-becomes-humaniq-leave-requests-req-jts-006
	 */
	public function sync(array $changed, array $options): array {
		$counts = ['complete' => true, 'years' => 0, 'created' => 0, 'updated' => 0, 'unchanged' => 0, 'failed' => 0];
		foreach (self::personYears(worklogs: $changed) as [$accountId, $year]) {
			$read = $this->pager->fetchUserYear(accountId: $accountId, year: $year);
			$counts['years']++;
			if ($read->complete === false) {
				$counts['complete'] = false;
				continue;
			}

			foreach ((new TempoLeaveMapper())->requests(worklogs: $read->items, userMap: $options['userMap']) as $request) {
				$counts[$this->write(options: $options, payload: $request)]++;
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
		foreach (array_filter(array_map(static fn (array $worklog): array|null => self::personYear(worklog: $worklog), $worklogs)) as [$accountId, $year]) {
			$found[$accountId . "\0" . $year] = [$accountId, $year];
		}

		return array_values($found);
	}//end personYears()

	/**
	 * The person and year of one leave booking, or null for anything else.
	 *
	 * @param array<string, mixed> $worklog The worklog.
	 *
	 * @return array{0: string, 1: int}|null Account id and year.
	 */
	private static function personYear(array $worklog): array|null {
		$accountId = ($worklog['author']['accountId'] ?? null);
		if ((new TempoLeaveMapper())->isLeave(worklog: $worklog) === false || is_string($accountId) === false || $accountId === '') {
			return null;
		}

		if (preg_match('/^(\d{4})-\d{2}-\d{2}$/', (string)($worklog['startDate'] ?? ''), $match) !== 1) {
			return null;
		}

		return [$accountId, (int)$match[1]];
	}//end personYear()

	/**
	 * Upsert one request, counting a failure instead of stopping.
	 *
	 * @param array{target: array<string, mixed>, dryRun: bool} $options `{register, schema}` and compare only.
	 * @param array<string, mixed>                              $payload The request.
	 *
	 * @return string The change, or `failed`.
	 */
	private function write(array $options, array $payload): string {
		try {
			return $this->upserter->upsert(
				register: (string)($options['target']['register'] ?? ''),
				schema: (string)($options['target']['schema'] ?? ''),
				payload: $payload,
				dryRun: $options['dryRun']
			);
		} catch (Throwable) {
			return 'failed';
		}
	}//end write()
}//end class
