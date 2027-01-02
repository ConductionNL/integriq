<?php

/**
 * Moves this app's OpenRegister FLOWS onto the new application id.
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * The Flows, FlowDetail and FlowRuns pages list the flows whose `app` is
 * `integriq`. A flow an older install stored under `openconnector` would not
 * show there, so this step re-points it. A flow's slug is unique per app
 * within an organisation, so a flow whose slug already exists under the new
 * id in the same organisation is left alone and logged: choosing between the
 * two is a decision about data. It never deletes a flow and never throws.
 *
 * @category  Repair
 * @package   OCA\Integriq\Repair
 * @author    Conduction Development Team <dev@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 * @link      https://conduction.nl
 */

declare(strict_types=1);

namespace OCA\Integriq\Repair;

use OCP\IDBConnection;
use OCP\Migration\IOutput;
use OCP\Migration\IRepairStep;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Moves flow rows stored under `openconnector` onto `integriq`.
 *
 * @spec exclude No canonical spec covers the `openconnector` -> `integriq` flow
 *  application-id migration; integriq#5955 is the story it serves.
 */
class MigrateFlowApplicationId implements IRepairStep {

	/**
	 * The application id older installs stored flows under.
	 *
	 * @var string
	 */
	public const OLD_APP_ID = 'openconnector';

	/**
	 * The application id the flow pages filter on.
	 *
	 * @var string
	 */
	public const NEW_APP_ID = 'integriq';

	/**
	 * OpenRegister's flow table, without the prefix.
	 *
	 * @var string
	 */
	public const TABLE = 'openregister_flows';

	/**
	 * Constructor.
	 *
	 * @param IDBConnection   $db     Database connection.
	 * @param LoggerInterface $logger Logger.
	 *
	 * @spec exclude No canonical spec covers the flow application-id migration; integriq#5955.
	 */
	public function __construct(
		private readonly IDBConnection $db,
		private readonly LoggerInterface $logger,
	) {
	}//end __construct()

	/**
	 * Step name shown by `occ maintenance:repair`.
	 *
	 * @return string
	 *
	 * @spec exclude No canonical spec covers the flow application-id migration; integriq#5955.
	 */
	public function getName(): string {
		return 'Move Integriq flows onto the integriq application id';
	}//end getName()

	/**
	 * Re-point every old-id flow whose slug is free under the new id.
	 *
	 * @param IOutput $output Repair output.
	 *
	 * @return void
	 *
	 * @spec exclude No canonical spec covers the flow application-id migration; integriq#5955.
	 */
	public function run(IOutput $output): void {
		try {
			$counts = $this->moveAll();
		} catch (Throwable $e) {
			$this->logger->warning('MigrateFlowApplicationId: could not move flows.', ['exception' => $e]);
			$output->info('MigrateFlowApplicationId: could not read flows; nothing done.');
			return;
		}

		$output->info(
			'MigrateFlowApplicationId: '.$counts['moved'].' flow(s) moved to '.self::NEW_APP_ID
			.', '.$counts['refused'].' refused as duplicates.'
		);
	}//end run()

	/**
	 * Move every old-id flow that does not collide.
	 *
	 * @return array{moved: int, refused: int} The outcome counts.
	 */
	private function moveAll(): array {
		$counts = ['moved' => 0, 'refused' => 0];
		if ($this->db->tableExists(self::TABLE) === false) {
			return $counts;
		}

		$taken = array_map(fn (array $row): string => $this->key(row: $row), $this->rowsUnder(app: self::NEW_APP_ID));
		foreach ($this->rowsUnder(app: self::OLD_APP_ID) as $row) {
			$outcome = $this->moveOne(row: $row, taken: $taken);
			if ($outcome === 'moved' && ($row['slug'] ?? null) !== null) {
				$taken[] = $this->key(row: $row);
			}

			$counts[$outcome]++;
		}

		return $counts;
	}//end moveAll()

	/**
	 * Move one flow, unless its slug is already taken under the new id in its organisation.
	 *
	 * @param array<string, mixed> $row   The flow row.
	 * @param array<int, string>   $taken The keys already under the new id.
	 *
	 * @return string The outcome: `moved` or `refused`.
	 */
	private function moveOne(array $row, array $taken): string {
		if (($row['slug'] ?? null) !== null && in_array($this->key(row: $row), $taken, true) === true) {
			$this->logger->warning(
				'MigrateFlowApplicationId: flow slug already exists under the new application id; left alone.',
				['slug' => $row['slug'], 'organisation' => $row['organisation'] ?? null]
			);
			return 'refused';
		}

		$this->db->executeStatement(
			'UPDATE `*PREFIX*'.self::TABLE.'` SET `app` = ? WHERE `id` = ? AND `app` = ?',
			[self::NEW_APP_ID, (int) $row['id'], self::OLD_APP_ID]
		);
		return 'moved';
	}//end moveOne()

	/**
	 * The flows stored under one application id.
	 *
	 * @param string $app The application id.
	 *
	 * @return array<int, array<string, mixed>> Rows with `id`, `slug` and `organisation`.
	 */
	private function rowsUnder(string $app): array {
		$result = $this->db->executeQuery(
			'SELECT `id`, `slug`, `organisation` FROM `*PREFIX*'.self::TABLE.'` WHERE `app` = ?',
			[$app]
		);
		$rows = $result->fetchAll();
		$result->closeCursor();

		return $rows;
	}//end rowsUnder()

	/**
	 * The uniqueness key of a flow within one app: its slug and organisation.
	 *
	 * @param array<string, mixed> $row A flow row.
	 *
	 * @return string The key.
	 */
	private function key(array $row): string {
		return strtolower((string) ($row['slug'] ?? '')).'|'.(string) ($row['organisation'] ?? '');
	}//end key()
}//end class
