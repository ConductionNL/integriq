<?php

/**
 * Maps Tempo strippenkaarten onto shillinq prepaid pools and their drawdowns.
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

/**
 * One shillinq `RetainerPool` per strippenkaart and one `RetainerDrawdown` per
 * worklog that draws on it, with the ids and fields of jira-migration's
 * `importer/pipelines/strippenkaart.py`, so the historical load and the live
 * sync land on the same objects.
 *
 * Bought hours are the sum of the card's bundles (a negative bundle is a
 * correction). The opening balance is bought minus drawn. Jira holds no price,
 * so the pool counts in hours. A card with no bundle, no worklog and no issue
 * has no start date and nothing to carry over: it is counted and skipped.
 * A drawdown's `timeEntryId` is the id the worklog sync gives the humaniq
 * time entry, so the two join. Pure: no I/O.
 *
 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-strippenkaarten-become-shillinq-prepaid-pools-req-jts-021
 */
final class StrippenkaartMapper {
	/**
	 * The low-balance signal: 10% of the bought hours.
	 */
	public const LOW_BALANCE_RATIO = 0.10;

	/**
	 * The shillinq administration the pools belong to.
	 */
	public const ADMINISTRATION = 'conduction';

	/**
	 * Card key => drawn hours, first and last worklog day.
	 *
	 * @var array<string, array{hours: float, first: string|null, last: string|null}>
	 */
	private array $use = [];

	/**
	 * Constructor.
	 *
	 * @param StrippenkaartCards $cards The cards.
	 * @param JiraIds            $ids   The deterministic ids.
	 */
	public function __construct(
		private readonly StrippenkaartCards $cards,
		private readonly JiraIds $ids=new JiraIds(),
	) {
	}//end __construct()

	/**
	 * The pools and drawdowns, with the importer's counts.
	 *
	 * @param array<string, list<array<string, mixed>>> $read `budgetIssues`, `cardIssues` and `worklogs`.
	 *
	 * @return array{pools: list<array<string, mixed>>, drawdowns: list<array<string, mixed>>, counts: array<string, int|float>} The objects.
	 *
	 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-strippenkaarten-become-shillinq-prepaid-pools-req-jts-021
	 */
	public function build(array $read): array {
		$this->use  = [];
		$bundles   = $this->cards->bundles(issues: $read['budgetIssues']);
		$drawdowns = $this->drawdowns(worklogs: $read['worklogs'], issueCards: $this->cards->issueCards(issues: $read['cardIssues']));
		$first     = $this->cards->firstIssueDays(issues: $read['cardIssues']);
		$pools     = [];
		foreach ($this->cards->cards() as $key => $account) {
			$pools[] = $this->pool(account: $account, bundles: ($bundles[$key] ?? []), firstIssue: ($first[$key] ?? null));
		}

		$kept = array_values(array_filter($pools, static fn (array $pool): bool => $pool['periodStart'] !== null));

		$built = [
			'bundles'    => $bundles,
			'skipped'    => (count($pools) - count($kept)),
			'drawnHours' => array_sum(array_column($this->use, 'hours')),
		] + $drawdowns;

		return ['pools' => $kept, 'drawdowns' => $drawdowns['objects'], 'counts' => self::counts(pools: $kept, built: $built)];
	}//end build()

	/**
	 * The id of a card's pool.
	 *
	 * @param string $cardKey The Tempo account key.
	 *
	 * @return string The uuid.
	 *
	 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-strippenkaarten-become-shillinq-prepaid-pools-req-jts-021
	 */
	public function poolId(string $cardKey): string {
		return $this->ids->uuid(kind: 'shillinq-strippenkaart', ident: $cardKey);
	}//end poolId()

	/**
	 * One drawdown per worklog on a card, in worklog order.
	 *
	 * @param list<array<string, mixed>> $worklogs   The worklogs.
	 * @param array<string, string>      $issueCards Issue id => card key.
	 *
	 * @return array{objects: list<array<string, mixed>>, viaAttribute: int, viaIssue: int} Drawdowns and how they were found.
	 */
	private function drawdowns(array $worklogs, array $issueCards): array {
		$out = ['objects' => [], 'viaAttribute' => 0, 'viaIssue' => 0];
		foreach ($worklogs as $worklog) {
			$card = $this->cards->worklogCard(worklog: $worklog, issueCards: $issueCards);
			if ($card === null || isset($worklog['tempoWorklogId']) === false) {
				continue;
			}

			$via = match ($this->cards->attribute(worklog: $worklog)) {
				null => 'viaIssue',
				default => 'viaAttribute',
			};
			$out[$via]++;
			$out['objects'][] = $this->drawdown(worklog: $worklog, cardKey: $card);
			$this->used(cardKey: $card, worklog: $worklog);
		}

		return $out;
	}//end drawdowns()

	/**
	 * Count a worklog's hours and day on its card.
	 *
	 * @param string               $cardKey The card.
	 * @param array<string, mixed> $worklog The worklog.
	 *
	 * @return void
	 */
	private function used(string $cardKey, array $worklog): void {
		$use = ($this->use[$cardKey] ?? ['hours' => 0.0, 'first' => null, 'last' => null]);
		$use['hours'] += self::hours(worklog: $worklog);
		$day           = (string)($worklog['startDate'] ?? '');
		if ($day !== '') {
			$use['first'] = min(($use['first'] ?? $day), $day);
			$use['last']  = max(($use['last'] ?? $day), $day);
		}

		$this->use[$cardKey] = $use;
	}//end used()

	/**
	 * The drawdown of one worklog.
	 *
	 * @param array<string, mixed> $worklog The worklog.
	 * @param string               $cardKey The card it draws on.
	 *
	 * @return array<string, mixed> The `RetainerDrawdown`.
	 */
	private function drawdown(array $worklog, string $cardKey): array {
		$worklogId = $worklog['tempoWorklogId'];

		return [
			'@self'            => ['id' => $this->ids->uuid(kind: 'shillinq-strippenkaart-drawdown', ident: $worklogId)],
			'drawdownId'       => 'tempo-worklog:' . $worklogId,
			'poolId'           => $this->poolId(cardKey: $cardKey),
			'timeEntryId'      => $this->ids->uuid(kind: 'worklog', ident: $worklogId),
			'drawdownDate'     => ($worklog['startDate'] ?? null),
			'hoursOrAmount'    => round(self::hours(worklog: $worklog), 2),
			'drawdownRate'     => null,
			'drawdownAmount'   => null,
			'administrationId' => self::ADMINISTRATION,
			'status'           => 'materialized',
		];
	}//end drawdown()

	/**
	 * The pool of one card.
	 *
	 * @param array<string, mixed>                                              $account    The Tempo account.
	 * @param list<array{issue: string|null, hours: float, date: string|null}> $bundles    Its bundles.
	 * @param string|null                                                       $firstIssue The day of its earliest issue.
	 *
	 * @return array<string, mixed> The `RetainerPool`.
	 */
	private function pool(array $account, array $bundles, string|null $firstIssue): array {
		$key       = (string)$account['key'];
		$use       = ($this->use[$key] ?? ['hours' => 0.0, 'first' => null, 'last' => null]);
		$purchased = round(array_sum(array_column($bundles, 'hours')), 2);
		$closed    = (($account['status'] ?? null) !== 'OPEN');
		$customer  = (array)($account['customer'] ?? []);
		$starts    = array_values(array_filter(array_merge(array_column($bundles, 'date'), [$use['first'], $firstIssue]), 'is_string'));

		return [
			'@self'                    => ['id' => $this->poolId(cardKey: $key)],
			'poolId'                   => $key,
			'poolKind'                 => 'prepaid',
			'clientId'                 => ($customer['key'] ?? null),
			'periodStart'              => self::earliest(days: $starts),
			'periodEnd'                => match ($closed) {
				true => $use['last'],
				false => null,
			},
			'purchasedHours'           => $purchased,
			'openingBalanceHours'      => round($purchased - $use['hours'], 2),
			'lowBalanceThresholdHours' => round($purchased * self::LOW_BALANCE_RATIO, 2),
			'poolAmount'               => null,
			'currency'                 => 'EUR',
			'retainerRate'             => null,
			'retainerRateUnit'         => 'hour',
			'rolloverPolicy'           => ['resetBalance' => false],
			'administrationId'         => self::ADMINISTRATION,
			'status'                   => match ($closed) {
				true => 'closed',
				false => 'active',
			},
			'externalReference'        => 'tempo-account:' . $key,
			'bundles'                  => array_map(
				static fn (array $bundle): array => ['reference' => $bundle['issue'], 'hours' => $bundle['hours'], 'date' => $bundle['date']],
				$bundles
			),
		];
	}//end pool()

	/**
	 * The importer's counts.
	 *
	 * @param list<array<string, mixed>> $pools The kept pools.
	 * @param array<string, mixed>       $built Bundles, skipped cards, drawdowns.
	 *
	 * @return array<string, int|float> The counts.
	 */
	private static function counts(array $pools, array $built): array {
		$bundles = array_merge([], ...array_values($built['bundles']));

		return [
			'cards'                    => (count($pools) + $built['skipped']),
			'cardsWithBundles'         => count(array_filter($built['bundles'])),
			'emptyCardsSkipped'        => $built['skipped'],
			'bundles'                  => count($bundles),
			'correctionBundles'        => count(array_filter($bundles, static fn (array $b): bool => $b['hours'] < 0)),
			'purchasedHours'           => round(array_sum(array_column($pools, 'purchasedHours')), 2),
			'drawdowns'                => count($built['objects']),
			'drawnHours'               => round($built['drawnHours'], 2),
			'drawdownsViaAttribute'    => $built['viaAttribute'],
			'drawdownsViaIssueAccount' => $built['viaIssue'],
			'remainingHours'           => round(array_sum(array_column($pools, 'openingBalanceHours')), 2),
			'overdrawnCards'           => count(array_filter($pools, static fn (array $pool): bool => $pool['openingBalanceHours'] < 0)),
			'activeCards'              => count(array_filter($pools, static fn (array $pool): bool => $pool['status'] === 'active')),
		];
	}//end counts()

	/**
	 * The earliest day, or null for none.
	 *
	 * @param list<string> $days The days.
	 *
	 * @return string|null The earliest.
	 */
	private static function earliest(array $days): string|null {
		if ($days === []) {
			return null;
		}

		return min($days);
	}//end earliest()

	/**
	 * A worklog's hours.
	 *
	 * @param array<string, mixed> $worklog The worklog.
	 *
	 * @return float The hours.
	 */
	private static function hours(array $worklog): float {
		return ((float)($worklog['timeSpentSeconds'] ?? 0) / 3600);
	}//end hours()
}//end class
