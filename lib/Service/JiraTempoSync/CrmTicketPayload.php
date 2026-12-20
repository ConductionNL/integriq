<?php

/**
 * Jira BEHEER and BKISS issues as pipelinq tickets on the Service pipeline.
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
 * A port of `ticket_payload` in jira-migration `importer/pipelines/crm.py` (10b).
 *
 * Every imported ticket is a `request`; the category carries the kind, because
 * pipelinq's `ticketType` has no incident or question. A BKISS ticket points at
 * the one SLA policy through `channelMetadata.slaPolicy` and carries an
 * `agreement` clock beside it (decision 4). A status or issue type without a
 * mapping is refused, as the importer refuses it.
 *
 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-ids-are-identical-to-the-python-importers-req-jts-003
 */
final class CrmTicketPayload {
	/**
	 * Jira status => [Service stage, ticket status].
	 */
	public const STAGES = [
		'Nog doen'                 => ['Nieuw', 'new'],
		'Refinement'               => ['Nieuw', 'new'],
		'Selected for Development' => ['Nieuw', 'new'],
		'Beoordelen'               => ['Nieuw', 'new'],
		'Actief'                   => ['In behandeling', 'in_progress'],
		'Te Deployen'              => ['In behandeling', 'in_progress'],
		'Client approval'          => ['Wacht op klant', 'awaiting_customer'],
		'Client Review'            => ['Wacht op klant', 'awaiting_customer'],
		'Gereed'                   => ['Opgelost', 'resolved'],
		'Gesloten'                 => ['Gesloten', 'closed'],
	];

	/**
	 * Jira issue type => ticket category.
	 */
	public const CATEGORY = [
		'Verstoring'           => 'verstoring',
		'Klantvraag'           => 'klantvraag',
		'Implementatievraag'   => 'implementatie',
		'Implementatie Woo'    => 'implementatie',
		'Update'               => 'update',
		'Bug'                  => 'bug',
		'Story'                => 'wens',
		'Taak'                 => 'wens',
		'Externe Pull request' => 'wens',
	];

	/**
	 * Issue types that are not objects of their own.
	 */
	public const NOT_AN_OBJECT = ['Subtaak', 'Sub-task', 'Epic', 'Sales Kanaal', 'Tijdschrijven'];

	private const F_WONT_FIX       = 'customfield_10071';
	private const F_FIRST_RESPONSE = 'customfield_10022';
	private const F_WBSO           = 'customfield_10038';

	/**
	 * The helpers.
	 *
	 * @var CrmValues
	 */
	private CrmValues $values;

	/**
	 * The ticket being mapped (see ticket()).
	 *
	 * @var array<string, mixed>
	 */
	private array $ticket;

	/**
	 * Set up a run.
	 *
	 * @param string                $pipeline  The uuid of the set's Service pipeline.
	 * @param array<string, string> $epics     Epic key => label.
	 * @param array<string, string> $userMap   Atlassian account id => uid slug.
	 * @param CrmAssignees|null     $assignees The instance's accounts, or null for the slug.
	 */
	public function __construct(
		private readonly string $pipeline,
		private readonly array $epics,
		private readonly array $userMap,
		private readonly CrmAssignees|null $assignees=null,
	) {
		$this->values = new CrmValues();
	}//end __construct()

	/**
	 * The ticket of one BEHEER or BKISS issue.
	 *
	 * @param array<string, mixed> $issue    The Jira issue.
	 * @param array<string, mixed> $prepared `text` (the scrubbed `summary`, `description` and `comments`),
	 *                                       `authors` (each comment's author, by position), `project` (the
	 *                                       Jira project key), `organisation` (the Tempo customer's name, or
	 *                                       null) and `slaPolicy` (the SLA policy's uuid for BKISS, or null).
	 *
	 * @return array<string, mixed> The payload, without null values.
	 *
	 * @throws InvalidArgumentException When the status or issue type has no mapping.
	 *
	 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-ids-are-identical-to-the-python-importers-req-jts-003
	 */
	public function payload(array $issue, array $prepared): array {
		$this->ticket = $this->ticket(issue: $issue, prepared: $prepared);
		$fields       = $this->ticket['fields'];
		$payload      = array_merge(
			$this->identity(),
			$this->state(),
			$this->notes(),
			$this->organisation(),
			$this->people(fields: $fields),
			$this->resolution(fields: $fields, ticketStatus: $this->ticket['stage'][1]),
			$this->agreement()
		);

		return array_filter($payload, fn (mixed $value): bool => $value !== null);
	}//end payload()

	/**
	 * What the parts of one ticket read: key, fields, prepared input, stage and category.
	 *
	 * @param array<string, mixed> $issue    The Jira issue.
	 * @param array<string, mixed> $prepared The prepared input.
	 *
	 * @return array<string, mixed> The ticket.
	 *
	 * @throws InvalidArgumentException When the status or issue type has no mapping.
	 */
	private function ticket(array $issue, array $prepared): array {
		$fields = (array)($issue['fields'] ?? []);
		$key    = (string)$issue['key'];

		return [
			'key'      => $key,
			'fields'   => $fields,
			'prepared' => $prepared,
			'stage'    => self::stageOf(status: (string)($fields['status']['name'] ?? ''), key: $key),
			'category' => self::categoryOf(issueType: (string)($fields['issuetype']['name'] ?? ''), key: $key),
		];
	}//end ticket()

	/**
	 * The Service stage and ticket status of a Jira status.
	 *
	 * @param string $status The Jira status.
	 * @param string $key    The Jira key, for the refusal.
	 *
	 * @return array{0: string, 1: string} Stage and status.
	 *
	 * @throws InvalidArgumentException When the status has no stage.
	 */
	private static function stageOf(string $status, string $key): array {
		if (isset(self::STAGES[$status]) === false) {
			throw new InvalidArgumentException($key . ': no Service stage for Jira status ' . var_export($status, true));
		}

		return self::STAGES[$status];
	}//end stageOf()

	/**
	 * The ticket category of a Jira issue type.
	 *
	 * @param string $issueType The Jira issue type.
	 * @param string $key       The Jira key, for the refusal.
	 *
	 * @return string The category.
	 *
	 * @throws InvalidArgumentException When the issue type has no category.
	 */
	private static function categoryOf(string $issueType, string $key): string {
		if (isset(self::CATEGORY[$issueType]) === false) {
			throw new InvalidArgumentException($key . ': no ticket category for Jira issue type ' . var_export($issueType, true));
		}

		return self::CATEGORY[$issueType];
	}//end categoryOf()

	/**
	 * Id, title, description, type, category and pipeline.
	 *
	 * @return array<string, mixed> The fields.
	 */
	private function identity(): array {
		$text = (array)($this->ticket['prepared']['text'] ?? []);

		return [
			'@self'       => ['id' => (new CrmPayloads())->uuid(kind: 'ticket', key: $this->ticket['key'])],
			'title'       => $this->values->orKey(value: ($text['summary'] ?? ''), key: $this->ticket['key']),
			'description' => $this->values->orNull(value: ($text['description'] ?? '')),
			'ticketType'  => 'request',
			'category'    => $this->ticket['category'],
			'pipeline'    => $this->pipeline,
		];
	}//end identity()

	/**
	 * Stage, status, priority, channel and the Jira reference.
	 *
	 * @return array<string, mixed> The fields.
	 */
	private function state(): array {
		$fields = $this->ticket['fields'];

		return [
			'stage'           => $this->ticket['stage'][0],
			'status'          => $this->ticket['stage'][1],
			'priority'        => (CrmLeadPayload::PRIORITY[(string)($fields['priority']['name'] ?? '')] ?? 'normal'),
			'channel'         => 'jira',
			'channelMetadata' => $this->metadata(),
			'occurredAt'      => $this->values->datetime(value: ($fields['created'] ?? null)),
			'externalSystem'  => 'jira',
			'externalKey'     => $this->ticket['key'],
		];
	}//end state()

	/**
	 * The channel metadata: key, project, type, WBSO, SLA policy and epic label.
	 *
	 * @return array<string, mixed> The metadata.
	 */
	private function metadata(): array {
		$fields   = $this->ticket['fields'];
		$metadata = [
			'externalKey' => $this->ticket['key'],
			'project'     => (string)($this->ticket['prepared']['project'] ?? ''),
			'issueType'   => (string)($fields['issuetype']['name'] ?? ''),
		] + $this->wbso(fields: $fields) + $this->slaPolicy();

		return array_merge($metadata, $this->epicLabel(fields: $fields));
	}//end metadata()

	/**
	 * The WBSO field, simplified.
	 *
	 * @param array<string, mixed> $fields The issue fields.
	 *
	 * @return array<string, mixed> wbso, or none.
	 */
	private function wbso(array $fields): array {
		$wbso = ($fields[self::F_WBSO] ?? null);
		if ($this->values->falsy(value: $wbso) === true) {
			return [];
		}

		return ['wbso' => $this->values->simplify(value: $wbso)];
	}//end wbso()

	/**
	 * The SLA policy of a BKISS ticket.
	 *
	 * @return array<string, mixed> slaPolicy, or none.
	 */
	private function slaPolicy(): array {
		$policy = ($this->ticket['prepared']['slaPolicy'] ?? null);
		if ((string)$policy === '') {
			return [];
		}

		return ['slaPolicy' => $policy];
	}//end slaPolicy()

	/**
	 * The label of the issue's epic.
	 *
	 * @param array<string, mixed> $fields The issue fields.
	 *
	 * @return array<string, mixed> labels, or none.
	 */
	private function epicLabel(array $fields): array {
		$parent = (string)($fields['parent']['key'] ?? '');
		if (isset($this->epics[$parent]) === false) {
			return [];
		}

		return ['labels' => [$this->epics[$parent]]];
	}//end epicLabel()

	/**
	 * The comments folded into notes.
	 *
	 * @return array<string, mixed> notes.
	 */
	private function notes(): array {
		$prepared = $this->ticket['prepared'];

		return [
			'notes' => $this->values->foldNotes(
				comments: (array)($prepared['text']['comments'] ?? []),
				authors: (array)($prepared['authors'] ?? []),
				extra: []
			),
		];
	}//end notes()

	/**
	 * The reporting organisation, when the Tempo customer has a name.
	 *
	 * @return array<string, mixed> The field, or none.
	 */
	private function organisation(): array {
		$organisation = ($this->ticket['prepared']['organisation'] ?? null);
		if ((string)$organisation === '') {
			return [];
		}

		return ['reporterOrganisation' => $organisation];
	}//end organisation()

	/**
	 * The resolution agreement of a ticket under an SLA policy.
	 *
	 * @return array<string, mixed> agreement, or none.
	 */
	private function agreement(): array {
		if ((string)($this->ticket['prepared']['slaPolicy'] ?? '') === '') {
			return [];
		}

		$state = 'on-track';
		if (in_array($this->ticket['stage'][1], ['resolved', 'closed'], true) === true) {
			$state = 'met';
		}

		return ['agreement' => ['kind' => 'resolution', 'state' => $state]];
	}//end agreement()

	/**
	 * Assignee and the reporter's name and e-mail.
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

		$reporter = (array)($fields['reporter'] ?? []);
		if ($this->values->falsy(value: ($reporter['displayName'] ?? null)) === false) {
			$out['reporterName'] = $reporter['displayName'];
		}

		if ($this->values->falsy(value: ($reporter['emailAddress'] ?? null)) === false) {
			$out['reporterEmail'] = $reporter['emailAddress'];
		}

		return $out;
	}//end people()

	/**
	 * Resolved at, the won't-fix resolution and the first response.
	 *
	 * @param array<string, mixed> $fields       The issue fields.
	 * @param string               $ticketStatus The ticket status.
	 *
	 * @return array<string, mixed> The fields (nulls are dropped by the caller).
	 */
	private function resolution(array $fields, string $ticketStatus): array {
		$out = [];
		if ($ticketStatus === 'resolved') {
			$out['resolvedAt'] = $this->values->datetime(value: ($fields['resolutiondate'] ?? null));
		}

		$wontFix = $this->values->text(value: ($fields[self::F_WONT_FIX] ?? null));
		if ($wontFix !== '') {
			$out['resolution'] = $wontFix;
		}

		$firstResponse = ($fields[self::F_FIRST_RESPONSE] ?? null);
		if (is_string($firstResponse) === true && $firstResponse !== '') {
			$out['firstResponseAt'] = $this->values->datetime(value: $firstResponse);
		}

		return $out;
	}//end resolution()
}//end class
