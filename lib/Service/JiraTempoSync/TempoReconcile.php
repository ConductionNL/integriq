<?php

/**
 * The TimeEntry half of the weekly reconcile: marks an imported time entry whose
 * Tempo worklog is gone.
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

use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Design D5, TimeEntry half: Tempo has no delete feed, so the reconcile reads every
 * worklog Tempo still holds and sets humaniq's `sourceStatus` to `removed-in-tempo` on
 * an imported entry whose worklog is no longer listed, and back to `active` when it
 * returns. It never deletes. Only entries with origin `migration` and a name-based
 * (version 5) uuid are considered: those are the ids the importer and this sync derive
 * from a Tempo worklog id, so a hand booking or humaniq's own synthesised entries are
 * never touched. An incomplete Tempo read, or an empty one while entries exist, marks
 * nothing.
 *
 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-the-sync-is-incremental-read-only-and-idempotent-req-jts-004
 */
final class TempoReconcile {
	/**
	 * The humaniq TimeEntry field holding the source status.
	 */
	public const STATUS_FIELD = 'sourceStatus';

	/**
	 * The status of an entry whose worklog is gone.
	 */
	public const REMOVED = 'removed-in-tempo';

	/**
	 * The status of an entry whose worklog exists.
	 */
	public const ACTIVE = 'active';

	/**
	 * The pass in progress: the listed entry ids, the target and whether it is a dry run.
	 *
	 * @var array{listed: array<string, true>, target: array<string, mixed>, dryRun: bool}
	 */
	private array $pass = ['listed' => [], 'target' => [], 'dryRun' => true];

	/**
	 * Constructor.
	 *
	 * @param SyncSettings    $settings Settings.
	 * @param SourceReader    $reader   Reads Tempo.
	 * @param TimeEntryIndex  $entries  Lists the imported time entries.
	 * @param ObjectUpserter  $upserter Writes the mark.
	 * @param LoggerInterface $logger   Logs counts.
	 * @param StrippenkaartSync|null $strippenkaart The strippenkaart pass, run after the reconcile.
	 */
	public function __construct(
		private readonly SyncSettings $settings,
		private readonly SourceReader $reader,
		private readonly TimeEntryIndex $entries,
		private readonly ObjectUpserter $upserter,
		private readonly LoggerInterface $logger,
		private readonly StrippenkaartSync|null $strippenkaart=null,
	) {
	}//end __construct()

	/**
	 * Reconcile once.
	 *
	 * @param string $today The last day Tempo is read for (Y-m-d).
	 *
	 * @return array<string, mixed> Counts, or `['skipped' => reason]`.
	 *
	 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-the-sync-is-incremental-read-only-and-idempotent-req-jts-004
	 */
	public function run(string $today): array {
		$settings = $this->settings->settings();
		$counts   = ['skipped' => 'disabled'];
		if ($settings['enabled'] === true) {
			$counts = $this->reconcile(settings: $settings, today: $today);
		}

		$this->logger->info('jira-tempo-sync.reconcile.time-entries', $counts);
		$this->strippenkaart(today: $today);

		return $counts;
	}//end run()

	/**
	 * Run the strippenkaart pass; its failure is logged and never stops the reconcile.
	 *
	 * @param string $today The last day Tempo is read for (Y-m-d).
	 *
	 * @return void
	 */
	private function strippenkaart(string $today): void {
		try {
			$this->strippenkaart?->run(today: $today);
		} catch (Throwable $e) {
			$this->logger->error('jira-tempo-sync.strippenkaart.failed', ['exception' => get_class($e)]);
		}
	}//end strippenkaart()

	/**
	 * Compare the listed worklogs with the imported entries and mark the difference.
	 *
	 * @param array<string, mixed> $settings The settings.
	 * @param string               $today    The last day read.
	 *
	 * @return array<string, mixed> Counts, or `['skipped' => reason]`.
	 */
	private function reconcile(array $settings, string $today): array {
		$listed = $this->listedEntryIds(today: $today);
		if ($listed === null) {
			return ['skipped' => 'tempo-unreadable'];
		}

		$this->pass = ['listed' => $listed, 'target' => (array)$settings['timeEntries'], 'dryRun' => ($settings['dryRun'] !== false)];
		$entries    = $this->importedEntries();
		if ($listed === [] && $entries !== []) {
			return ['skipped' => 'tempo-empty'];
		}

		return $this->tally(entries: $entries);
	}//end reconcile()

	/**
	 * Settle every imported entry against the listed worklogs and count the outcomes.
	 *
	 * @param list<array<string, mixed>> $entries The imported entries.
	 *
	 * @return array<string, int> The counts.
	 */
	private function tally(array $entries): array {
		$counts = ['listed' => count($this->pass['listed']), 'entries' => count($entries), 'marked' => 0, 'restored' => 0, 'failed' => 0];
		foreach (array_filter(array_map(fn (array $entry): ?string => $this->settle(entry: $entry), $entries)) as $outcome) {
			$counts[$outcome]++;
		}

		return $counts;
	}//end tally()

	/**
	 * The imported time entries of the target.
	 *
	 * @return list<array<string, mixed>> The entries.
	 */
	private function importedEntries(): array {
		$target   = $this->pass['target'];
		$migrated = $this->entries->migrated(register: (string)($target['register'] ?? ''), schema: (string)($target['schema'] ?? ''));

		return array_values(array_filter($migrated, fn (array $entry): bool => $this->imported(entry: $entry)));
	}//end importedEntries()

	/**
	 * Bring one entry's status in line with Tempo.
	 *
	 * @param array<string, mixed> $entry The entry.
	 *
	 * @return string|null `marked`, `restored` or `failed`; null when nothing changes.
	 */
	private function settle(array $entry): string|null {
		$wanted = self::REMOVED;
		if (isset($this->pass['listed'][(string)$entry['id']]) === true) {
			$wanted = self::ACTIVE;
		}

		if (($entry[self::STATUS_FIELD] ?? self::ACTIVE) === $wanted) {
			return null;
		}

		if ($this->write(id: (string)$entry['id'], status: $wanted) === false) {
			return 'failed';
		}

		return [self::REMOVED => 'marked', self::ACTIVE => 'restored'][$wanted];
	}//end settle()

	/**
	 * Write the status, and only the status: humaniq lets that through a locked timesheet.
	 *
	 * @param string $id     The entry uuid.
	 * @param string $status The status.
	 *
	 * @return bool Whether the write was accepted.
	 */
	private function write(string $id, string $status): bool {
		try {
			$target = ['dryRun' => ($this->pass['dryRun'] === true)] + (array)$this->pass['target'];
			$this->upserter->upsert(target: $target, payload: ['@self' => ['id' => $id], self::STATUS_FIELD => $status]);
		} catch (Throwable) {
			return false;
		}

		return true;
	}//end write()

	/**
	 * The entry ids of every worklog Tempo lists, split parts included, or null when the read failed.
	 *
	 * @param string $today The last day read.
	 *
	 * @return array<string, true>|null Entry uuid => true.
	 */
	private function listedEntryIds(string $today): array|null {
		$read = (new TempoWorklogPager(reader: $this->reader, maxPages: 1000))->fetchAll(today: $today);
		if ($read->complete === false) {
			return null;
		}

		$ids = [];
		foreach ($read->items as $worklog) {
			foreach ((new WorklogIds())->entryIds(worklog: $worklog) as $id) {
				$ids[$id] = true;
			}
		}

		return $ids;
	}//end listedEntryIds()

	/**
	 * Whether an entry carries a name-based (version 5) uuid, as every imported entry does.
	 *
	 * @param array<string, mixed> $entry The entry.
	 *
	 * @return bool
	 */
	private function imported(array $entry): bool {
		return preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-5[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i', (string)($entry['id'] ?? '')) === 1;
	}//end imported()
}//end class
