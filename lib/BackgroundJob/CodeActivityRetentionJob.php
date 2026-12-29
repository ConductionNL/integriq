<?php

/**
 * Removes code activity older than its retention period.
 *
 * @category BackgroundJob
 * @package  OCA\Integriq\BackgroundJob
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

namespace OCA\Integriq\BackgroundJob;

use OCA\Integriq\Service\CodeActivity\CodeActivityStore;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\IJob;
use OCP\BackgroundJob\TimedJob;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Once a day, removes code-activity events that happened more than 90 days ago
 * (github-code-activity design D5): they serve the day close, and older work is
 * booked already or never will be.
 *
 * @psalm-api
 *
 * @spec openspec/changes/github-code-activity/specs/code-activity/spec.md#requirement-code-activity-is-readable-only-by-its-own-user
 */
class CodeActivityRetentionJob extends TimedJob {

	/**
	 * How long an event is kept, in days.
	 *
	 * @var integer
	 */
	public const RETENTION_DAYS = 90;

	/**
	 * Constructor.
	 *
	 * @param ITimeFactory      $time   Time factory for job scheduling.
	 * @param CodeActivityStore $store  The code-activity store.
	 * @param LoggerInterface   $logger Logger for the outcome.
	 *
	 * @spec openspec/changes/github-code-activity/specs/code-activity/spec.md#requirement-code-activity-is-readable-only-by-its-own-user
	 */
	public function __construct(
		ITimeFactory $time,
		private readonly CodeActivityStore $store,
		private readonly LoggerInterface $logger,
	) {
		parent::__construct(time: $time);

		$this->setInterval(seconds: 86400);
		$this->setTimeSensitivity(sensitivity: IJob::TIME_INSENSITIVE);
		$this->setAllowParallelRuns(allow: false);

	}//end __construct()

	/**
	 * The moment before which events are removed.
	 *
	 * @param integer $now The current timestamp.
	 *
	 * @return string ISO 8601, UTC.
	 *
	 * @spec openspec/changes/github-code-activity/specs/code-activity/spec.md#requirement-code-activity-is-readable-only-by-its-own-user
	 */
	public static function cutoff(int $now): string {
		return gmdate(format: 'c', timestamp: ($now - (self::RETENTION_DAYS * 86400)));
	}//end cutoff()

	/**
	 * Remove the expired events; a failure is logged, never rethrown.
	 *
	 * @param mixed $argument Task arguments (not used).
	 *
	 * @return void
	 *
	 * @SuppressWarnings(PHPMD.UnusedFormalParameter)
	 *
	 * @spec openspec/changes/github-code-activity/specs/code-activity/spec.md#requirement-code-activity-is-readable-only-by-its-own-user
	 */
	public function run(mixed $argument): void {
		try {
			$removed = $this->store->removeOlderThan(cutoff: self::cutoff(now: $this->time->getTime()));
			$this->logger->info('CodeActivityRetentionJob: removed '.$removed.' expired events');
		} catch (Throwable $e) {
			$this->logger->error('CodeActivityRetentionJob: failed: '.$e->getMessage(), ['exception' => $e]);
		}

	}//end run()
}//end class
