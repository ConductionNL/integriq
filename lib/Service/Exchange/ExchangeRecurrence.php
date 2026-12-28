<?php

/**
 * Integriq exchange job recurrence.
 *
 * Which exchange jobs may run on a schedule instead of once, and what that
 * makes of the native job: a class-roster import whose scope says
 * `recurrence: daily` runs every day on its own, so the owning app's class
 * lists follow the school without asking for a new single-run job.
 *
 * @category Service
 * @package  OCA\Integriq\Service\Exchange
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @version GIT: <git_id>
 *
 * @link https://www.Integriq.nl
 *
 * @spec openspec/changes/class-roster-vendor-sources/specs/exchange-jobs/spec.md#requirement-a-class-roster-import-job-may-run-every-day-on-its-own
 */

declare(strict_types=1);

namespace OCA\Integriq\Service\Exchange;

/**
 * The recurrence of an exchange job, read from its scope.
 *
 * @spec openspec/changes/class-roster-vendor-sources/specs/exchange-jobs/spec.md#requirement-a-class-roster-import-job-may-run-every-day-on-its-own
 */
final class ExchangeRecurrence {

	/**
	 * The scope key that asks for a recurring job.
	 */
	public const SCOPE_KEY = 'recurrence';

	/**
	 * The only recurrence offered: once a day.
	 */
	public const DAILY = 'daily';

	/**
	 * Seconds between two runs of a daily job.
	 */
	public const DAILY_INTERVAL = 86400;

	/**
	 * The targets and directions that may recur.
	 *
	 * @var array<string, array<int, string>>
	 */
	private const RECURRING = [
		'class-roster' => ['import'],
	];

	/**
	 * The refusal for a recurrence the target does not offer, or null.
	 *
	 * @param ExchangeJobRequest $request The request: its target, direction and scope.
	 *
	 * @return array{code: string, reason: string}|null The refusal, or null when the request may stand.
	 *
	 * @spec openspec/changes/class-roster-vendor-sources/specs/exchange-jobs/spec.md#requirement-a-class-roster-import-job-may-run-every-day-on-its-own
	 */
	public function refusal(ExchangeJobRequest $request): ?array {
		if (array_key_exists(self::SCOPE_KEY, $request->scope) === false || $this->offered(request: $request) === true) {
			return null;
		}

		return [
			'code'   => 'recurrence-unsupported',
			'reason' => sprintf(
				'The exchange target "%s" %s does not run with recurrence "%s"; only a class-roster import runs daily.',
				$request->target,
				$request->direction,
				$this->named(asked: $request->scope[self::SCOPE_KEY])
			),
		];
	}//end refusal()

	/**
	 * Whether the request asks for daily on a target and direction that may recur.
	 *
	 * @param ExchangeJobRequest $request The request.
	 *
	 * @return bool
	 */
	private function offered(ExchangeJobRequest $request): bool {
		return $request->scope[self::SCOPE_KEY] === self::DAILY
			&& in_array($request->direction, (self::RECURRING[$request->target] ?? []), true) === true;
	}//end offered()

	/**
	 * The recurrence asked for, as text for the refusal.
	 *
	 * @param mixed $asked The scope's recurrence value.
	 *
	 * @return string The value, or its type when it is not a scalar.
	 */
	private function named(mixed $asked): string {
		if (is_scalar($asked) === true) {
			return (string) $asked;
		}

		return gettype($asked);
	}//end named()

	/**
	 * The native job fields for the scope: a daily job keeps running, another runs once.
	 *
	 * @param array<string,mixed> $scope The job's scope, already accepted by refusal().
	 *
	 * @return array{interval: int, singleRun: bool}
	 *
	 * @spec openspec/changes/class-roster-vendor-sources/specs/exchange-jobs/spec.md#requirement-a-class-roster-import-job-may-run-every-day-on-its-own
	 */
	public function jobFields(array $scope): array {
		if (($scope[self::SCOPE_KEY] ?? null) === self::DAILY) {
			return ['interval' => self::DAILY_INTERVAL, 'singleRun' => false];
		}

		return ['interval' => 0, 'singleRun' => true];
	}//end jobFields()

	/**
	 * Whether a stored job recurs: its scope asks for daily and it is not single-run.
	 *
	 * @param array<string,mixed> $data The job data.
	 *
	 * @return bool
	 *
	 * @spec openspec/changes/class-roster-vendor-sources/specs/exchange-jobs/spec.md#requirement-a-class-roster-import-job-may-run-every-day-on-its-own
	 */
	public function recurs(array $data): bool {
		$scope = (array) ($data['exchangeScope'] ?? []);
		if (($scope[self::SCOPE_KEY] ?? null) !== self::DAILY) {
			return false;
		}

		return ($data['singleRun'] ?? true) === false;
	}//end recurs()
}//end class
