<?php

/**
 * Changed Jira CRM issues in, the SLA policy, leads and tickets out.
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
 * The `build_objects` step of jira-migration `importer/pipelines/crm.py`, for
 * the issues one sync run read. No writes happen here.
 *
 * AQ `Lead` issues become leads; BEHEER and BKISS issues except the types in
 * `CrmTicketPayload::NOT_AN_OBJECT` become tickets; every other issue is only
 * counted. Channels and epics are looked up in `$lookups`, the project's
 * `Sales Kanaal` and `Epic` issues, which an incremental read does not see
 * unless they changed. The Tempo account (`customfield_10028`) names the
 * organisation through the customer index; an account without a customer is
 * counted, never named.
 *
 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-ids-are-identical-to-the-python-importers-req-jts-003
 */
final class CrmObjects {
	public const LEAD_PROJECT    = 'AQ';
	public const TICKET_PROJECTS = ['BEHEER', 'BKISS'];

	private const F_ACCOUNT = 'customfield_10028';

	/**
	 * Organisation keys seen, account ids without a customer.
	 *
	 * @var array{organisations: array<string, true>, unmatched: array<string, true>}
	 */
	private array $seen = ['organisations' => [], 'unmatched' => []];

	/**
	 * Set up a run.
	 *
	 * @param array<string, string>                            $userMap   Atlassian account id => uid slug.
	 * @param array<string, array{key: string, name: string}> $customers Tempo account id => customer (`CrmPayloads::customers`).
	 * @param array{sales: string, service: string}            $pipelines The uuids of the set's pipelines.
	 * @param CrmAssignees|null                                $assignees The instance's accounts, or null.
	 */
	public function __construct(
		private readonly array $userMap,
		private readonly array $customers,
		private readonly array $pipelines,
		private readonly CrmAssignees|null $assignees=null,
	) {
	}//end __construct()

	/**
	 * The payloads of the changed CRM issues.
	 *
	 * @param array<int, array<string, mixed>>             $issues     The changed issues of AQ, BEHEER and BKISS.
	 * @param array<int, array<string, mixed>>             $lookups    The projects' Sales Kanaal and Epic issues.
	 * @param array<string, array<int, array<string, mixed>>> $comments Jira key => its comments, oldest first.
	 * @param string                                       $migratedAt When the run started, ISO 8601.
	 *
	 * @return array<string, mixed> `slaPolicy`, `leads`, `tickets` and counts (never values).
	 *
	 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-ids-are-identical-to-the-python-importers-req-jts-003
	 */
	public function build(array $issues, array $lookups, array $comments, string $migratedAt): array {
		$crm      = new CrmPayloads();
		$sla      = $crm->slaPolicy(migratedAt: $migratedAt);
		$channels = $this->titlesOf(issues: $lookups, type: 'Sales Kanaal', project: self::LEAD_PROJECT);
		$leads    = new CrmLeadPayload(
			pipeline: $this->pipelines['sales'],
			channels: $channels,
			epics: $this->titlesOf(issues: $lookups, type: 'Epic', project: self::LEAD_PROJECT),
			userMap: $this->userMap,
			assignees: $this->assignees
		);

		$out = ['slaPolicy' => $sla, 'leads' => [], 'tickets' => [], 'sourceCounts' => [], 'scrubFindings' => []];
		foreach ($issues as $issue) {
			$key     = (string)($issue['key'] ?? '');
			$project = $this->projectOf(key: $key);
			$type    = trim((string)($issue['fields']['issuetype']['name'] ?? ''));
			$out['sourceCounts'][$project . ':' . $type] = (($out['sourceCounts'][$project . ':' . $type] ?? 0) + 1);
			$kind = $this->kindOf(project: $project, type: $type);
			if ($kind === null) {
				continue;
			}

			$prepared = (new CrmText())->prepare(issue: $issue, comments: ($comments[$key] ?? []), userMap: $this->userMap);
			foreach ($prepared['findings'] as $finding => $count) {
				$out['scrubFindings'][$finding] = (($out['scrubFindings'][$finding] ?? 0) + $count);
			}

			$organisation = $this->organisationFor(issue: $issue);
			if ($kind === 'lead') {
				$out['leads'][] = $leads->payload(issue: $issue, text: $prepared['text'], organisation: $organisation, commentAuthors: $prepared['authors']);
				continue;
			}

			$tickets = new CrmTicketPayload(
				pipeline: $this->pipelines['service'],
				epics: $this->titlesOf(issues: $lookups, type: 'Epic', project: $project),
				userMap: $this->userMap,
				assignees: $this->assignees
			);
			$slaId   = null;
			if ($project === CrmPayloads::SLA_PROJECT) {
				$slaId = (string)$sla['@self']['id'];
			}

			$out['tickets'][] = $tickets->payload(
				issue: $issue,
				text: $prepared['text'],
				project: $project,
				organisation: $organisation,
				slaPolicy: $slaId,
				commentAuthors: $prepared['authors']
			);
		}//end foreach

		ksort($out['sourceCounts'], SORT_STRING);
		$out['organisations']     = count($this->seen['organisations']);
		$out['unmatchedAccounts'] = count($this->seen['unmatched']);
		$out['assignees']         = $this->assignees?->report();

		return $out;
	}//end build()

	/**
	 * Lead, ticket or null (counted only) for a project and issue type.
	 *
	 * @param string $project The Jira project key.
	 * @param string $type    The issue type.
	 *
	 * @return string|null The kind.
	 */
	private function kindOf(string $project, string $type): string|null {
		if ($project === self::LEAD_PROJECT && $type === 'Lead') {
			return 'lead';
		}

		if (in_array($project, self::TICKET_PROJECTS, true) === true && in_array($type, CrmTicketPayload::NOT_AN_OBJECT, true) === false) {
			return 'ticket';
		}

		return null;
	}//end kindOf()

	/**
	 * Key => title of one project's issues of one type.
	 *
	 * @param array<int, array<string, mixed>> $issues  The issues.
	 * @param string                           $type    The issue type.
	 * @param string                           $project The Jira project key.
	 *
	 * @return array<string, string> The titles.
	 */
	private function titlesOf(array $issues, string $type, string $project): array {
		$values = new CrmValues();
		$titles = [];
		foreach ($issues as $issue) {
			$key = (string)($issue['key'] ?? '');
			if ($this->projectOf(key: $key) !== $project || trim((string)($issue['fields']['issuetype']['name'] ?? '')) !== $type) {
				continue;
			}

			$titles[$key] = $values->text(value: ($issue['fields']['summary'] ?? null));
		}

		return $titles;
	}//end titlesOf()

	/**
	 * The customer name behind an issue's Tempo account.
	 *
	 * @param array<string, mixed> $issue The issue.
	 *
	 * @return string|null The name.
	 */
	private function organisationFor(array $issue): string|null {
		$account = ($issue['fields'][self::F_ACCOUNT] ?? null);
		if (is_array($account) === false || isset($account['id']) === false) {
			return null;
		}

		$customer = ($this->customers[(string)$account['id']] ?? null);
		if ($customer === null) {
			$this->seen['unmatched'][(string)$account['id']] = true;
			return null;
		}

		$this->seen['organisations'][$customer['key']] = true;
		return $customer['name'];
	}//end organisationFor()

	/**
	 * The project key of an issue key.
	 *
	 * @param string $key The issue key.
	 *
	 * @return string The project key.
	 */
	private function projectOf(string $key): string {
		$project = strstr($key, '-', true);
		if ($project === false) {
			return $key;
		}

		return $project;
	}//end projectOf()
}//end class
