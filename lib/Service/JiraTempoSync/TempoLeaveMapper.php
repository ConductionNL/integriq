<?php

/**
 * Tempo leave bookings to humaniq leave requests, as the jira-migration importer maps them.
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

use DateTimeImmutable;

/**
 * Leave booked in Tempo as worklogs on the VERLOF and CONDUCTION accounts, per
 * person and leave type, merged into ranges that bridge a weekend.
 *
 * A port of jira-migration `importer/transform.py` `build_leave_objects()`,
 * `coalesce_leave()` and `leave_request_payload()`. A range's id hangs on its
 * person, type and first day, as the importer's does, so the sync must hand it
 * every leave booking of the person's year, not only the changed ones.
 *
 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-tempo-leave-becomes-humaniq-leave-requests-req-jts-006
 */
final class TempoLeaveMapper {

	/**
	 * Tempo account => humaniq leave type.
	 */
	public const LEAVE_ACCOUNTS = [
		'VERLOF'     => 'holiday',
		'CONDUCTION' => 'sick',
	];

	/**
	 * The leave requests of a set of worklogs.
	 *
	 * @param list<array<string,mixed>> $worklogs The Tempo worklogs; others than leave are ignored.
	 * @param array<string,string>      $userMap  Atlassian account id => Nextcloud user id.
	 * @param int                       $gapDays  The largest gap in days that is bridged.
	 *
	 * @return list<array<string,mixed>> The LeaveRequest payloads.
	 *
	 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-tempo-leave-becomes-humaniq-leave-requests-req-jts-006
	 */
	public static function requests(array $worklogs, array $userMap, int $gapDays=3): array {
		$requests = [];
		foreach (self::buckets(worklogs: $worklogs) as $bucket) {
			$userId = self::userId(userMap: $userMap, accountId: $bucket['accountId']);
			foreach (self::coalesce(entries: $bucket['entries'], gapDays: $gapDays) as $range) {
				$requests[] = self::payload(
					accountId: $bucket['accountId'],
					userId: $userId,
					leaveType: $bucket['leaveType'],
					range: $range
				);
			}
		}

		return $requests;
	}//end requests()

	/**
	 * Whether a worklog is leave: booked on a leave account.
	 *
	 * @param array<string,mixed> $worklog The Tempo worklog.
	 *
	 * @return bool Leave.
	 *
	 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-tempo-leave-becomes-humaniq-leave-requests-req-jts-006
	 */
	public static function isLeave(array $worklog): bool {
		return self::leaveType(worklog: $worklog) !== null;
	}//end isLeave()

	/**
	 * Per-day bookings merged into ranges, bridging gaps of at most `gapDays`.
	 *
	 * @param list<array{0:string,1:float}> $entries Date (Y-m-d) and hours per booking.
	 * @param int                           $gapDays The largest gap that is bridged.
	 *
	 * @return list<array{start:string,end:string,hours:float,bookings:int}> The ranges.
	 *
	 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-tempo-leave-becomes-humaniq-leave-requests-req-jts-006
	 */
	public static function coalesce(array $entries, int $gapDays=3): array {
		sort($entries);
		$ranges  = [];
		$current = null;
		foreach ($entries as [$day, $hours]) {
			if ($current !== null && self::daysBetween(from: $current['end'], to: $day) <= $gapDays) {
				$current['end']       = max($current['end'], $day);
				$current['hours']    += $hours;
				$current['bookings'] += 1;
				continue;
			}

			if ($current !== null) {
				$ranges[] = $current;
			}

			$current = ['start' => $day, 'end' => $day, 'hours' => $hours, 'bookings' => 1];
		}

		if ($current !== null) {
			$ranges[] = $current;
		}

		return $ranges;
	}//end coalesce()

	/**
	 * Leave bookings per person and leave type, in first-seen order.
	 *
	 * @param list<array<string,mixed>> $worklogs The Tempo worklogs.
	 *
	 * @return list<array{accountId:string,leaveType:string,entries:list<array{0:string,1:float}>}>
	 */
	private static function buckets(array $worklogs): array {
		$buckets = [];
		foreach ($worklogs as $worklog) {
			$leaveType = self::leaveType(worklog: $worklog);
			$accountId = $worklog['author']['accountId'] ?? null;
			if ($leaveType === null || is_string($accountId) === false || $accountId === '') {
				continue;
			}

			$key = $accountId . "\0" . $leaveType;
			$buckets[$key] ??= ['accountId' => $accountId, 'leaveType' => $leaveType, 'entries' => []];
			$buckets[$key]['entries'][] = [(string)$worklog['startDate'], ((int)($worklog['timeSpentSeconds'] ?? 0) / 3600)];
		}

		return array_values($buckets);
	}//end buckets()

	/**
	 * The leave type of a worklog, from its Tempo account, or null when it is no leave.
	 *
	 * @param array<string,mixed> $worklog The Tempo worklog.
	 *
	 * @return string|null The leave type.
	 */
	private static function leaveType(array $worklog): ?string {
		foreach (($worklog['attributes']['values'] ?? []) as $value) {
			if (is_array($value) === true && ($value['key'] ?? null) === '_Acount_' && is_string($value['value'] ?? null) === true) {
				return self::LEAVE_ACCOUNTS[strtoupper($value['value'])] ?? null;
			}
		}

		return null;
	}//end leaveType()

	/**
	 * The Nextcloud user of an account, or the importer's `ex-` fallback.
	 *
	 * @param array<string,string> $userMap   Atlassian account id => Nextcloud user id.
	 * @param string               $accountId The account id.
	 *
	 * @return string The user id.
	 */
	private static function userId(array $userMap, string $accountId): string {
		return $userMap[$accountId] ?? ('ex-' . substr(str_replace(':', '', $accountId), 0, 8));
	}//end userId()

	/**
	 * Whole days from one date to a later one.
	 *
	 * @param string $from The earlier date (Y-m-d).
	 * @param string $to   The later date (Y-m-d).
	 *
	 * @return int The days.
	 */
	private static function daysBetween(string $from, string $to): int {
		return (int)(new DateTimeImmutable($from))->diff(new DateTimeImmutable($to))->format('%r%a');
	}//end daysBetween()

	/**
	 * One range as a LeaveRequest payload.
	 *
	 * @param string                                                  $accountId The Atlassian account id.
	 * @param string                                                  $userId    The Nextcloud user id.
	 * @param string                                                  $leaveType The leave type.
	 * @param array{start:string,end:string,hours:float,bookings:int} $range     The range.
	 *
	 * @return array<string,mixed> The payload.
	 */
	private static function payload(string $accountId, string $userId, string $leaveType, array $range): array {
		$label = 'CONDUCTION/Verzuim';
		if ($leaveType === 'holiday') {
			$label = 'VERLOF';
		}

		return [
			'@self'      => ['id' => (new JiraIds())->uuid(kind: 'leave', ident: $accountId . ':' . $leaveType . ':' . $range['start'])],
			'employeeId' => (new JiraIds())->uuid(kind: 'employee', ident: $accountId),
			'userId'     => $userId,
			'leaveType'  => $leaveType,
			'startDate'  => $range['start'],
			'endDate'    => $range['end'],
			'hours'      => round($range['hours'], 2),
			'status'     => 'approved',
			'reason'     => 'Gemigreerd uit Tempo (' . $range['bookings'] . ' boeking(en), account ' . $label . ')',
		];
	}//end payload()
}//end class
