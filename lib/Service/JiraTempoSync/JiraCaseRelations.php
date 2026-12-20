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
	 * The case being written and the case uuids written in this pass.
	 *
	 * @var array{here: string, pending: array<string, true>}
	 */
	private array $pass = ['here' => '', 'pending' => []];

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
		$parentOf = array_column(
			array_map(static fn (array $issue): array => [(string) ($issue['id'] ?? ''), (string) ($issue['fields']['parent']['id'] ?? '')], $issues),
			1,
			0
		);
		$depths   = [];
		foreach ($issues as $order => $issue) {
			$depths[] = [self::depth(id: (string) ($issue['id'] ?? ''), parentOf: $parentOf), $order];
		}

		sort($depths);

		return array_map(static fn (array $pair): array => $issues[$pair[1]], $depths);
	}//end parentsFirst()

	/**
	 * How many ancestors of an issue are in the read, stopping at a cycle.
	 *
	 * @param string                    $id       The issue id.
	 * @param array<array-key, string> $parentOf Issue id => parent issue id, for the issues of the read.
	 *
	 * @return int The depth.
	 */
	private static function depth(string $id, array $parentOf): int {
		$depth = 0;
		$seen  = [$id => true];
		while (isset($parentOf[($parentOf[$id] ?? '')]) === true && isset($seen[$parentOf[$id]]) === false) {
			$id        = $parentOf[$id];
			$seen[$id] = true;
			$depth++;
		}

		return $depth;
	}//end depth()

	/**
	 * The case with its `parentCase`, `blockingCases` and `associatedCases`.
	 *
	 * @param array<string, mixed> $pair    `case` (the case payload) and `issue` (the Jira issue).
	 * @param array<string, true>  $pending Case uuids written in this pass, so they exist by its end.
	 *
	 * @return array<string, mixed> The case.
	 *
	 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-a-case-names-its-parent-and-linked-cases-req-jts-013
	 */
	public function add(array $pair, array $pending=[]): array {
		$case       = (array) $pair['case'];
		$this->pass = ['here' => (string) ($case['@self']['id'] ?? ''), 'pending' => $pending];
		$fields     = (array) ($pair['issue']['fields'] ?? []);
		$parent     = $this->caseOf(issueId: ($fields['parent']['id'] ?? null));
		if ($parent !== null) {
			$case['parentCase'] = $parent;
		}

		foreach ($this->links(links: (array) ($fields['issuelinks'] ?? [])) as $name => $others) {
			$case[$name] = $others;
		}

		return $case;
	}//end add()

	/**
	 * The blocking and associated cases of the issue's links, each set sorted; empty sets left out.
	 *
	 * @param array<mixed> $links The Jira issue links.
	 *
	 * @return array<string, list<string>> `blockingCases` and `associatedCases`.
	 */
	private function links(array $links): array {
		$found = ['blockingCases' => [], 'associatedCases' => []];
		foreach (array_filter($links, 'is_array') as $link) {
			$pair = $this->linked(link: $link);
			if ($pair !== null) {
				$found[$pair[0]][] = $pair[1];
			}
		}

		return array_filter(array_map(static fn (array $values): array => self::sortedSet(values: $values), $found));
	}//end links()

	/**
	 * Where one link puts its other case: blocking (when this issue is blocked), associated, or nowhere.
	 *
	 * @param array<string, mixed> $link The Jira issue link.
	 *
	 * @return array{0: string, 1: string}|null The relation and the other case uuid.
	 */
	private function linked(array $link): array|null {
		$other = ($link['outwardIssue'] ?? $link['inwardIssue'] ?? null);
		$there = $this->caseOf(issueId: ($other['id'] ?? null));
		if ($there === null) {
			return null;
		}

		if (strtolower((string) ($link['type']['name'] ?? '')) !== self::BLOCKS) {
			return ['associatedCases', $there];
		}

		if (isset($link['outwardIssue']) === false) {
			return ['blockingCases', $there];
		}

		return null;
	}//end linked()

	/**
	 * Unique values, sorted.
	 *
	 * @param list<string> $values The values.
	 *
	 * @return list<string> The set.
	 */
	private static function sortedSet(array $values): array {
		$values = array_values(array_unique($values));
		sort($values);

		return $values;
	}//end sortedSet()

	/**
	 * The case uuid of a Jira issue when that case exists or is written in this pass.
	 *
	 * @param mixed $issueId The Jira issue id.
	 *
	 * @return string|null The case uuid, or null (never the case being written itself).
	 */
	private function caseOf(mixed $issueId): string|null {
		$uuid = self::uuidOf(issueId: $issueId);
		if ($uuid === '' || $uuid === $this->pass['here']) {
			return null;
		}

		if (isset($this->pass['pending'][$uuid]) === true || $this->exists(uuid: $uuid) === true) {
			return $uuid;
		}

		return null;
	}//end caseOf()

	/**
	 * The case uuid of a Jira issue id, or '' without an id.
	 *
	 * @param mixed $issueId The Jira issue id.
	 *
	 * @return string The case uuid, or ''.
	 */
	private static function uuidOf(mixed $issueId): string {
		if (is_scalar($issueId) === false || (string) $issueId === '') {
			return '';
		}

		return (new JiraIds())->uuid(kind: JiraIssueCaseMapper::CASE_KIND, ident: (string) $issueId);
	}//end uuidOf()

	/**
	 * Whether a case exists, asked of the index once per uuid.
	 *
	 * @param string $uuid The case uuid.
	 *
	 * @return bool True when it exists.
	 */
	private function exists(string $uuid): bool {
		$this->known[$uuid] ??= ($this->index->find(uuid: $uuid) !== null);

		return $this->known[$uuid];
	}//end exists()
}//end class
