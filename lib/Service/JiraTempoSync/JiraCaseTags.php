<?php

/**
 * Native tags and dates of a Jira issue as a dossiq case carries them.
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
 * The tags and dates of the importer's cases pipeline (`case_tags`, `jira_date`).
 *
 * Tags, in a stable order without duplicates: `publicatie:nog-niet`, the Jira
 * labels as they are, every component as `component:<name>`, the status as
 * `jira-status:<name>`, the resolution as `jira-resolution:<name>`, then the
 * real values of the select fields in FIELD_TAGS (their defaults left out).
 *
 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-jira-issues-become-dossiq-issue-cases-req-jts-007
 */
final class JiraCaseTags {

	/**
	 * Select fields carried as `<prefix>:<value>` tags, with the values that are
	 * only the field's default. WBSO / MIT is twelve fields with one name.
	 *
	 * @var array<string,array{0:string,1:list<string>}>
	 */
	private const FIELD_TAGS = [
		'customfield_10036' => ['security', ['No']],
		'customfield_10037' => ['quality', ['No']],
		'customfield_10078' => ['bron', ['Kickoff']],
		'customfield_10038' => ['wbso', ['Geen WBSO']],
		'customfield_10040' => ['wbso', ['Geen WBSO']],
		'customfield_10041' => ['wbso', ['Geen WBSO']],
		'customfield_10042' => ['wbso', ['Geen WBSO']],
		'customfield_10043' => ['wbso', ['Geen WBSO']],
		'customfield_10044' => ['wbso', ['Geen WBSO']],
		'customfield_10045' => ['wbso', ['Geen WBSO']],
		'customfield_10046' => ['wbso', ['Geen WBSO']],
		'customfield_10047' => ['wbso', ['Geen WBSO']],
		'customfield_10048' => ['wbso', ['Geen WBSO']],
		'customfield_10049' => ['wbso', ['Geen WBSO']],
		'customfield_10050' => ['wbso', ['Geen WBSO']],
	];

	/**
	 * The case's native tags.
	 *
	 * @param array<string,mixed> $fields The issue's fields.
	 *
	 * @return list<string> The tags.
	 *
	 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-jira-issues-become-dossiq-issue-cases-req-jts-007
	 */
	public function tags(array $fields): array {
		$labels     = array_filter((array)($fields['labels'] ?? []), static fn (mixed $label): bool => is_string($label) === true && trim($label) !== '');
		$components = array_map(
			fn (mixed $component): string => $this->named(prefix: 'component:', value: $component),
			(array)($fields['components'] ?? [])
		);
		$tags       = [
			'publicatie:' . JiraIssueCaseMapper::NOT_YET,
			...array_values($labels),
			...array_values($components),
			$this->named(prefix: 'jira-status:', value: ($fields['status'] ?? null)),
			$this->named(prefix: 'jira-resolution:', value: ($fields['resolution'] ?? null)),
		];

		return array_values(array_unique(array_filter([...$tags, ...$this->fieldTags(fields: $fields)])));
	}//end tags()

	/**
	 * The case dates: created, resolved (closed issues only) and due, as calendar dates.
	 *
	 * @param array<string,mixed> $fields The issue's fields.
	 *
	 * @return array<string,string> startDate, endDate and plannedEndDate, each only when known.
	 *
	 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-jira-issues-become-dossiq-issue-cases-req-jts-007
	 */
	public function dates(array $fields): array {
		$done  = (($fields['status']['statusCategory']['key'] ?? null) === 'done');
		$dates = [
			'startDate'      => $this->day(value: ($fields['created'] ?? null)),
			'endDate'        => $this->day(value: ($fields['resolutiondate'] ?? null)),
			'plannedEndDate' => $this->day(value: ($fields['duedate'] ?? null)),
		];
		if ($done === false) {
			$dates['endDate'] = '';
		}

		return array_filter($dates, static fn (string $day): bool => $day !== '');
	}//end dates()

	/**
	 * The calendar date of a Jira timestamp as Jira showed it, or ''.
	 *
	 * @param mixed $value A Jira timestamp or date.
	 *
	 * @return string The date, YYYY-MM-DD, or ''.
	 */
	private function day(mixed $value): string {
		if (is_string($value) === false || preg_match('/^\d{4}-\d{2}-\d{2}/', $value) !== 1) {
			return '';
		}

		return substr($value, 0, 10);
	}//end day()

	/**
	 * `<prefix><name>` for a Jira object with a name, or ''.
	 *
	 * @param string $prefix The tag prefix.
	 * @param mixed  $value  The Jira object.
	 *
	 * @return string The tag, or ''.
	 */
	private function named(string $prefix, mixed $value): string {
		$name = $this->field(value: $value, name: 'name');
		if ($name === '') {
			return '';
		}

		return $prefix . $name;
	}//end named()

	/**
	 * A string member of a Jira object, or '' when it is no object or the member no string.
	 *
	 * @param mixed  $value The Jira object.
	 * @param string $name  The member.
	 *
	 * @return string The member's value, or ''.
	 */
	private function field(mixed $value, string $name): string {
		if (is_array($value) === false || is_string($value[$name] ?? null) === false) {
			return '';
		}

		return $value[$name];
	}//end field()

	/**
	 * The real (non-default) values of the FIELD_TAGS select fields.
	 *
	 * @param array<string,mixed> $fields The issue's fields.
	 *
	 * @return list<string> The tags.
	 */
	private function fieldTags(array $fields): array {
		$tags = [];
		foreach (self::FIELD_TAGS as $field => $tagging) {
			array_push($tags, ...$this->optionTags(value: ($fields[$field] ?? null), tagging: $tagging));
		}

		return $tags;
	}//end fieldTags()

	/**
	 * The tags of one select field's chosen options, without its defaults.
	 *
	 * @param mixed                                    $value   The field value: one option or a list of them.
	 * @param array{0: string, 1: list<string>} $tagging The tag prefix and the default values.
	 *
	 * @return list<string> The tags.
	 */
	private function optionTags(mixed $value, array $tagging): array {
		[$prefix, $defaults] = $tagging;
		$options = [$value];
		if (is_array($value) === true && array_is_list($value) === true) {
			$options = $value;
		}

		$names = array_map(fn (mixed $option): string => $this->field(value: $option, name: 'value'), $options);
		$real  = array_filter($names, static fn (string $name): bool => trim($name) !== '' && in_array($name, $defaults, true) === false);

		return array_values(array_map(static fn (string $name): string => $prefix . ':' . trim($name), $real));
	}//end optionTags()
}//end class
