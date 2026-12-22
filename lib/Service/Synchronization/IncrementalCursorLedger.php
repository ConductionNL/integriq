<?php

/**
 * Holds a flow run's cursor advance until the run ends, then applies or drops it.
 *
 * @category Service
 * @package  OCA\Integriq\Service\Synchronization
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * @link https://www.integriq.nl
 *
 * @spec openspec/changes/flow-node-gaps/specs/flow-sync-steps/spec.md#requirement-a-flow-advances-the-incremental-cursor-only-after-a-successful-run-req-fng-001
 */

declare(strict_types=1);

namespace OCA\Integriq\Service\Synchronization;

use OCA\Integriq\Service\Helper\RegisterSave;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Service\ObjectService as OrObjectService;

/**
 * The cursor of an incremental synchronization read by a flow.
 *
 * A `source-paginate` step does not move the cursor itself: the records it
 * read are written by later steps, and a run that fails after the read must
 * read them again. So the step PROPOSES the new watermark for its run, and
 * the run's end settles it: a completed run moves the cursor, any other end
 * drops the proposal.
 *
 * The cursor has a key. The empty key is the synchronization's own
 * `cursorWatermark`; any other key (a repository, a project) keeps its own
 * watermark in `cursorWatermarks`, so one synchronization can serve many
 * scopes without one scope's cursor skipping another's records.
 *
 * The proposal lives on the synchronization (`pendingCursorRun`,
 * `pendingCursor`), so it survives a run that suspends and resumes elsewhere
 * and can be read while the run is open. Per key it holds the highest
 * watermark read so far, whether the read reached its last page, and whether
 * any page of it failed; only a complete read that never failed is applied.
 */
class IncrementalCursorLedger {

	/**
	 * The pending-map key of the synchronization's own cursor.
	 *
	 * @var string
	 */
	public const DEFAULT_KEY = '@default';

	/**
	 * The pending-map entry that holds every cursor key of the run: an item was left out.
	 *
	 * @var string
	 */
	public const HELD_KEY = '@held';

	/**
	 * Read once per proposal and once per run end, so the ledger needs only storage.
	 *
	 * @param OrObjectService $objectService OpenRegister's object store.
	 */
	public function __construct(
		private readonly OrObjectService $objectService,
	) {
	}//end __construct()

	/**
	 * The stored watermark of a cursor key: `cursorWatermark` for the empty key, else `cursorWatermarks[key]`.
	 *
	 * @param array  $synchronization The synchronization.
	 * @param string $key             The cursor key, '' for the synchronization's own cursor.
	 *
	 * @return string|null The watermark, or null when none is stored.
	 *
	 * @spec openspec/changes/flow-node-gaps/specs/flow-sync-steps/spec.md#requirement-one-synchronization-reads-many-scopes-each-with-its-own-cursor-req-fng-002
	 */
	public static function watermarkOf(array $synchronization, string $key): ?string {
		$value = $synchronization['cursorWatermark'] ?? null;
		if ($key !== '') {
			$value = ((array)($synchronization['cursorWatermarks'] ?? []))[$key] ?? null;
		}

		if (is_scalar($value) === false || (string)$value === '') {
			return null;
		}

		return (string)$value;
	}//end watermarkOf()

	/**
	 * Record what one read of a run proposes for a cursor key.
	 *
	 * A proposal for another run replaces the stored one: only the latest run
	 * can settle. Within a run the watermark only rises, `complete` follows
	 * the latest page, and a failed page holds the key for the rest of the run.
	 *
	 * @param ObjectEntity $synchronization The synchronization as stored.
	 * @param string       $runUuid         The run.
	 * @param CursorRead   $read            What the read saw.
	 *
	 * @return array<string, mixed> The pending entry of the key after this proposal.
	 *
	 * @spec openspec/changes/flow-node-gaps/specs/flow-sync-steps/spec.md#requirement-a-flow-advances-the-incremental-cursor-only-after-a-successful-run-req-fng-001
	 */
	public function propose(ObjectEntity $synchronization, string $runUuid, CursorRead $read): array {
		$data = (array)$synchronization->getObject();
		$pending = [];
		if ((string)($data['pendingCursorRun'] ?? '') === $runUuid) {
			$pending = (array)($data['pendingCursor'] ?? []);
		}

		$key = self::pendingKey(key: $read->key);
		$entry = (array)($pending[$key] ?? []) + ['watermark' => null, 'complete' => false, 'held' => false];
		if ($read->watermark !== null && ($entry['watermark'] === null || $read->watermark > (string)$entry['watermark'])) {
			$entry['watermark'] = $read->watermark;
		}

		$entry['complete'] = $read->complete;
		$entry['held'] = ($entry['held'] === true || $read->failed === true);
		$pending[$key] = $entry;

		$data['pendingCursorRun'] = $runUuid;
		$data['pendingCursor'] = $pending;
		$this->save(synchronization: $synchronization, data: $data);

		return $entry;
	}//end propose()

	/**
	 * Hold every cursor key of a run: an item it read was left out of the write.
	 *
	 * The run may still complete, but its cursors stay where they were, so the
	 * next run reads the left-out item again instead of skipping it for good.
	 *
	 * @param ObjectEntity $synchronization The synchronization as stored.
	 * @param string       $runUuid         The run.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/flow-node-gaps/specs/flow-sync-steps/spec.md#requirement-a-flow-advances-the-incremental-cursor-only-after-a-successful-run-req-fng-001
	 */
	public function holdRun(ObjectEntity $synchronization, string $runUuid): void {
		$data = (array)$synchronization->getObject();
		$pending = [];
		if ((string)($data['pendingCursorRun'] ?? '') === $runUuid) {
			$pending = (array)($data['pendingCursor'] ?? []);
		}

		$pending[self::HELD_KEY] = ['held' => true];
		$data['pendingCursorRun'] = $runUuid;
		$data['pendingCursor'] = $pending;
		$this->save(synchronization: $synchronization, data: $data);
	}//end holdRun()

	/**
	 * Settle every proposal a run left: apply it when the run completed, drop it otherwise.
	 *
	 * Idempotent: a settled synchronization no longer names the run, so a
	 * second terminal event for the same run finds nothing.
	 *
	 * @param string $runUuid   The run that ended.
	 * @param bool   $completed Whether it ended completed.
	 *
	 * @return array<int, array{synchronization: string, applied: array<string, string>}> What moved, per synchronization.
	 *
	 * @spec openspec/changes/flow-node-gaps/specs/flow-sync-steps/spec.md#requirement-a-flow-advances-the-incremental-cursor-only-after-a-successful-run-req-fng-001
	 */
	public function settle(string $runUuid, bool $completed): array {
		if (trim($runUuid) === '') {
			return [];
		}

		$found = $this->objectService->findAll(
			config: [
				'filters' => ['register' => 'integriq', 'schema' => 'synchronization', 'pendingCursorRun' => $runUuid],
				'limit' => 100,
			],
			// Engine bookkeeping on admin-only configuration, settled outside any user's organisation.
			_rbac: false,
			_multitenancy: false
		);

		$settled = [];
		foreach ((array)($found['results'] ?? $found) as $synchronization) {
			if ($synchronization instanceof ObjectEntity === false) {
				continue;
			}

			$data = (array)$synchronization->getObject();
			if ((string)($data['pendingCursorRun'] ?? '') !== $runUuid) {
				continue;
			}

			$applied = [];
			if ($completed === true) {
				[$data, $applied] = self::apply(data: $data);
			}

			$data['pendingCursorRun'] = null;
			$data['pendingCursor'] = null;
			$this->save(synchronization: $synchronization, data: $data);
			$settled[] = ['synchronization' => (string)$synchronization->getUuid(), 'applied' => $applied];
		}//end foreach

		return $settled;
	}//end settle()

	/**
	 * Move every complete, never-failed proposal into the stored watermarks; a watermark never moves back.
	 *
	 * Nothing moves when the run was held: it left an item out of the write.
	 *
	 * @param array<string, mixed> $data The synchronization's data.
	 *
	 * @return array{0: array<string, mixed>, 1: array<string, string>} The data and the watermarks applied, per key.
	 */
	private static function apply(array $data): array {
		$applied = [];
		$pending = (array)($data['pendingCursor'] ?? []);
		if (isset($pending[self::HELD_KEY]) === true) {
			return [$data, $applied];
		}

		foreach ($pending as $key => $entry) {
			$entry = (array)$entry;
			$watermark = $entry['watermark'] ?? null;
			if (($entry['complete'] ?? false) !== true || ($entry['held'] ?? false) === true || is_scalar($watermark) === false) {
				continue;
			}

			$cursorKey = '';
			if ((string)$key !== self::DEFAULT_KEY) {
				$cursorKey = (string)$key;
			}

			$stored = self::watermarkOf(synchronization: $data, key: $cursorKey);
			if ($stored !== null && (string)$watermark <= $stored) {
				continue;
			}

			$data = self::withWatermark(data: $data, key: $cursorKey, watermark: (string)$watermark);

			$applied[(string)$key] = (string)$watermark;
		}//end foreach

		return [$data, $applied];
	}//end apply()

	/**
	 * The data with a cursor key's watermark stored: `cursorWatermark` for the empty key, else `cursorWatermarks[key]`.
	 *
	 * @param array<string, mixed> $data      The synchronization's data.
	 * @param string               $key       The cursor key.
	 * @param string               $watermark The watermark.
	 *
	 * @return array<string, mixed> The data.
	 */
	private static function withWatermark(array $data, string $key, string $watermark): array {
		if ($key === '') {
			$data['cursorWatermark'] = $watermark;
			return $data;
		}

		$data['cursorWatermarks'] = array_merge((array)($data['cursorWatermarks'] ?? []), [$key => $watermark]);

		return $data;
	}//end withWatermark()

	/**
	 * The pending-map key of a cursor key.
	 *
	 * @param string $key The cursor key, '' for the synchronization's own cursor.
	 *
	 * @return string The map key.
	 */
	private static function pendingKey(string $key): string {
		if ($key === '') {
			return self::DEFAULT_KEY;
		}

		return $key;
	}//end pendingKey()

	/**
	 * Store the synchronization's data under its own uuid.
	 *
	 * @param ObjectEntity         $synchronization The synchronization as stored.
	 * @param array<string, mixed> $data            Its data, changed.
	 *
	 * @return void
	 *
	 * @SuppressWarnings(PHPMD.StaticAccess) RegisterSave builds the save options every register write uses.
	 */
	private function save(ObjectEntity $synchronization, array $data): void {
		unset($data['id'], $data['@self']);
		$this->objectService->saveObject(
			object: $data,
			options: RegisterSave::options(register: 'integriq', schema: 'synchronization', uuid: (string)$synchronization->getUuid()),
			// Engine bookkeeping on admin-only configuration (99-engine-config-lockdown).
			_rbac: false
		);
	}//end save()
}//end class
