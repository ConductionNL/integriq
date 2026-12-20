<?php

/**
 * A Jira issue's case on the case type its Jira issue type routes to.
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
 * The importer's `JIRA_MIG_CASE_TYPES=split` (jira-migration#10 `cases.py`
 * `issue_to_case`, `split_fields` and `case_result`), for a target that has
 * dossiq's conduction-issues package 1.2.0 (dossiq#10108).
 *
 * An issue is routed by its Jira issue type (`JiraCaseTypes`): Epic,
 * Beheermelding, Partnerbesluit and ISO-registratie get their own case type,
 * status set and result types; everything else stays an Issue, now with the
 * statuses Refinement and Te deployen. The fields the package adds
 * (acceptatiecriteria, schatting, tshirt, eersteReactie, vergaderdatum) are
 * read, and a property is kept only when the routed case type declares it,
 * with that type's property definition. The status history keeps the Issue
 * statuses, as the importer's `status_history` does, so both converge.
 *
 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-an-issue-lands-on-the-case-type-of-its-jira-issue-type-req-jts-019
 */
final class JiraCaseSplit {

	/**
	 * The setting value that turns routing on.
	 */
	public const SPLIT = 'split';

	/**
	 * Acceptatiecriteria: the main field first, then its variants (the first text wins).
	 *
	 * @var list<string>
	 */
	public const ACCEPTANCE_FIELDS = ['customfield_10064', 'customfield_10065', 'customfield_10067', 'customfield_10069', 'customfield_10070'];

	/**
	 * Story Points, then Story point estimate.
	 *
	 * @var list<string>
	 */
	public const ESTIMATE_FIELDS = ['customfield_10026', 'customfield_10016'];

	/**
	 * T-shirt size, first response and board meeting date.
	 */
	public const TSHIRT_FIELD        = 'customfield_10101';
	public const FIRST_RESPONSE_FIELD = 'customfield_10022';
	public const BOARD_MEETING_FIELD  = 'customfield_10053';

	/**
	 * The sizes the package's tshirt property takes.
	 *
	 * @var list<string>
	 */
	public const TSHIRT_SIZES = ['XS', 'S', 'M', 'L', 'XL'];

	/**
	 * Whether the settings turn routing on (`caseTypes` = `split`).
	 *
	 * @param array<string, mixed> $settings The sync settings.
	 *
	 * @return bool True when routing is on.
	 *
	 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-an-issue-lands-on-the-case-type-of-its-jira-issue-type-req-jts-019
	 */
	public function enabled(array $settings): bool {
		return strtolower(trim((string) ($settings['caseTypes'] ?? ''))) === self::SPLIT;
	}//end enabled()

	/**
	 * The case on its routed case type.
	 *
	 * @param array<string, mixed> $case  The Issue case `JiraIssueCaseMapper` built.
	 * @param array<string, mixed> $issue The Jira issue.
	 *
	 * @return array<string, mixed> The routed case.
	 *
	 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-an-issue-lands-on-the-case-type-of-its-jira-issue-type-req-jts-019
	 */
	public function route(array $case, array $issue): array {
		$fields = (array) ($issue['fields'] ?? []);
		$types  = new JiraCaseTypes();
		[$slug, $type] = $types->route(fields: $fields);
		$profile       = $types->profile(slug: $slug);

		$status     = self::statusOf(slug: $slug, fields: $fields);
		$properties = self::properties(values: (self::caseValues(case: $case, type: $type) + $this->fields(fields: $fields)), profile: $profile);

		$case['caseType']   = $profile['caseType'];
		$case['status']     = ($status ?? $profile['statuses'][$profile['byCategory']['new']]);
		$case['properties'] = $properties;

		return $case;
	}//end route()

	/**
	 * The routed case type's status for the Jira status, or null when it maps none.
	 *
	 * @param string               $slug   The routed case type slug.
	 * @param array<string, mixed> $fields The Jira issue fields.
	 *
	 * @return string|null The status, or null.
	 */
	private static function statusOf(string $slug, array $fields): string|null {
		return (new JiraCaseTypes())->status(
			slug: $slug,
			status: ['name' => ($fields['status']['name'] ?? null), 'category' => ($fields['status']['statusCategory']['key'] ?? null)]
		);
	}//end statusOf()

	/**
	 * The Issue case's property values, with the routed `type` where the route sets one.
	 *
	 * @param array<string, mixed> $case The Issue case.
	 * @param string|null          $type The routed type value, or null.
	 *
	 * @return array<string, mixed> Property name => value.
	 */
	private static function caseValues(array $case, string|null $type): array {
		$values = [];
		foreach ((array) ($case['properties'] ?? []) as $entry) {
			$values[(string) $entry['name']] = $entry['value'];
		}

		if ($type !== null) {
			$values['type'] = $type;
		}

		return $values;
	}//end caseValues()

	/**
	 * The properties the routed case type declares, with their definitions; empty values dropped.
	 *
	 * @param array<string, mixed> $values  Property name => value.
	 * @param array<string, mixed> $profile The routed case type's profile.
	 *
	 * @return list<array<string, mixed>> The properties.
	 */
	private static function properties(array $values, array $profile): array {
		$properties = [];
		foreach ($values as $name => $value) {
			if ($value === null || $value === '' || isset($profile['properties'][$name]) === false) {
				continue;
			}

			$properties[] = ['propertyDefinition' => $profile['properties'][$name], 'name' => $name, 'value' => $value];
		}

		return $properties;
	}//end properties()

	/**
	 * The result on the routed case type's result types.
	 *
	 * @param array<string, mixed> $result The Issue result `JiraCaseResult` built.
	 * @param array<string, mixed> $issue  The Jira issue.
	 *
	 * @return array<string, mixed> The routed result.
	 *
	 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-an-issue-lands-on-the-case-type-of-its-jira-issue-type-req-jts-019
	 */
	public function result(array $result, array $issue): array {
		$types   = new JiraCaseTypes();
		$profile = $types->profile(slug: $types->route(fields: (array) ($issue['fields'] ?? []))[0]);
		[$done, $withoutAction] = $profile['closedResults'];

		$name = $done;
		if ($result['name'] !== 'Opgelost') {
			$name = $withoutAction;
		}

		$result['name']       = $name;
		$result['resultType'] = $profile['results'][$name];

		return $result;
	}//end result()

	/**
	 * The fields package 1.2.0 adds, as the importer's `split_fields`.
	 *
	 * @param array<string, mixed> $fields The Jira issue fields.
	 *
	 * @return array<string, string|null> Property name => value.
	 */
	private function fields(array $fields): array {
		return [
			'acceptatiecriteria' => self::acceptance(fields: $fields),
			'schatting'          => self::estimate(fields: $fields),
			'tshirt'             => self::size(fields: $fields),
			'eersteReactie'      => self::day(value: ($fields[self::FIRST_RESPONSE_FIELD] ?? null)),
			'vergaderdatum'      => self::day(value: ($fields[self::BOARD_MEETING_FIELD] ?? null)),
		];
	}//end fields()

	/**
	 * The first acceptance criteria field with text, as Markdown.
	 *
	 * @param array<string, mixed> $fields The Jira issue fields.
	 *
	 * @return string|null The criteria.
	 */
	private static function acceptance(array $fields): string|null {
		foreach (self::ACCEPTANCE_FIELDS as $field) {
			if (empty($fields[$field]) === true) {
				continue;
			}

			$text = trim((new AdfMarkdown())->markdown(node: $fields[$field]));
			if ($text !== '') {
				return $text;
			}
		}

		return null;
	}//end acceptance()

	/**
	 * The first numeric estimate, as Python's str() writes it (`3.0` stays `3.0`).
	 *
	 * @param array<string, mixed> $fields The Jira issue fields.
	 *
	 * @return string|null The estimate.
	 */
	private static function estimate(array $fields): string|null {
		foreach (self::ESTIMATE_FIELDS as $field) {
			$value = ($fields[$field] ?? null);
			if (is_int($value) === true || is_float($value) === true) {
				return (string) json_encode($value, JSON_PRESERVE_ZERO_FRACTION);
			}
		}

		return null;
	}//end estimate()

	/**
	 * The T-shirt size, upper-cased, when it is a known size.
	 *
	 * @param array<string, mixed> $fields The Jira issue fields.
	 *
	 * @return string|null The size.
	 */
	private static function size(array $fields): string|null {
		$size = ($fields[self::TSHIRT_FIELD]['value'] ?? null);
		if (is_string($size) === true) {
			$size = strtoupper(trim($size));
		}

		if (in_array($size, self::TSHIRT_SIZES, true) === false) {
			return null;
		}

		return $size;
	}//end size()

	/**
	 * The calendar date of a Jira timestamp, as the importer's `jira_date`.
	 *
	 * @param mixed $value The Jira value.
	 *
	 * @return string|null The date, or null.
	 */
	private static function day(mixed $value): string|null {
		if (is_string($value) === false || strlen($value) < 10) {
			return null;
		}

		$day = substr($value, 0, 10);
		if ($day[4] !== '-' || $day[7] !== '-') {
			return null;
		}

		return $day;
	}//end day()
}//end class
