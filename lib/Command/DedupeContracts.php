<?php

/**
 * OCC command: integriq:contracts:dedupe.
 *
 * Removes the duplicate `SynchronizationContract` rows left behind by the
 * identity defect fixed in #1306/#1307/#1309/#1311. Until that fix,
 * `synchronizeContract()` minted a FRESH uuid on every rerun — a contract
 * loaded back from OpenRegister carries `id`, never `uuid` — so every writer
 * faithfully created a new row instead of updating the existing one. One
 * (synchronization, origin) pair accumulated one contract per run.
 *
 * WHY THIS IS A COMMAND AND NOT ENGINE BEHAVIOUR. `synchronization-engine`
 * REQ-013 is explicit that duplicate contracts are SURFACED, never silently
 * removed, because an automated cleanup can delete the wrong one and the engine
 * would then re-create the object it maps. That requirement governs the ENGINE.
 * This is a deliberate, human-invoked remediation with a dry run by default —
 * the escape hatch REQ-013 implies, not a hole in it.
 *
 * WHICH ROW SURVIVES. A row with a `targetId` goes before one without. Among
 * those, the one with the newest `sourceLastChecked`, because that is the row
 * carrying the freshest `originHash`/`targetHash` and therefore the one that
 * lets the skip test hold on the next run. Ties break on uuid so the choice is
 * deterministic and a dry run predicts exactly what an apply does.
 *
 * This differs from {@see \OCA\Integriq\Service\Synchronization\ContractDoubles::preferred()},
 * on purpose and without consequence: the rows it deletes point to the
 * survivor's target or to none, so whichever of them the engine would have
 * used, the object that stays is the same.
 *
 * SUB-OBJECTS. The contract of a sub-object (a target, no `originHash`, not `claimed`) can
 * share its origin id with a source object. It is grouped on its own, so it never
 * competes with, or replaces, the source object's contract.
 *
 * WHICH ROW IS LEFT ALONE. One that points to another target object than the
 * survivor. Without its contract no sweep can find that object any more, so the
 * command only reports the row: one per other object, the rest of the rows that
 * point to that same object are plain duplicates and go. A complete full sweep
 * normally retires the extra object, but not for an incremental synchronization
 * or a policy that keeps objects.
 *
 * Usage:
 *   occ integriq:contracts:dedupe                        # dry run, every synchronization
 *   occ integriq:contracts:dedupe --apply                # actually delete
 *   occ integriq:contracts:dedupe --synchronization=<id> # limit to one
 *
 * @category Command
 * @package  OCA\Integriq\Command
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
 * @spec openspec/specs/synchronization-engine/spec.md#requirement-a-contract-is-upserted-on-its-own-identity-req-025
 */

declare(strict_types=1);

namespace OCA\Integriq\Command;

use OCA\Integriq\Service\SynchronizationContractServiceInterface;
use OCA\OpenRegister\Service\ObjectService as OrObjectService;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Collapse duplicate synchronization contracts to one per (synchronization, origin).
 *
 * @spec openspec/specs/synchronization-engine/spec.md#requirement-a-contract-is-upserted-on-its-own-identity-req-025
 */
class DedupeContracts extends Command {

	/**
	 * How many uuids are handed to one bulk delete.
	 *
	 * @var int
	 */
	private const DELETE_BATCH = 500;

	/**
	 * Constructor.
	 *
	 * @param SynchronizationContractServiceInterface $contracts The contract lifecycle service.
	 * @param OrObjectService $objects The OpenRegister object service.
	 */
	public function __construct(
		private readonly SynchronizationContractServiceInterface $contracts,
		private readonly OrObjectService $objects,
	) {
		parent::__construct();

	}//end __construct()

	/**
	 * Configure the command name, description and options.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/synchronization-engine/spec.md#requirement-a-contract-is-upserted-on-its-own-identity-req-025
	 */
	protected function configure(): void {
		$this->setName(name: 'integriq:contracts:dedupe')
			->setDescription(
				'Collapse duplicate SynchronizationContract rows to one per '
				. '(synchronization, origin), keeping the newest by sourceLastChecked that has a target. '
				. 'A duplicate that points to another target object is reported, not deleted. '
				. 'Dry run unless --apply is given.'
			)
			->addOption(
				'apply',
				null,
				InputOption::VALUE_NONE,
				'Actually delete the duplicates. Without this flag the command only reports '
				. 'what it would delete.'
			)
			->addOption(
				'synchronization',
				null,
				InputOption::VALUE_REQUIRED,
				'Limit to one synchronization id (default: every synchronization that has contracts).'
			);

	}//end configure()

	/**
	 * Decide which contracts to delete for ONE (synchronization, origin) grouping.
	 *
	 * Pure, so the keep-rule is testable without a database: the caller supplies
	 * the contract payloads and gets back the uuids that should go.
	 *
	 * Of the contracts whose non-empty `targetId` differs from the survivor's, one
	 * per target is kept: it is the only thing that still points to its object.
	 * Sub-object contracts are grouped apart from the source object's.
	 *
	 * @param array $contracts Contract payload arrays for a single synchronization.
	 *
	 * @return array{keep: array<string, string>, delete: string[], otherTarget: string[]} Survivors keyed by "originId" (a sub-object's
	 *                                                                                    as "originId (sub-object)"), the uuids to remove,
	 *                                                                                    and the uuids left alone for their other target.
	 *
	 * @spec openspec/specs/synchronization-engine/spec.md#requirement-a-contract-is-upserted-on-its-own-identity-req-025
	 */
	public static function planDeletions(array $contracts): array {
		$byOrigin = [];

		foreach ($contracts as $contract) {
			$origin = (string)(($contract['originId'] ?? ''));
			$uuid = (string)((($contract['uuid'] ?? null) ?? ($contract['id'] ?? '')));

			// A row we cannot identify cannot be deleted safely, and a row with no
			// origin cannot be grouped — leave both alone rather than guess.
			if ($origin === '' || $uuid === '') {
				continue;
			}

			$byOrigin[self::groupOf(contract: $contract, origin: $origin)][] = [
				'uuid' => $uuid,
				'checked' => (string)(($contract['sourceLastChecked'] ?? '')),
				'target' => (string)(($contract['targetId'] ?? '')),
			];
		}

		$keep = [];
		$delete = [];
		$otherTarget = [];

		foreach ($byOrigin as $origin => $rows) {
			usort($rows, self::compareRows(...));

			$keep[$origin] = $rows[0]['uuid'];

			$leftAlone = [];
			foreach (array_slice($rows, 1) as $row) {
				// The first row for another object is left alone; the rows after it are its duplicates.
				if ($row['target'] !== '' && $row['target'] !== $rows[0]['target'] && isset($leftAlone[$row['target']]) === false) {
					$leftAlone[$row['target']] = true;
					$otherTarget[] = $row['uuid'];
					continue;
				}

				$delete[] = $row['uuid'];
			}
		}

		return ['keep' => $keep, 'delete' => $delete, 'otherTarget' => $otherTarget];
	}//end planDeletions()

	/**
	 * The group a contract is deduplicated in: its origin id, apart for a sub-object.
	 *
	 * A sub-object's contract has a target but no origin hash. A claimed one has
	 * no hash yet, and one whose first write failed has no target either.
	 *
	 * @param array  $contract The contract payload.
	 * @param string $origin   Its origin id.
	 *
	 * @return string The origin id, or "originId (sub-object)".
	 */
	private static function groupOf(array $contract, string $origin): string {
		$isSubObject = ((string)($contract['originHash'] ?? '') === ''
			&& ($contract['targetLastAction'] ?? null) !== 'claimed'
			&& (string)($contract['targetId'] ?? '') !== '');
		if ($isSubObject === true) {
			return $origin . ' (sub-object)';
		}

		return $origin;
	}//end groupOf()

	/**
	 * Order two contracts of one origin, the one to keep first.
	 *
	 * A row with a target wins, then the newest sourceLastChecked; uuid breaks
	 * ties so a dry run and an apply always choose the same survivor.
	 *
	 * @param array{uuid: string, checked: string, target: string} $a One contract.
	 * @param array{uuid: string, checked: string, target: string} $b The other contract.
	 *
	 * @return int Negative when $a goes first, positive when $b does.
	 */
	private static function compareRows(array $a, array $b): int {
		$byTarget = (($b['target'] !== '') <=> ($a['target'] !== ''));
		if ($byTarget !== 0) {
			return $byTarget;
		}

		$byChecked = strcmp($b['checked'], $a['checked']);
		if ($byChecked !== 0) {
			return $byChecked;
		}

		return strcmp($b['uuid'], $a['uuid']);
	}//end compareRows()

	/**
	 * Execute the dedupe.
	 *
	 * @param InputInterface $input Console input.
	 * @param OutputInterface $output Console output.
	 *
	 * @return int 0 on success.
	 *
	 * @spec openspec/specs/synchronization-engine/spec.md#requirement-a-contract-is-upserted-on-its-own-identity-req-025
	 */
	protected function execute(InputInterface $input, OutputInterface $output): int {
		$apply = (bool)$input->getOption('apply');

		$synchronizationIds = $this->synchronizationIds(only: $input->getOption('synchronization'));
		if ($synchronizationIds === []) {
			$output->writeln('<comment>No synchronizations with contracts found.</comment>');

			return 0;
		}

		$mode = '<comment>DRY RUN</comment> — nothing will be deleted';
		if ($apply === true) {
			$mode = '<info>Applying</info>';
		}

		$output->writeln(sprintf('%s across %d synchronization(s).', $mode, count($synchronizationIds)));

		$totals = ['scanned' => 0, 'planned' => 0, 'deleted' => 0, 'skipped' => 0, 'affected' => 0, 'otherTarget' => 0];

		foreach ($synchronizationIds as $synchronizationId) {
			$this->dedupeOne(
				synchronizationId: $synchronizationId,
				apply: $apply,
				output: $output,
				totals: $totals
			);
		}

		return $this->summarise(output: $output, apply: $apply, totals: $totals);
	}//end execute()

	/**
	 * Dedupe one synchronization's contracts, accumulating into $totals.
	 *
	 * @param string $synchronizationId The synchronization to walk.
	 * @param bool $apply Whether to actually delete.
	 * @param OutputInterface $output Console output.
	 * @param array $totals Running totals, modified in place.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/synchronization-engine/spec.md#requirement-a-contract-is-upserted-on-its-own-identity-req-025
	 */
	private function dedupeOne(
		string $synchronizationId,
		bool $apply,
		OutputInterface $output,
		array &$totals,
	): void {
		$rows = $this->contracts->findAllObjects(filters: ['synchronizationId' => $synchronizationId]);
		// FindAllObjects() returns ObjectEntity[], so an is_array() guard here
		// would be dead code — phpstan is right to call it out.
		$payloads = array_map(static fn ($row): array => $row->jsonSerialize(), $rows);

		$totals['scanned'] += count($payloads);
		$plan = self::planDeletions(contracts: $payloads);
		$doomed = $plan['delete'];

		if ($doomed === [] && $plan['otherTarget'] === []) {
			return;
		}

		$totals['affected']++;
		$totals['planned'] += count($doomed);
		$totals['otherTarget'] += count($plan['otherTarget']);

		$output->writeln(
			sprintf(
				'  %s: %d contract(s), %d duplicate(s) to remove, %d with another target left alone, %d origin(s) kept',
				$synchronizationId,
				count($payloads),
				count($doomed),
				count($plan['otherTarget']),
				count($plan['keep'])
			)
		);

		foreach ($plan['otherTarget'] as $uuid) {
			$output->writeln(sprintf('    left alone, points to another target object: %s', $uuid));
		}

		if ($apply === false || $doomed === []) {
			return;
		}

		$outcome = $this->deleteBatches(uuids: $doomed);
		$totals['deleted'] += $outcome['deleted'];
		$totals['skipped'] += $outcome['skipped'];

	}//end dedupeOne()

	/**
	 * Delete uuids in batches and report what OpenRegister actually removed.
	 *
	 * @param string[] $uuids The contract uuids to delete.
	 *
	 * @return array{deleted: int, skipped: int} What happened.
	 *
	 * @spec openspec/specs/synchronization-engine/spec.md#requirement-a-contract-is-upserted-on-its-own-identity-req-025
	 */
	private function deleteBatches(array $uuids): array {
		$deleted = 0;
		$skipped = 0;

		foreach (array_chunk($uuids, self::DELETE_BATCH) as $batch) {
			// `_rbac`/`_multitenancy` default to TRUE and silently FILTER the uuid
			// list, so a run from occ deleted nothing while the command still
			// reported the plan as if it had. This is an admin remediation in a
			// system context — the posture the engine uses for its own bookkeeping.
			$result = $this->objects->deleteObjects(uuids: $batch, _rbac: false, _multitenancy: false);

			// COUNT THE RESULT, NEVER THE PLAN. Reporting the plan is how this
			// command claimed 6485 deletions while the table was untouched.
			$deleted += count(($result['deleted_uuids'] ?? []));
			$skipped += count(($result['skipped_uuids'] ?? []));
		}

		return ['deleted' => $deleted, 'skipped' => $skipped];
	}//end deleteBatches()

	/**
	 * Print the run summary and decide the exit code.
	 *
	 * @param OutputInterface $output Console output.
	 * @param bool $apply Whether deletions were attempted.
	 * @param array $totals The accumulated counts.
	 *
	 * @return int 0 on success, 1 when fewer rows were deleted than planned.
	 *
	 * @spec openspec/specs/synchronization-engine/spec.md#requirement-a-contract-is-upserted-on-its-own-identity-req-025
	 */
	private function summarise(OutputInterface $output, bool $apply, array $totals): int {
		$output->writeln('');
		$output->writeln(sprintf('Contracts scanned:    %d', $totals['scanned']));
		$output->writeln(sprintf('Synchronizations hit: %d', $totals['affected']));
		$output->writeln(sprintf('Duplicates planned:   %d', $totals['planned']));
		$output->writeln(sprintf('Other target, left alone: %d', $totals['otherTarget']));

		if ($totals['otherTarget'] > 0) {
			$output->writeln('');
			$output->writeln(
				'<comment>Contracts that point to another target object are left alone. A complete full sweep normally '
				. 'retires the extra object; after that, run this command again. Check a pair that stays by hand: the '
				. 'synchronization may be incremental, or its policy may keep objects.</comment>'
			);
		}

		if ($apply === false) {
			if ($totals['planned'] > 0) {
				$output->writeln('');
				$output->writeln('<comment>Re-run with --apply to delete them.</comment>');
			}

			return 0;
		}

		$output->writeln(sprintf('Duplicates DELETED:   %d', $totals['deleted']));
		$output->writeln(sprintf('Skipped by OpenRegister: %d', $totals['skipped']));

		// A command that plans N deletions, deletes 0 and exits 0 is worse than one
		// that fails: it reports the cleanup as done. Fail loudly on any shortfall.
		if ($totals['deleted'] !== $totals['planned']) {
			$output->writeln('');
			$output->writeln(
				sprintf(
					'<error>Planned %d deletions but OpenRegister removed %d. The duplicates are '
					. 'still there — do not treat this run as a cleanup.</error>',
					$totals['planned'],
					$totals['deleted']
				)
			);

			return 1;
		}

		return 0;
	}//end summarise()

	/**
	 * The synchronization ids to walk.
	 *
	 * @param string|null $only A single id to limit to, or null for all.
	 *
	 * @return string[] The ids.
	 */
	private function synchronizationIds(?string $only): array {
		if ($only !== null && $only !== '') {
			return [$only];
		}

		$found = $this->objects->findAll(
			config: ['filters' => ['register' => 'integriq', 'schema' => 'synchronization']]
		);

		$results = ($found['results'] ?? $found);
		$ids = [];

		foreach ($results as $row) {
			$payload = $row;
			if (is_array($payload) === false) {
				$payload = $row->jsonSerialize();
			}

			$id = (string)((($payload['id'] ?? null) ?? ($payload['uuid'] ?? '')));
			if ($id !== '') {
				$ids[] = $id;
			}
		}

		return $ids;
	}//end synchronizationIds()
}//end class
