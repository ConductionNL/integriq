<?php

/**
 * One CRM read of the Jira sync: changed AQ, BEHEER and BKISS issues into pipelinq.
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

use Psr\Log\NullLogger;

/**
 * The `run` step of jira-migration `importer/pipelines/crm.py`, incremental.
 *
 * Reads the CRM issues changed since the cursor, the projects' Epic and Sales
 * Kanaal issues (the lookups), every comment of each changed issue and the
 * Tempo accounts, builds the payloads with `CrmObjects` (scrub first) and
 * writes the SLA policy (once: an existing one is kept), then the leads, then
 * the tickets. The pipelines come
 * from the caller (pipelinq's crm-sales-and-service set, `CrmPipelines`). A
 * read that is not complete writes nothing: a lookup that is missing would
 * build a lead without its channel. The caller advances the cursor only after
 * a complete read. Counts only, never values.
 *
 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-the-sync-is-incremental-read-only-and-idempotent-req-jts-004
 */
final class CrmSync {
	/**
	 * Tempo accounts per page.
	 */
	private const ACCOUNTS_PAGE = 500;

	/**
	 * Constructor.
	 *
	 * @param SourceReader   $reader   The broker-backed source reader.
	 * @param ObjectUpserter $upserter The OpenRegister writer.
	 * @param NoteSink       $notes    The note sink (CaseNotes reads comments through it).
	 */
	public function __construct(
		private readonly SourceReader $reader,
		private readonly ObjectUpserter $upserter,
		private readonly NoteSink $notes,
	) {
	}//end __construct()

	/**
	 * Read, build and write one batch.
	 *
	 * @param array<string, mixed> $settings The `crm` settings: targets (`slaPolicies`, `leads`, `tickets`), `timeZone`.
	 * @param array<string, mixed> $run      `pipelines` ({sales, service} uuids), `userMap` (Atlassian account id => uid slug),
	 *                                       `cursor` (the stored cursor or null), `dryRun`, and optionally `assignees`
	 *                                       (CrmAssignees: the instance's accounts; absent for the importer's slug).
	 *
	 * @return array<string, mixed> Counts, plus `cursor` and `complete` for the caller.
	 *
	 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-the-sync-is-incremental-read-only-and-idempotent-req-jts-004
	 */
	public function sync(array $settings, array $run): array {
		$cursor  = ($run['cursor'] ?? null);
		$sources = $this->sources(cursor: $cursor, timeZone: (string)($settings['timeZone'] ?? 'Europe/Amsterdam'));
		if ($sources['complete'] === false) {
			return $sources['counts'] + ['written' => false, 'cursor' => $cursor];
		}

		$built   = $this->build(run: $run, sources: $sources);
		$changes = $this->writeAll(settings: ['dryRun' => ($run['dryRun'] === true)] + $settings, built: $built);

		return $sources['counts'] + [
			'written'    => true,
			'restricted' => $sources['restricted'],
			'cursor'     => $sources['cursor'],
			'changes'    => $changes,
		] + self::report(built: $built);
	}//end sync()

	/**
	 * Read the changed CRM issues, the epic and channel lookups, every Tempo account and the comments, in that order.
	 *
	 * @param string|null $cursor   The stored cursor.
	 * @param string      $timeZone The Jira site's time zone.
	 *
	 * @return array<string, mixed> `complete`, the change read's `counts` and `cursor`, the writable `issues`, `restricted`,
	 *                              `lookups`, `accounts` and `comments`.
	 */
	private function sources(string|null $cursor, string $timeZone): array {
		$reads    = $this->reads(cursor: $cursor, timeZone: $timeZone);
		$writable = (new JiraRestriction())->split(issues: $reads['changed']->items);
		$accounts = $this->accounts();
		$comments = $this->comments(issues: $writable['issues']);
		$complete = ($reads['changed']->complete && $reads['lookups']->complete && $accounts !== null && $comments !== null);
		$found    = ['lookups' => $reads['lookups']->items, 'accounts' => (array)$accounts, 'comments' => (array)$comments];

		return ['complete' => $complete, 'counts' => $reads['changed']->counts(), 'cursor' => $reads['changed']->cursor] + $writable + $found;
	}//end sources()

	/**
	 * The two Jira reads: the issues changed since the cursor, and the epics and sales channels.
	 *
	 * @param string|null $cursor   The stored cursor.
	 * @param string      $timeZone The Jira site's time zone.
	 *
	 * @return array<string, mixed> `changed` and `lookups`, each a PagedRead.
	 */
	private function reads(string|null $cursor, string $timeZone): array {
		$projects = array_merge([CrmObjects::LEAD_PROJECT], CrmObjects::TICKET_PROJECTS);
		$pager    = new JiraIssuePager(reader: $this->reader);
		$jql      = (new SyncCursor())->jql(cursor: $cursor, scope: ['projects' => $projects, 'timeZone' => $timeZone]);
		$changed  = $pager->fetch(jql: $jql, options: ['cursor' => $cursor]);
		$lookups  = $pager->fetch(
			jql: 'project in ("' . implode('", "', $projects) . '") AND issuetype in ("Epic", "Sales Kanaal") ORDER BY key ASC',
			options: ['fields' => ['summary', 'issuetype']]
		);

		return ['changed' => $changed, 'lookups' => $lookups];
	}//end reads()

	/**
	 * Build the SLA policy, leads and tickets of the read.
	 *
	 * @param array<string, mixed> $run     The run (`userMap`, `pipelines`, `assignees`).
	 * @param array<string, mixed> $sources The reads, from sources().
	 *
	 * @return array<string, mixed> What CrmObjects::build answers.
	 */
	private function build(array $run, array $sources): array {
		$customers = (new CrmPayloads())->customers(accounts: $sources['accounts']);
		$objects   = new CrmObjects(
			userMap: (array)($run['userMap'] ?? []),
			customers: $customers,
			pipelines: (array)$run['pipelines'],
			assignees: ($run['assignees'] ?? null)
		);

		return $objects->build(read: array_intersect_key($sources, ['issues' => true, 'lookups' => true, 'comments' => true]), migratedAt: gmdate('c'));
	}//end build()

	/**
	 * Write the SLA policy (create only), the leads and the tickets.
	 *
	 * @param array<string, mixed> $settings The `crm` targets, and `dryRun`.
	 * @param array<string, mixed> $built    The built objects.
	 *
	 * @return array<string, array<string, int>> Per kind: change => count.
	 */
	private function writeAll(array $settings, array $built): array {
		$dryRun  = ['dryRun' => $settings['dryRun']];
		$changes = [
			'slaPolicies' => [$this->createOnly(target: $dryRun + (array)($settings['slaPolicies'] ?? []), payload: $built['slaPolicy'])],
			'leads'       => [],
			'tickets'     => [],
		];
		foreach (['leads', 'tickets'] as $kind) {
			foreach ($built[$kind] as $payload) {
				$changes[$kind][] = $this->write(target: $dryRun + (array)($settings[$kind] ?? []), payload: self::owned(kind: $kind, payload: $payload));
			}
		}

		return array_map(fn (array $list): array => array_count_values($list), $changes);
	}//end writeAll()

	/**
	 * Mark what pipelinq owns after the create: a ticket's `agreement` clock is
	 * pipelinq's SLA engine's (it empties it without an SLA policy), so an update
	 * keeps the stored value instead of writing the importer's back every run.
	 *
	 * @param string               $kind    `leads` or `tickets`.
	 * @param array<string, mixed> $payload The payload.
	 *
	 * @return array<string, mixed> The payload.
	 *
	 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-the-sync-is-incremental-read-only-and-idempotent-req-jts-004
	 */
	private static function owned(string $kind, array $payload): array {
		if ($kind === 'tickets') {
			$payload['@self']['keep']['fields'] = ['agreement'];
		}

		return $payload;
	}//end owned()

	/**
	 * The build's report, secret-free.
	 *
	 * @param array<string, mixed> $built The built objects.
	 *
	 * @return array<string, mixed> Source counts, organisations, unmatched accounts, scrub findings and assignees.
	 */
	private static function report(array $built): array {
		return [
			'sourceCounts'      => $built['sourceCounts'],
			'organisations'     => $built['organisations'],
			'unmatchedAccounts' => $built['unmatchedAccounts'],
			'scrubFindings'     => $built['scrubFindings'],
			'assignees'         => $built['assignees'],
		];
	}//end report()

	/**
	 * Every Tempo account, or null when a page failed.
	 *
	 * @return array<int, array<string, mixed>>|null The accounts.
	 */
	private function accounts(): array|null {
		$accounts = [];
		$offset   = 0;
		do {
			$page = $this->accountsPage(offset: $offset);
			if ($page === null) {
				return null;
			}

			array_push($accounts, ...$page);
			$offset += self::ACCOUNTS_PAGE;
			$full    = (count($page) === self::ACCOUNTS_PAGE);
		} while ($full === true);

		return $accounts;
	}//end accounts()

	/**
	 * One page of Tempo accounts, or null when it could not be read.
	 *
	 * @param int $offset The first account of the page.
	 *
	 * @return list<array<string, mixed>>|null The accounts.
	 */
	private function accountsPage(int $offset): array|null {
		$query  = ['offset' => $offset, 'limit' => self::ACCOUNTS_PAGE];
		$answer = $this->reader->get(slug: TempoWorklogPager::SOURCE, request: ['endpoint' => '/accounts', 'query' => $query]);
		if ($answer['error'] !== '') {
			return null;
		}

		return array_values(array_filter((array)($answer['body']['results'] ?? []), 'is_array'));
	}//end accountsPage()

	/**
	 * Jira key => every comment of each issue, or null when one could not be read.
	 *
	 * @param array<int, array<string, mixed>> $issues The issues.
	 *
	 * @return array<string, array<int, array<string, mixed>>>|null The comments.
	 */
	private function comments(array $issues): array|null {
		$reader   = new CaseNotes(reader: $this->reader, sink: $this->notes);
		$comments = [];
		foreach ($issues as $issue) {
			$read = $reader->comments(issue: $issue);
			if ($read === null) {
				return null;
			}

			$comments[(string)($issue['key'] ?? '')] = $read;
		}

		return $comments;
	}//end comments()

	/**
	 * Write a payload only when it does not exist yet.
	 *
	 * The SLA policy is a draft an administrator completes and activates; a later
	 * run must not put it back to the draft, so an existing one is left alone.
	 *
	 * @param array<string, mixed> $target  `register`, `schema` and `dryRun`.
	 * @param array<string, mixed> $payload The payload.
	 *
	 * @return string created, kept or failed.
	 */
	private function createOnly(array $target, array $payload): string {
		$probe = $this->write(target: ['dryRun' => true] + $target, payload: $payload);
		if ($probe !== 'created') {
			return 'kept';
		}

		return $this->write(target: $target, payload: $payload);
	}//end createOnly()

	/**
	 * Upsert one payload; a failure is counted, never thrown (and, as before, not logged).
	 *
	 * @param array<string, mixed> $target  `register`, `schema` and `dryRun`.
	 * @param array<string, mixed> $payload The payload.
	 *
	 * @return string created, updated, unchanged or failed.
	 */
	private function write(array $target, array $payload): string {
		$writer = new TargetWrite(upserter: $this->upserter, logger: new NullLogger(), event: 'jira-tempo-sync.crm.write.failed');
		return $writer->write(target: $target, payload: $payload);
	}//end write()
}//end class
