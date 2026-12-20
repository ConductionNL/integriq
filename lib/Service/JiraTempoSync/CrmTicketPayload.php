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
	 * @param array<string, mixed>    $issue          The Jira issue.
	 * @param array<string, mixed>    $text           The scrubbed `summary`, `description` and `comments`.
	 * @param string                  $project        The Jira project key.
	 * @param string|null             $organisation   The Tempo customer's name.
	 * @param string|null             $slaPolicy      The SLA policy's uuid (BKISS), or null.
	 * @param array<int, string|null> $commentAuthors The author of each comment, by position.
	 *
	 * @return array<string, mixed> The payload, without null values.
	 *
	 * @throws InvalidArgumentException When the status or issue type has no mapping.
	 *
	 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-ids-are-identical-to-the-python-importers-req-jts-003
	 */
	public function payload(array $issue, array $text, string $project, ?string $organisation, ?string $slaPolicy, array $commentAuthors): array {
		$fields    = (array)($issue['fields'] ?? []);
		$key       = (string)$issue['key'];
		$issueType = (string)($fields['issuetype']['name'] ?? '');
		$status    = (string)($fields['status']['name'] ?? '');
		if (isset(self::STAGES[$status]) === false) {
			throw new InvalidArgumentException($key . ': no Service stage for Jira status ' . var_export($status, true));
		}

		if (isset(self::CATEGORY[$issueType]) === false) {
			throw new InvalidArgumentException($key . ': no ticket category for Jira issue type ' . var_export($issueType, true));
		}

		[$stage, $ticketStatus] = self::STAGES[$status];

		$payload = [
			'@self'           => ['id' => (new CrmPayloads())->uuid(kind: 'ticket', key: $key)],
			'title'           => $this->values->orKey(value: ($text['summary'] ?? ''), key: $key),
			'description'     => $this->values->orNull(value: ($text['description'] ?? '')),
			'ticketType'      => 'request',
			'category'        => self::CATEGORY[$issueType],
			'pipeline'        => $this->pipeline,
			'stage'           => $stage,
			'status'          => $ticketStatus,
			'priority'        => (CrmLeadPayload::PRIORITY[(string)($fields['priority']['name'] ?? '')] ?? 'normal'),
			'channel'         => 'jira',
			'channelMetadata' => $this->metadata(fields: $fields, key: $key, project: $project, slaPolicy: $slaPolicy),
			'occurredAt'      => $this->values->datetime(value: ($fields['created'] ?? null)),
			'externalSystem'  => 'jira',
			'externalKey'     => $key,
			'notes'           => $this->values->foldNotes(comments: (array)($text['comments'] ?? []), authors: $commentAuthors, extra: []),
		];
		if ((string)$organisation !== '') {
			$payload['reporterOrganisation'] = $organisation;
		}

		$payload = array_merge($payload, $this->people(fields: $fields));
		$payload = array_merge($payload, $this->resolution(fields: $fields, ticketStatus: $ticketStatus));
		if ((string)$slaPolicy !== '') {
			$state = 'on-track';
			if (in_array($ticketStatus, ['resolved', 'closed'], true) === true) {
				$state = 'met';
			}

			$payload['agreement'] = ['kind' => 'resolution', 'state' => $state];
		}

		return array_filter($payload, fn (mixed $value): bool => $value !== null);
	}//end payload()

	/**
	 * The channel metadata: key, project, type, WBSO, SLA policy and epic label.
	 *
	 * @param array<string, mixed> $fields    The issue fields.
	 * @param string               $key       The Jira key.
	 * @param string               $project   The Jira project key.
	 * @param string|null          $slaPolicy The SLA policy's uuid, or null.
	 *
	 * @return array<string, mixed> The metadata.
	 */
	private function metadata(array $fields, string $key, string $project, string|null $slaPolicy): array {
		$metadata = ['externalKey' => $key, 'project' => $project, 'issueType' => (string)($fields['issuetype']['name'] ?? '')];
		$wbso     = ($fields[self::F_WBSO] ?? null);
		if ($this->values->falsy(value: $wbso) === false) {
			$metadata['wbso'] = $this->values->simplify(value: $wbso);
		}

		if ((string)$slaPolicy !== '') {
			$metadata['slaPolicy'] = $slaPolicy;
		}

		$parent = (string)($fields['parent']['key'] ?? '');
		if (isset($this->epics[$parent]) === true) {
			$metadata['labels'] = [$this->epics[$parent]];
		}

		return $metadata;
	}//end metadata()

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
