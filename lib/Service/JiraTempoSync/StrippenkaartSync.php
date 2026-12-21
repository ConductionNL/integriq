<?php

/**
 * Keeps the shillinq prepaid pools in step with the Tempo strippenkaarten.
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

/**
 * The nightly strippenkaart pass (task 2.6): read every card, its bundles, the
 * issues booked on it and all worklogs, rebuild the pools and drawdowns with
 * {@see StrippenkaartMapper}, and upsert them. Unchanged objects are skipped by
 * the upsert, so a second pass changes nothing.
 *
 * A pool's balance depends on every worklog on its card, so this is a full
 * pass, not an incremental one: it runs with the nightly reconcile, off until
 * `strippenkaart.enabled` is set, and writes nothing unless every read was
 * complete. Pools go before drawdowns, because a drawdown points at its pool.
 *
 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-strippenkaarten-become-shillinq-prepaid-pools-req-jts-021
 */
final class StrippenkaartSync {
	/**
	 * Tempo accounts per page.
	 */
	private const ACCOUNTS_PAGE = 500;

	/**
	 * Constructor.
	 *
	 * @param SyncSettings    $settings The sync settings.
	 * @param SourceReader    $reader   Reads Jira and Tempo.
	 * @param ObjectUpserter  $upserter Writes shillinq objects.
	 * @param LoggerInterface $logger   Counts, never values.
	 */
	public function __construct(
		private readonly SyncSettings $settings,
		private readonly SourceReader $reader,
		private readonly ObjectUpserter $upserter,
		private readonly LoggerInterface $logger,
	) {
	}//end __construct()

	/**
	 * Run the pass when the sync and the strippenkaart read are on.
	 *
	 * @param string $today The day to read worklogs up to, `Y-m-d`.
	 *
	 * @return array<string, mixed> Counts.
	 *
	 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-strippenkaarten-become-shillinq-prepaid-pools-req-jts-021
	 */
	public function run(string $today): array {
		$settings = $this->settings->settings();
		$counts   = ['skipped' => 'disabled'];
		if ($settings['enabled'] === true && $settings['strippenkaart']['enabled'] === true) {
			$counts = $this->sync(settings: $settings, today: $today);
		}

		$this->logger->info('jira-tempo-sync.strippenkaart', $counts);

		return $counts;
	}//end run()

	/**
	 * Read, map and write.
	 *
	 * @param array<string, mixed> $settings The settings.
	 * @param string               $today    The last worklog day.
	 *
	 * @return array<string, mixed> Counts.
	 */
	private function sync(array $settings, string $today): array {
		$accounts = $this->accounts();
		if ($accounts === null) {
			return ['skipped' => 'tempo-unreadable'];
		}

		$cards = new StrippenkaartCards(accounts: $accounts);
		$read  = $this->read(cards: $cards, today: $today);
		if ($read === null) {
			return ['skipped' => 'incomplete-read'];
		}

		$dryRun = ($settings['dryRun'] !== false);
		$built  = (new StrippenkaartMapper(cards: $cards))->build(read: $read);
		$target = (array)$settings['strippenkaart'];

		return $built['counts'] + [
			'dryRun'          => $dryRun,
			'poolChanges'     => $this->writeAll(target: ['dryRun' => $dryRun] + (array)$target['pools'], payloads: $built['pools']),
			'drawdownChanges' => $this->writeAll(target: ['dryRun' => $dryRun] + (array)$target['drawdowns'], payloads: $built['drawdowns']),
		];
	}//end sync()

	/**
	 * The bundles, the issues booked on a card and all worklogs; null when one read is incomplete.
	 *
	 * @param StrippenkaartCards $cards The cards.
	 * @param string             $today The last worklog day.
	 *
	 * @return array<string, list<array<string, mixed>>>|null `budgetIssues`, `cardIssues` and `worklogs`.
	 */
	private function read(StrippenkaartCards $cards, string $today): array|null {
		$ids = $cards->accountIds();
		if ($ids === []) {
			return ['budgetIssues' => [], 'cardIssues' => [], 'worklogs' => []];
		}

		$pager  = new JiraIssuePager(reader: $this->reader);
		$fields = ['issuetype', 'created', StrippenkaartCards::ACCOUNT_FIELD, StrippenkaartCards::BUDGET_FIELD];
		$reads  = [
			'budgetIssues' => $pager->fetch(
				jql: 'project = ' . StrippenkaartCards::BUDGET_PROJECT . ' AND issuetype = "' . StrippenkaartCards::BUDGET_TYPE . '" ORDER BY key ASC',
				options: ['fields' => $fields]
			),
			'cardIssues'   => $pager->fetch(jql: self::cardIssuesJql(ids: $ids), options: ['fields' => $fields]),
			'worklogs'     => (new TempoWorklogPager(reader: $this->reader, maxPages: 1000))->fetchAll(today: $today),
		];
		foreach ($reads as $read) {
			if ($read->complete === false) {
				return null;
			}
		}

		return array_map(static fn (PagedRead $read): array => $read->items, $reads);
	}//end read()

	/**
	 * The JQL of every issue whose Account field is one of the cards.
	 *
	 * @param list<string> $ids The Tempo account ids.
	 *
	 * @return string The JQL.
	 *
	 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-strippenkaarten-become-shillinq-prepaid-pools-req-jts-021
	 */
	public static function cardIssuesJql(array $ids): string {
		$number = (int)substr(StrippenkaartCards::ACCOUNT_FIELD, strlen('customfield_'));
		$ids    = array_map('intval', $ids);
		sort($ids);

		return 'cf[' . $number . '] in (' . implode(', ', $ids) . ') ORDER BY key ASC';
	}//end cardIssuesJql()

	/**
	 * All Tempo accounts, or null when a page could not be read.
	 *
	 * @return list<array<string, mixed>>|null The accounts.
	 */
	private function accounts(): array|null {
		$accounts = [];
		do {
			$answer = $this->reader->get(
				slug: TempoWorklogPager::SOURCE,
				request: ['endpoint' => '/accounts', 'query' => ['offset' => count($accounts), 'limit' => self::ACCOUNTS_PAGE]]
			);
			if ($answer['error'] !== '') {
				return null;
			}

			$page = array_values(array_filter((array)($answer['body']['results'] ?? []), 'is_array'));
			array_push($accounts, ...$page);
			$full = (count($page) === self::ACCOUNTS_PAGE);
		} while ($full === true);

		return $accounts;
	}//end accounts()

	/**
	 * Upsert each payload; count the changes.
	 *
	 * @param array<string, mixed>       $target   `{register, schema, dryRun}`.
	 * @param list<array<string, mixed>> $payloads The objects.
	 *
	 * @return array<string, int> Change => count.
	 */
	private function writeAll(array $target, array $payloads): array {
		$writer  = new TargetWrite(upserter: $this->upserter, logger: $this->logger, event: 'jira-tempo-sync.strippenkaart.write.failed');
		$changes = array_map(static fn (array $payload): string => $writer->write(target: $target, payload: $payload), $payloads);

		return array_count_values($changes);
	}//end writeAll()
}//end class
