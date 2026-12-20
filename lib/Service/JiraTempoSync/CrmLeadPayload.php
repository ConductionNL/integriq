<?php

/**
 * Jira AQ leads as pipelinq leads on the Sales pipeline.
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

use InvalidArgumentException;

/**
 * A port of `lead_payload` in jira-migration `importer/pipelines/crm.py` (10b).
 *
 * The run-wide lookups go in the constructor; `payload()` maps one issue whose
 * text the private-mode scrub has already redacted. A Jira status without a
 * Sales stage is refused, as the importer refuses it.
 *
 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-ids-are-identical-to-the-python-importers-req-jts-003
 */
final class CrmLeadPayload {
	/**
	 * AQ status => [Sales stage, lead status].
	 */
	public const STAGES = [
		'Start'                 => ['Nieuw', 'open'],
		'Leads'                 => ['Lead', 'open'],
		'Gekwalificeerde leads' => ['Gekwalificeerd', 'open'],
		'Prospects'             => ['Prospect', 'open'],
		'Offertes'              => ['Offerte', 'open'],
		'Order'                 => ['Gewonnen', 'won'],
		'Afgewezen'             => ['Verloren', 'lost'],
	];

	/**
	 * Product Type option id => lead category (by id: the Jira labels carry typos).
	 */
	private const PRODUCT_CATEGORY = [
		'10070' => 'development',
		'10072' => 'consultancy',
		'10073' => 'subscription',
		'10071' => 'maintenance',
	];

	/**
	 * Jira priority => pipelinq priority.
	 */
	public const PRIORITY = ['Highest' => 'urgent', 'High' => 'high', 'Medium' => 'normal', 'Low' => 'low', 'Lowest' => 'low'];

	private const F_VALUE          = 'customfield_10051';
	private const F_CHANCE         = 'customfield_10079';
	private const F_PRODUCT        = 'customfield_10081';
	private const F_TARGET_END     = 'customfield_10033';
	private const F_SALES_CHANNEL  = 'customfield_10094';
	private const F_MEETING_SOURCE = 'customfield_10078';
	private const F_DEADLINE       = 'customfield_10052';

	/**
	 * The helpers.
	 *
	 * @var CrmValues
	 */
	private CrmValues $values;

	/**
	 * The lead being mapped (see lead()).
	 *
	 * @var array<string, mixed>
	 */
	private array $lead;

	/**
	 * Set up a run.
	 *
	 * @param string                $pipeline  The uuid of the set's Sales pipeline.
	 * @param array<string, string> $channels  Sales channel key => name.
	 * @param array<string, string> $epics     Epic key => label.
	 * @param array<string, string> $userMap   Atlassian account id => uid slug.
	 * @param CrmAssignees|null     $assignees The instance's accounts, or null for the slug.
	 */
	public function __construct(
		private readonly string $pipeline,
		private readonly array $channels,
		private readonly array $epics,
		private readonly array $userMap,
		private readonly CrmAssignees|null $assignees=null,
	) {
		$this->values = new CrmValues();
	}//end __construct()

	/**
	 * The lead of one AQ issue.
	 *
	 * @param array<string, mixed> $issue    The Jira issue.
	 * @param array<string, mixed> $prepared `text` (the scrubbed `summary`, `description` and `comments`),
	 *                                       `authors` (each comment's author, by position) and
	 *                                       `organisation` (the Tempo customer's name, or null).
	 *
	 * @return array<string, mixed> The payload, without null values.
	 *
	 * @throws InvalidArgumentException When the status has no Sales stage.
	 *
	 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-ids-are-identical-to-the-python-importers-req-jts-003
	 */
	public function payload(array $issue, array $prepared): array {
		$this->lead = $this->lead(issue: $issue, prepared: $prepared);
		$fields     = $this->lead['fields'];
		$payload    = array_merge(
			$this->identity(),
			$this->state(),
			$this->notes(),
			$this->organisation(),
			$this->salesFields(fields: $fields, closeDates: $this->lead['closeDates']),
			$this->people(fields: $fields),
			$this->closing()
		);

		return array_filter($payload, fn (mixed $value): bool => $value !== null);
	}//end payload()

	/**
	 * What the parts of one lead read: key, fields, prepared text, stage and close dates.
	 *
	 * @param array<string, mixed> $issue    The Jira issue.
	 * @param array<string, mixed> $prepared The prepared text, authors and organisation.
	 *
	 * @return array<string, mixed> The lead: key, fields, prepared, stage and closeDates.
	 *
	 * @throws InvalidArgumentException When the status has no Sales stage.
	 */
	private function lead(array $issue, array $prepared): array {
		$fields = (array)($issue['fields'] ?? []);
		$key    = (string)$issue['key'];
		$status = (string)($fields['status']['name'] ?? '');
		if (isset(self::STAGES[$status]) === false) {
			throw new InvalidArgumentException($key . ': no Sales stage for Jira status ' . var_export($status, true));
		}

		return [
			'key'        => $key,
			'fields'     => $fields,
			'prepared'   => $prepared,
			'stage'      => self::STAGES[$status],
			'closeDates' => $this->closeDates(fields: $fields),
		];
	}//end lead()

	/**
	 * Id, title, description and pipeline.
	 *
	 * @return array<string, mixed> The fields.
	 */
	private function identity(): array {
		$key  = $this->lead['key'];
		$text = (array)($this->lead['prepared']['text'] ?? []);

		return [
			'@self'       => ['id' => (new CrmPayloads())->uuid(kind: 'lead', key: $key)],
			'title'       => $this->values->orKey(value: ($text['summary'] ?? ''), key: $key),
			'description' => $this->values->orNull(value: ($text['description'] ?? '')),
			'pipeline'    => $this->pipeline,
		];
	}//end identity()

	/**
	 * Stage, status, priority and the Jira reference.
	 *
	 * @return array<string, mixed> The fields.
	 */
	private function state(): array {
		return [
			'stage'          => $this->lead['stage'][0],
			'status'         => $this->lead['stage'][1],
			'priority'       => (self::PRIORITY[(string)($this->lead['fields']['priority']['name'] ?? '')] ?? 'normal'),
			'externalSystem' => 'jira',
			'externalKey'    => $this->lead['key'],
		];
	}//end state()

	/**
	 * The comments folded into notes, with the closing lines.
	 *
	 * @return array<string, mixed> notes.
	 */
	private function notes(): array {
		$prepared = $this->lead['prepared'];

		return [
			'notes' => $this->values->foldNotes(
				comments: (array)($prepared['text']['comments'] ?? []),
				authors: (array)($prepared['authors'] ?? []),
				extra: $this->extra()
			),
		];
	}//end notes()

	/**
	 * The lines the notes end with: who made the lead in Jira, and a second end date.
	 *
	 * @return list<string> The lines.
	 */
	private function extra(): array {
		$reporter = (new JiraIssueCaseMapper())->user(userMap: $this->userMap, actor: ($this->lead['fields']['reporter'] ?? null));
		$extra    = ['Aangemaakt door ' . ($reporter ?? 'onbekend') . ' in Jira (' . $this->lead['key'] . ').'];
		$dates    = $this->lead['closeDates'];
		if (count($dates) === 2 && $dates[0] !== $dates[1]) {
			$extra[] = 'Andere einddatum in Jira: ' . $dates[1] . '.';
		}

		return $extra;
	}//end extra()

	/**
	 * The submitting organisation, when the Tempo customer has a name.
	 *
	 * @return array<string, mixed> The field, or none.
	 */
	private function organisation(): array {
		$organisation = ($this->lead['prepared']['organisation'] ?? null);
		if ((string)$organisation === '') {
			return [];
		}

		return ['submitterOrganisation' => $organisation];
	}//end organisation()

	/**
	 * When a won or lost lead was resolved.
	 *
	 * @return array<string, string> wonAt or closedAt, or none.
	 */
	private function closing(): array {
		$resolved = $this->values->datetime(value: ($this->lead['fields']['resolutiondate'] ?? null));
		$field    = match ($this->lead['stage'][1]) {
			'won' => 'wonAt',
			'lost' => 'closedAt',
			default => null,
		};
		if ($resolved === null || $field === null) {
			return [];
		}

		return [$field => $resolved];
	}//end closing()

	/**
	 * The target end and deadline dates, sorted.
	 *
	 * @param array<string, mixed> $fields The issue fields.
	 *
	 * @return array<int, string> The dates.
	 */
	private function closeDates(array $fields): array {
		$dates = array_values(
			array_filter(
				[
					$this->values->date(value: ($fields[self::F_TARGET_END] ?? null)),
					$this->values->date(value: ($fields[self::F_DEADLINE] ?? null)),
				],
				fn (?string $date): bool => $date !== null && $date !== ''
			)
		);
		sort($dates, SORT_STRING);
		return $dates;
	}//end closeDates()

	/**
	 * Value, probability, category, close date, source and signals.
	 *
	 * @param array<string, mixed> $fields     The issue fields.
	 * @param array<int, string>   $closeDates The sorted close dates.
	 *
	 * @return array<string, mixed> The fields that have a value, in the importer's order.
	 */
	private function salesFields(array $fields, array $closeDates): array {
		$out      = $this->money(fields: $fields);
		$category = $this->category(product: ($fields[self::F_PRODUCT] ?? null));
		if ($category !== null) {
			$out['category'] = $category;
		}

		if ($closeDates !== []) {
			$out['expectedCloseDate'] = $closeDates[0];
		}

		$source = $this->source(channel: ($fields[self::F_SALES_CHANNEL] ?? null));
		if ($source !== null) {
			$out['source'] = $source;
		}

		return array_merge($out, $this->signals(fields: $fields));
	}//end salesFields()

	/**
	 * The meeting source as an info signal.
	 *
	 * @param array<string, mixed> $fields The issue fields.
	 *
	 * @return array<string, mixed> signals, or none.
	 */
	private function signals(array $fields): array {
		$meeting = ($fields[self::F_MEETING_SOURCE] ?? null);
		if (is_array($meeting) === false || $this->values->falsy(value: ($meeting['value'] ?? null)) === true) {
			return [];
		}

		return ['signals' => [['text' => 'bron: ' . (string)$meeting['value'], 'tone' => 'info']]];
	}//end signals()

	/**
	 * The lead category of a Product Type option.
	 *
	 * @param mixed $product The option.
	 *
	 * @return string|null The category.
	 */
	private function category(mixed $product): string|null {
		if (is_array($product) === false) {
			return null;
		}

		return (self::PRODUCT_CATEGORY[(string)($product['id'] ?? '')] ?? null);
	}//end category()

	/**
	 * Value with its currency, and the chance as a whole percentage (Python rounds half to even).
	 *
	 * @param array<string, mixed> $fields The issue fields.
	 *
	 * @return array<string, mixed> The fields that have a value.
	 */
	private function money(array $fields): array {
		$out   = [];
		$value = ($fields[self::F_VALUE] ?? null);
		if (is_int($value) === true || is_float($value) === true) {
			$out['value']    = $value;
			$out['currency'] = 'EUR';
		}

		$chance = ($fields[self::F_CHANCE] ?? null);
		if (is_int($chance) === true || is_float($chance) === true) {
			$out['probability'] = (int)round(max(0, min(100, $chance)), 0, PHP_ROUND_HALF_EVEN);
		}

		return $out;
	}//end money()

	/**
	 * The first known sales channel's name.
	 *
	 * @param mixed $channel One channel key or a list of them.
	 *
	 * @return string|null The name.
	 */
	private function source(mixed $channel): string|null {
		$keys = $this->channelKeys(channel: $channel);
		foreach ($keys as $channelKey) {
			if (is_scalar($channelKey) === true && isset($this->channels[(string)$channelKey]) === true) {
				return $this->channels[(string)$channelKey];
			}
		}

		return null;
	}//end source()

	/**
	 * A channel field as a list of keys: a list as is, one set key as a list of one.
	 *
	 * @param mixed $channel One channel key or a list of them.
	 *
	 * @return array<mixed> The keys.
	 */
	private function channelKeys(mixed $channel): array {
		if (is_array($channel) === true) {
			return $channel;
		}

		if ($this->values->falsy(value: $channel) === true) {
			return [];
		}

		return [$channel];
	}//end channelKeys()

	/**
	 * Assignee and labels (the issue's own plus its epic's).
	 *
	 * @param array<string, mixed> $fields The issue fields.
	 *
	 * @return array<string, mixed> The fields that have a value.
	 */
	private function people(array $fields): array {
		$out      = [];
		$assignee = $this->values->actorUid(assignees: $this->assignees, userMap: $this->userMap, actor: ($fields['assignee'] ?? null));
		if ($assignee !== null && $assignee !== '') {
			$out['assignee'] = $assignee;
		}

		return array_merge($out, $this->labels(fields: $fields));
	}//end people()

	/**
	 * The issue's labels plus its epic's.
	 *
	 * @param array<string, mixed> $fields The issue fields.
	 *
	 * @return array<string, mixed> labels, or none.
	 */
	private function labels(array $fields): array {
		$labels = array_values((array)($fields['labels'] ?? []));
		$parent = (string)($fields['parent']['key'] ?? '');
		if (isset($this->epics[$parent]) === true) {
			$labels[] = $this->epics[$parent];
		}

		if ($labels === []) {
			return [];
		}

		return ['labels' => $labels];
	}//end labels()
}//end class
