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

use Throwable;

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
	 * @param array<string, mixed>                  $settings  The `crm` settings: targets (`slaPolicies`, `leads`, `tickets`), `timeZone`.
	 * @param array{sales: string, service: string} $pipelines The set's pipeline uuids.
	 * @param array<string, string>                 $userMap   Atlassian account id => uid slug.
	 * @param ?string                               $cursor    The stored cursor.
	 * @param bool                                  $dryRun    Whether to only report.
	 * @param CrmAssignees|null                     $assignees The instance's accounts, or null for the importer's slug.
	 *
	 * @return array<string, mixed> Counts, plus `cursor` and `complete` for the caller.
	 *
	 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-the-sync-is-incremental-read-only-and-idempotent-req-jts-004
	 */
	public function sync(array $settings, array $pipelines, array $userMap, ?string $cursor, bool $dryRun, ?CrmAssignees $assignees=null): array {
		$projects = array_merge([CrmObjects::LEAD_PROJECT], CrmObjects::TICKET_PROJECTS);
		$pager    = new JiraIssuePager(reader: $this->reader);
		$jql      = (new SyncCursor())->jql(
			cursor: $cursor,
			scope: ['projects' => $projects, 'timeZone' => (string)($settings['timeZone'] ?? 'Europe/Amsterdam')]
		);
		$changed  = $pager->fetch(jql: $jql, options: ['cursor' => $cursor]);
		$lookups  = $pager->fetch(
			jql: 'project in (' . implode(', ', $projects) . ') AND issuetype in ("Epic", "Sales Kanaal") ORDER BY key ASC',
			options: ['fields' => ['summary', 'issuetype']]
		);
		$writable = (new JiraRestriction())->split(issues: $changed->items);
		$accounts = $this->accounts();
		$comments = $this->comments(issues: $writable['issues']);
		if ($changed->complete === false || $lookups->complete === false || $accounts === null || $comments === null) {
			return $changed->counts() + ['written' => false, 'cursor' => $cursor];
		}

		$customers = (new CrmPayloads())->customers(accounts: $accounts);
		$objects   = new CrmObjects(userMap: $userMap, customers: $customers, pipelines: $pipelines, assignees: $assignees);
		$built   = $objects->build(issues: $writable['issues'], lookups: $lookups->items, comments: $comments, migratedAt: gmdate('c'));

		$changes = [
			'slaPolicies' => [$this->createOnly(target: (array)($settings['slaPolicies'] ?? []), payload: $built['slaPolicy'], dryRun: $dryRun)],
			'leads'       => [],
			'tickets'     => [],
		];
		foreach (['leads', 'tickets'] as $kind) {
			foreach ($built[$kind] as $payload) {
				$changes[$kind][] = $this->write(target: (array)($settings[$kind] ?? []), payload: $payload, dryRun: $dryRun);
			}
		}

		return $changed->counts() + [
			'written'           => true,
			'restricted'        => $writable['restricted'],
			'cursor'            => $changed->cursor,
			'changes'           => array_map(fn (array $list): array => array_count_values($list), $changes),
			'sourceCounts'      => $built['sourceCounts'],
			'organisations'     => $built['organisations'],
			'unmatchedAccounts' => $built['unmatchedAccounts'],
			'scrubFindings'     => $built['scrubFindings'],
			'assignees'         => $built['assignees'],
		];
	}//end sync()

	/**
	 * Every Tempo account, or null when a page failed.
	 *
	 * @return array<int, array<string, mixed>>|null The accounts.
	 */
	private function accounts(): array|null {
		$accounts = [];
		$offset   = 0;
		do {
			$answer = $this->reader->get(
				slug: TempoWorklogPager::SOURCE,
				endpoint: '/accounts',
				query: ['offset' => $offset, 'limit' => self::ACCOUNTS_PAGE]
			);
			if ($answer['error'] !== '') {
				return null;
			}

			$page = array_values(array_filter((array)($answer['body']['results'] ?? []), 'is_array'));
			array_push($accounts, ...$page);
			$offset += self::ACCOUNTS_PAGE;
			$full    = (count($page) === self::ACCOUNTS_PAGE);
		} while ($full === true);

		return $accounts;
	}//end accounts()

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
	 * @param array<string, mixed> $target  `register` and `schema`.
	 * @param array<string, mixed> $payload The payload.
	 * @param bool                 $dryRun  Whether to only report.
	 *
	 * @return string created, kept or failed.
	 */
	private function createOnly(array $target, array $payload, bool $dryRun): string {
		$probe = $this->write(target: $target, payload: $payload, dryRun: true);
		if ($probe !== 'created') {
			return 'kept';
		}

		return $this->write(target: $target, payload: $payload, dryRun: $dryRun);
	}//end createOnly()

	/**
	 * Upsert one payload; a failure is counted, never thrown.
	 *
	 * @param array<string, mixed> $target  `register` and `schema`.
	 * @param array<string, mixed> $payload The payload.
	 * @param bool                 $dryRun  Whether to only report.
	 *
	 * @return string created, updated, unchanged or failed.
	 */
	private function write(array $target, array $payload, bool $dryRun): string {
		try {
			return $this->upserter->upsert(
				register: (string)($target['register'] ?? ''),
				schema: (string)($target['schema'] ?? ''),
				payload: $payload,
				dryRun: $dryRun
			);
		} catch (Throwable) {
			return 'failed';
		}
	}//end write()
}//end class
