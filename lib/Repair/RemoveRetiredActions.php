<?php

/**
 * Repair step that drops action-matrix rows whose action no endpoint checks any more.
 *
 * @category Repair
 * @package  OCA\Integriq\Repair
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Repair;

use OCA\Integriq\Service\ActionAuthServiceInterface;
use OCP\Migration\IOutput;
use OCP\Migration\IRepairStep;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Removes the retired job, synchronization, contract, mapping and endpoint log
 * actions from the stored action matrix (integriq#1219).
 *
 * The old job, synchronization and mapping pages were removed on 7 Dec 2026;
 * the actions only those pages checked were removed from `lib/actions.seed.json`
 * in the same batch. InitializeActions seeds an empty matrix only, so an
 * installed instance keeps the old rows, and the rights screen shows them
 * without a label or an area. This step deletes exactly those rows and leaves
 * every other row, customised or not, as it is.
 *
 * Idempotent: a matrix without the rows is not written.
 *
 * @spec openspec/specs/action-authorization/spec.md#requirement-the-action-registry-is-declared-seeded-admin-only-and-stored-in-iappconfig
 *
 * @psalm-suppress UnusedClass Nextcloud instantiates repair steps from appinfo/info.xml.
 */
class RemoveRetiredActions implements IRepairStep {

	/**
	 * The actions no endpoint checks any more.
	 *
	 * @var list<string>
	 */
	public const RETIRED_ACTIONS = [
		'endpoint.logs',
		'job.logs',
		'mapping.get-objects',
		'mapping.save-object',
		'synchronization-contract.export',
		'synchronization-contract.performance',
		'synchronization-contract.statistics',
		'synchronization.contracts',
		'synchronization.logs',
		'synchronization.logs-export',
		'synchronization.logs-statistics',
		'synchronization.statistics',
	];

	/**
	 * Constructor.
	 *
	 * @param ActionAuthServiceInterface $actionAuth The stored action matrix.
	 * @param LoggerInterface            $logger     The logger.
	 */
	public function __construct(
		private readonly ActionAuthServiceInterface $actionAuth,
		private readonly LoggerInterface $logger,
	) {
	}//end __construct()

	/**
	 * The step's name, as shown by `occ upgrade`.
	 *
	 * @return string The name.
	 *
	 * @spec openspec/specs/action-authorization/spec.md#requirement-the-action-registry-is-declared-seeded-admin-only-and-stored-in-iappconfig
	 */
	public function getName(): string {
		return 'Remove the actions of the retired job, synchronization and mapping pages from the action matrix';
	}//end getName()

	/**
	 * Drop the retired rows from the stored matrix.
	 *
	 * Never raises: a matrix that cannot be read or written is logged and the
	 * upgrade continues, because a stale row is harmless and a failed upgrade is not.
	 *
	 * @param IOutput $output The upgrade output.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/action-authorization/spec.md#requirement-the-action-registry-is-declared-seeded-admin-only-and-stored-in-iappconfig
	 */
	public function run(IOutput $output): void {
		try {
			$matrix = $this->actionAuth->getMatrix();
			$kept = array_diff_key($matrix, array_flip(self::RETIRED_ACTIONS));
			if (count($kept) === count($matrix)) {
				return;
			}

			$this->actionAuth->setMatrix($kept);
			$output->info('Removed ' . (count($matrix) - count($kept)) . ' retired actions from the action matrix.');
		} catch (Throwable $exception) {
			$this->logger->warning(
				'[RemoveRetiredActions] could not prune the action matrix',
				['exception' => $exception->getMessage()]
			);
		}

	}//end run()
}//end class
