<?php

/**
 * Writes deferred case changes back to their issues.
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

use OCA\Integriq\Service\IssueTrackerSync\IssueWriteBackRunner;
use OCA\OpenRegister\Kernel\Contracts\Core\ActorForwardedRunInterface;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\QueuedJob;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * The background half of IssueCaseWriteBackListener: one GitHub write per deferred change, run as
 * the user who saved the case through OpenRegister's actor forwarding. A failure is logged by class
 * name only and does not stop the other entries.
 *
 * @spec openspec/changes/archive/2026-12-20-issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-case-changes-write-back-to-the-issue-req-its-005
 */
class IssueWriteBackJob extends QueuedJob {
	/**
	 * Constructor.
	 *
	 * @param ITimeFactory               $time      The clock.
	 * @param ActorForwardedRunInterface $forwarded Runs the work as the captured actor.
	 * @param IssueWriteBackRunner       $runner    The write-back.
	 * @param LoggerInterface            $logger    The logger.
	 */
	public function __construct(
		ITimeFactory $time,
		private readonly ActorForwardedRunInterface $forwarded,
		private readonly IssueWriteBackRunner $runner,
		private readonly LoggerInterface $logger,
	) {
		parent::__construct(time: $time);
	}//end __construct()

	/**
	 * Run the deferred entries as their actor.
	 *
	 * @param mixed $argument The deferred job arguments.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-12-20-issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-case-changes-write-back-to-the-issue-req-its-005
	 */
	protected function run($argument): void {
		$this->forwarded->runForwarded(argument: $argument, job: self::class, work: fn (array $entries) => $this->writeAll(entries: $entries));
	}//end run()

	/**
	 * Write each deferred change.
	 *
	 * @param array<int, array<string, mixed>> $entries The changes.
	 *
	 * @return void
	 */
	private function writeAll(array $entries): void {
		foreach ($entries as $change) {
			try {
				$this->runner->run(change: $change);
			} catch (Throwable $failure) {
				$this->logger->error('Issue-tracker sync write-back failed ('.$failure::class.').');
			}
		}
	}//end writeAll()
}//end class
