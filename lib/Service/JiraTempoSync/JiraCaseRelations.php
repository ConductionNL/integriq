<?php

/**
 * The parent and the linked cases of a dossiq Issue case, from Jira.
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
 * A port of the importer's `keep_known_parents()` and `link_relations()`
 * (jira-migration `importer/pipelines/cases.py`), for one issue at a time.
 *
 * The parent issue is `parentCase`. A `Blocks` link puts the blocking case in
 * the blocked case's `blockingCases` ("waits on"); every other link type puts
 * the other case in `associatedCases` ("hangt samen met"). Jira reports a link
 * on both of its issues, so each case gets from its own links what the
 * importer's two-sided pass gives it. A relation is only written to a case that
 * exists or is written in the same pass: one to an issue outside the sync would
 * point at a case that may never exist, so it is left out, as the importer
 * leaves it out, until a later read of the issue finds the other case.
 *
 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-a-case-names-its-parent-and-linked-cases-req-jts-013
 */
final class JiraCaseRelations {

	/**
	 * The Jira link type whose direction matters: the inward issue waits on the outward one.
	 */
	public const BLOCKS = 'blocks';

	/**
	 * Case uuid => whether it exists, per instance.
	 *
	 * @var array<string, bool>
	 */
	private array $known = [];

	/**
	 * Constructor.
	 *
	 * @param CaseIndex $index Finds a stored case by uuid.
	 */
	public function __construct(
		private readonly CaseIndex $index,
	) {
	}//end __construct()

	/**
	 * The issues with every parent before its children, otherwise in read order.
	 *
	 * @param list<array<string, mixed>> $issues The issues of one read.
	 *
	 * @return list<array<string, mixed>> The issues, parents first.
	 *
	 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-a-case-names-its-parent-and-linked-cases-req-jts-013
	 */
	public function parentsFirst(array $issues): array {
		$parentOf = [];
		foreach ($issues as $issue) {
			$parentOf[(string) ($issue['id'] ?? '')] = (string) ($issue['fields']['parent']['id'] ?? '');
		}

		$depths = [];
		foreach ($issues as $order => $issue) {
			$depth = 0;
			$id    = (string) ($issue['id'] ?? '');
			$seen  = [$id => true];
			while (isset($parentOf[($parentOf[$id] ?? '')]) === true && isset($seen[$parentOf[$id]]) === false) {
				$id        = $parentOf[$id];
				$seen[$id] = true;
				$depth++;
			}

			$depths[] = [$depth, $order];
		}

		$sorted = $depths;
		sort($sorted);

		return array_map(static fn (array $pair): array => $issues[$pair[1]], $sorted);
	}//end parentsFirst()

	/**
	 * The case with its `parentCase`, `blockingCases` and `associatedCases`.
	 *
	 * @param array<string, mixed> $case    The case payload.
	 * @param array<string, mixed> $issue   The Jira issue.
	 * @param array<string, true>  $pending Case uuids written in this pass, so they exist by its end.
	 *
	 * @return array<string, mixed> The case.
	 *
	 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-a-case-names-its-parent-and-linked-cases-req-jts-013
	 */
	public function add(array $case, array $issue, array $pending=[]): array {
		$here   = (string) ($case['@self']['id'] ?? '');
		$fields = (array) ($issue['fields'] ?? []);
		$parent = $this->caseOf(issueId: ($fields['parent']['id'] ?? null), here: $here, pending: $pending);
		if ($parent !== null) {
			$case['parentCase'] = $parent;
		}

		$blocking   = [];
		$associated = [];
		foreach ((array) ($fields['issuelinks'] ?? []) as $link) {
			if (is_array($link) === false) {
				continue;
			}

			$other = ($link['outwardIssue'] ?? $link['inwardIssue'] ?? null);
			$there = $this->caseOf(issueId: ($other['id'] ?? null), here: $here, pending: $pending);
			if ($there === null) {
				continue;
			}

			if (strtolower((string) ($link['type']['name'] ?? '')) !== self::BLOCKS) {
				$associated[] = $there;
				continue;
			}

			if (isset($link['outwardIssue']) === false) {
				$blocking[] = $there;
			}
		}//end foreach

		foreach (['blockingCases' => $blocking, 'associatedCases' => $associated] as $name => $others) {
			if ($others !== []) {
				$others = array_values(array_unique($others));
				sort($others);
				$case[$name] = $others;
			}
		}

		return $case;
	}//end add()

	/**
	 * The case uuid of a Jira issue when that case exists or is written in this pass.
	 *
	 * @param mixed               $issueId The Jira issue id.
	 * @param string              $here    The case being written, never its own relation.
	 * @param array<string, true> $pending Case uuids written in this pass.
	 *
	 * @return string|null The case uuid, or null.
	 */
	private function caseOf(mixed $issueId, string $here, array $pending): string|null {
		if (is_scalar($issueId) === false || (string) $issueId === '') {
			return null;
		}

		$uuid = (new JiraIds())->uuid(kind: JiraIssueCaseMapper::CASE_KIND, ident: (string) $issueId);
		if ($uuid === $here) {
			return null;
		}

		if (isset($pending[$uuid]) === true) {
			return $uuid;
		}

		if (isset($this->known[$uuid]) === false) {
			$this->known[$uuid] = ($this->index->find(uuid: $uuid) !== null);
		}

		if ($this->known[$uuid] === true) {
			return $uuid;
		}

		return null;
	}//end caseOf()
}//end class
