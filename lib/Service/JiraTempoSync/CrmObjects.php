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
	 * The build in progress: the lookups, the comments, the SLA policy id and the lead mapping.
	 *
	 * @var array<string, mixed>
	 */
	private array $pass = [];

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
	 * @param array<string, mixed> $read       `issues` (the changed issues of AQ, BEHEER and BKISS), `lookups` (the
	 *                                         projects' Sales Kanaal and Epic issues) and `comments` (Jira key => its
	 *                                         comments, oldest first).
	 * @param string               $migratedAt When the run started, ISO 8601.
	 *
	 * @return array<string, mixed> `slaPolicy`, `leads`, `tickets` and counts (never values).
	 *
	 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-ids-are-identical-to-the-python-importers-req-jts-003
	 */
	public function build(array $read, string $migratedAt): array {
		$sla        = (new CrmPayloads())->slaPolicy(migratedAt: $migratedAt);
		$this->pass = ['lookups' => (array)($read['lookups'] ?? []), 'comments' => (array)($read['comments'] ?? [])];
		$this->pass += ['slaId' => (string)$sla['@self']['id'], 'leads' => $this->leadPayload()];

		$out = ['slaPolicy' => $sla, 'leads' => [], 'tickets' => [], 'sourceCounts' => [], 'scrubFindings' => []];
		foreach ((array)($read['issues'] ?? []) as $issue) {
			$out = $this->add(out: $out, issue: $issue);
		}

		ksort($out['sourceCounts'], SORT_STRING);
		$out['organisations']     = count($this->seen['organisations']);
		$out['unmatchedAccounts'] = count($this->seen['unmatched']);
		$out['assignees']         = $this->assignees?->report();

		return $out;
	}//end build()

	/**
	 * The lead mapping of this build, with the AQ channels and epics.
	 *
	 * @return CrmLeadPayload The mapping.
	 */
	private function leadPayload(): CrmLeadPayload {
		return new CrmLeadPayload(
			pipeline: $this->pipelines['sales'],
			channels: $this->titlesOf(type: 'Sales Kanaal', project: self::LEAD_PROJECT),
			epics: $this->titlesOf(type: 'Epic', project: self::LEAD_PROJECT),
			userMap: $this->userMap,
			assignees: $this->assignees
		);
	}//end leadPayload()

	/**
	 * Count one issue and, when it is a lead or a ticket, add its payload.
	 *
	 * @param array<string, mixed> $out   The build so far.
	 * @param array<string, mixed> $issue The issue.
	 *
	 * @return array<string, mixed> The build with the issue.
	 */
	private function add(array $out, array $issue): array {
		$key     = (string)($issue['key'] ?? '');
		$project = $this->projectOf(key: $key);
		$type    = trim((string)($issue['fields']['issuetype']['name'] ?? ''));
		$out['sourceCounts'][$project . ':' . $type] = (($out['sourceCounts'][$project . ':' . $type] ?? 0) + 1);
		$kind = $this->kindOf(project: $project, type: $type);
		if ($kind === null) {
			return $out;
		}

		return $this->addObject(out: $out, at: ['issue' => $issue, 'key' => $key, 'project' => $project, 'kind' => $kind]);
	}//end add()

	/**
	 * Add the payload of a lead or ticket issue, and its scrub findings.
	 *
	 * @param array<string, mixed> $out The build so far.
	 * @param array<string, mixed> $at  The `issue`, its `key`, `project` and `kind` (lead or ticket).
	 *
	 * @return array<string, mixed> The build with the payload.
	 */
	private function addObject(array $out, array $at): array {
		$issue    = $at['issue'];
		$prepared = (new CrmText(userMap: $this->userMap))->prepare(issue: $issue, comments: ($this->pass['comments'][$at['key']] ?? []));
		$out['scrubFindings'] = self::summed(counts: $out['scrubFindings'], more: $prepared['findings']);
		$organisation         = $this->organisationFor(issue: $issue);
		if ($at['kind'] === 'lead') {
			$out['leads'][] = $this->pass['leads']->payload(issue: $issue, prepared: $prepared + ['organisation' => $organisation]);
			return $out;
		}

		$out['tickets'][] = $this->ticket(issue: $issue, prepared: $prepared + ['project' => $at['project'], 'organisation' => $organisation]);
		return $out;
	}//end addObject()

	/**
	 * The ticket payload of a BEHEER or BKISS issue; BEHEER tickets carry the SLA policy.
	 *
	 * @param array<string, mixed> $issue    The issue.
	 * @param array<string, mixed> $prepared The scrubbed text, authors, organisation and `project`.
	 *
	 * @return array<string, mixed> The ticket.
	 */
	private function ticket(array $issue, array $prepared): array {
		$project = (string)$prepared['project'];
		$tickets = new CrmTicketPayload(
			pipeline: $this->pipelines['service'],
			epics: $this->titlesOf(type: 'Epic', project: $project),
			userMap: $this->userMap,
			assignees: $this->assignees
		);
		$slaId   = null;
		if ($project === CrmPayloads::SLA_PROJECT) {
			$slaId = $this->pass['slaId'];
		}

		return $tickets->payload(issue: $issue, prepared: $prepared + ['slaPolicy' => $slaId]);
	}//end ticket()

	/**
	 * Add counts per name.
	 *
	 * @param array<string, int> $counts The counts so far.
	 * @param array<string, int> $more   The counts to add.
	 *
	 * @return array<string, int> The sums.
	 */
	private static function summed(array $counts, array $more): array {
		foreach ($more as $name => $count) {
			$counts[$name] = (($counts[$name] ?? 0) + $count);
		}

		return $counts;
	}//end summed()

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
	 * @param string $type    The issue type.
	 * @param string $project The Jira project key.
	 *
	 * @return array<string, string> The titles, from this build's lookups.
	 */
	private function titlesOf(string $type, string $project): array {
		$values = new CrmValues();
		$titles = [];
		foreach ($this->pass['lookups'] as $issue) {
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
