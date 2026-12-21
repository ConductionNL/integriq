<?php

/**
 * Indexes the Tempo strippenkaarten, their bought bundles and what draws on them.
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
 * The read side of a strippenkaart (prepaid hour card), as jira-migration's
 * `importer/pipelines/strippenkaart.py` reads it.
 *
 * A card is a Tempo account in the category `Strippenkaart`. A bought bundle
 * is a Jira issue of type `Budget` whose `Account` field points at the card,
 * with the hours in the `Budget` field. A worklog draws on the card its own
 * `_Acount_` attribute names; without that attribute it draws on the card of
 * its issue's `Account`. Pure: no I/O.
 *
 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-strippenkaarten-become-shillinq-prepaid-pools-req-jts-021
 */
final class StrippenkaartCards {
	/**
	 * The Tempo account category that marks a strippenkaart.
	 */
	public const CATEGORY = 'Strippenkaart';

	/**
	 * The Jira issue type of a bought bundle.
	 */
	public const BUDGET_TYPE = 'Budget';

	/**
	 * The Jira project that holds the bundles.
	 */
	public const BUDGET_PROJECT = 'BUDGET';

	/**
	 * The Jira field that holds an issue's Tempo account.
	 */
	public const ACCOUNT_FIELD = 'customfield_10028';

	/**
	 * The Jira field that holds a bundle's hours.
	 */
	public const BUDGET_FIELD = 'customfield_10084';

	/**
	 * The worklog attribute that books a worklog on an account.
	 */
	public const ACCOUNT_ATTRIBUTE = '_Acount_';

	/**
	 * Card key => Tempo account row.
	 *
	 * @var array<string, array<string, mixed>>
	 */
	private array $cards = [];

	/**
	 * Tempo account id => card key.
	 *
	 * @var array<string, string>
	 */
	private array $keyById = [];

	/**
	 * Constructor.
	 *
	 * @param array<int|string, mixed> $accounts The Tempo accounts, bare or under `results`.
	 */
	public function __construct(array $accounts) {
		$rows = $accounts;
		if (isset($accounts['results']) === true && is_array($accounts['results']) === true) {
			$rows = $accounts['results'];
		}

		foreach (array_filter($rows, static fn (mixed $row): bool => self::isCard(row: $row)) as $row) {
			$key = (string)$row['key'];
			$this->cards[$key] = $row;
			if (isset($row['id']) === true) {
				$this->keyById[(string)$row['id']] = $key;
			}
		}

		ksort($this->cards, SORT_STRING);
	}//end __construct()

	/**
	 * The cards, by key, in key order.
	 *
	 * @return array<string, array<string, mixed>> Card key => Tempo account.
	 *
	 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-strippenkaarten-become-shillinq-prepaid-pools-req-jts-021
	 */
	public function cards(): array {
		return $this->cards;
	}//end cards()

	/**
	 * The Tempo account ids of the cards, for the Jira query on the Account field.
	 *
	 * @return list<string> The ids.
	 *
	 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-strippenkaarten-become-shillinq-prepaid-pools-req-jts-021
	 */
	public function accountIds(): array {
		return array_map('strval', array_keys($this->keyById));
	}//end accountIds()

	/**
	 * The card an issue's Account field points at.
	 *
	 * @param array<string, mixed> $issue The Jira issue.
	 *
	 * @return string|null The card key.
	 *
	 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-strippenkaarten-become-shillinq-prepaid-pools-req-jts-021
	 */
	public function issueCard(array $issue): string|null {
		$field = ($issue['fields'][self::ACCOUNT_FIELD] ?? null);
		if (is_array($field) === false || isset($field['id']) === false) {
			return null;
		}

		return ($this->keyById[(string)$field['id']] ?? null);
	}//end issueCard()

	/**
	 * The bought bundles per card, oldest first.
	 *
	 * @param list<array<string, mixed>> $issues The Budget issues.
	 *
	 * @return array<string, list<array{issue: string|null, hours: float, date: string|null}>> Card key => bundles.
	 *
	 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-strippenkaarten-become-shillinq-prepaid-pools-req-jts-021
	 */
	public function bundles(array $issues): array {
		$bundles = [];
		foreach ($issues as $issue) {
			$card  = $this->issueCard(issue: $issue);
			$hours = ($issue['fields'][self::BUDGET_FIELD] ?? null);
			if ($card === null || is_numeric($hours) === false || self::isBudget(issue: $issue) === false) {
				continue;
			}

			$bundles[$card][] = [
				'issue' => self::key(issue: $issue),
				'hours' => (float)$hours,
				'date'  => self::day(value: $issue['fields']['created'] ?? null),
			];
		}

		return array_map(static fn (array $rows): array => self::sorted(bundles: $rows), $bundles);
	}//end bundles()

	/**
	 * Jira issue id => card key, for the issues whose Account is a card.
	 *
	 * @param list<array<string, mixed>> $issues The issues.
	 *
	 * @return array<string, string> Issue id => card key.
	 *
	 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-strippenkaarten-become-shillinq-prepaid-pools-req-jts-021
	 */
	public function issueCards(array $issues): array {
		$out = [];
		foreach ($issues as $issue) {
			$card = $this->issueCard(issue: $issue);
			if ($card !== null && isset($issue['id']) === true) {
				$out[(string)$issue['id']] = $card;
			}
		}

		return $out;
	}//end issueCards()

	/**
	 * Card key => the creation day of its earliest issue.
	 *
	 * A card with neither a bundle nor a worklog still starts somewhere.
	 *
	 * @param list<array<string, mixed>> $issues The issues.
	 *
	 * @return array<string, string> Card key => `Y-m-d`.
	 *
	 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-strippenkaarten-become-shillinq-prepaid-pools-req-jts-021
	 */
	public function firstIssueDays(array $issues): array {
		$first = [];
		foreach ($issues as $issue) {
			$card = $this->issueCard(issue: $issue);
			$day  = self::day(value: $issue['fields']['created'] ?? null);
			if ($card !== null && $day !== null) {
				$first[$card] = min(($first[$card] ?? $day), $day);
			}
		}

		return $first;
	}//end firstIssueDays()

	/**
	 * The card a worklog draws on: its own account attribute first, else its issue's.
	 *
	 * @param array<string, mixed>  $worklog    The Tempo worklog.
	 * @param array<string, string> $issueCards Issue id => card key.
	 *
	 * @return string|null The card key.
	 *
	 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-strippenkaarten-become-shillinq-prepaid-pools-req-jts-021
	 */
	public function worklogCard(array $worklog, array $issueCards): string|null {
		$attribute = $this->attribute(worklog: $worklog);
		if ($attribute !== null) {
			return match (isset($this->cards[$attribute])) {
				true => $attribute,
				false => null,
			};
		}

		return ($issueCards[(string)($worklog['issue']['id'] ?? '')] ?? null);
	}//end worklogCard()

	/**
	 * The worklog's account attribute, or null when it sets none.
	 *
	 * @param array<string, mixed> $worklog The Tempo worklog.
	 *
	 * @return string|null The account key.
	 *
	 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-strippenkaarten-become-shillinq-prepaid-pools-req-jts-021
	 */
	public function attribute(array $worklog): string|null {
		foreach ((array)($worklog['attributes']['values'] ?? []) as $value) {
			if (is_array($value) === true && ($value['key'] ?? null) === self::ACCOUNT_ATTRIBUTE) {
				$found = ($value['value'] ?? null);
				return match (is_scalar($found) === true && (string)$found !== '') {
					true => (string)$found,
					false => null,
				};
			}
		}

		return null;
	}//end attribute()

	/**
	 * Whether a Tempo account row is a strippenkaart.
	 *
	 * @param mixed $row The row.
	 *
	 * @return bool True for a card.
	 */
	private static function isCard(mixed $row): bool {
		if (is_array($row) === false || ($row['key'] ?? '') === '' || ($row['key'] ?? null) === null) {
			return false;
		}

		return is_array($row['category'] ?? null) === true && trim((string)($row['category']['name'] ?? '')) === self::CATEGORY;
	}//end isCard()

	/**
	 * Whether an issue is a Budget issue.
	 *
	 * @param array<string, mixed> $issue The issue.
	 *
	 * @return bool True for a bundle.
	 */
	private static function isBudget(array $issue): bool {
		return ($issue['fields']['issuetype']['name'] ?? null) === self::BUDGET_TYPE;
	}//end isBudget()

	/**
	 * The issue key, or null.
	 *
	 * @param array<string, mixed> $issue The issue.
	 *
	 * @return string|null The key.
	 */
	private static function key(array $issue): string|null {
		return match (isset($issue['key'])) {
			true => (string)$issue['key'],
			false => null,
		};
	}//end key()

	/**
	 * The `Y-m-d` day of a Jira timestamp, or null.
	 *
	 * @param mixed $value The timestamp.
	 *
	 * @return string|null The day.
	 */
	private static function day(mixed $value): string|null {
		if (is_scalar($value) === false || (string)$value === '') {
			return null;
		}

		return substr((string)$value, 0, 10);
	}//end day()

	/**
	 * Bundles by date, then key, the way the importer sorts them.
	 *
	 * @param list<array{issue: string|null, hours: float, date: string|null}> $bundles The bundles.
	 *
	 * @return list<array{issue: string|null, hours: float, date: string|null}> Sorted.
	 */
	private static function sorted(array $bundles): array {
		usort($bundles, static fn (array $a, array $b): int => [($a['date'] ?? ''), (string)$a['issue']] <=> [($b['date'] ?? ''), (string)$b['issue']]);

		return $bundles;
	}//end sorted()
}//end class
