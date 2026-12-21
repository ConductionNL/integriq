<?php

/**
 * The settings of the Jira and Tempo synchronisation.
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

use OCA\Integriq\Kernel\AppIdentity;
use OCP\IAppConfig;

/**
 * The sync's settings and cursors, kept in integriq's app config.
 *
 * `jira_tempo_sync` holds a JSON object; every key is optional:
 * - `enabled` (false): the 15-minute job does nothing until it is true.
 * - `dryRun` (true): read, map and compare, write nothing, keep the cursor.
 * - `site`: `https://<site>.atlassian.net`, for the case's issue URL.
 * - `projects`: Jira project keys; empty reads every project the account sees.
 * - `timeZone` (Europe/Amsterdam): the Jira account's time zone, for JQL.
 * - `caseType`: the uuid of the conduction-issues Issue case type.
 * - `caseTypes` (''): `split` routes each issue to the case type of its Jira issue type
 *   (conduction-issues 1.2.0, dossiq#10108); empty keeps every issue an Issue case.
 * - `userMap`: Atlassian account id => Nextcloud user id.
 * - `watchers` (true): Jira watchers in the user map follow their case.
 * - `tempoWebhookSecret`: broker credential id of the Tempo subscriptions' shared secret.
 * - `cases`, `results`, `timeEntries`, `leaveRequests`: `{register, schema}` targets.
 * - `strippenkaart`: `{enabled, pools, drawdowns}`, the nightly prepaid-card pass into shillinq.
 * Settings hold no token: the credentials are broker credentials of the sources.
 *
 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-the-sync-is-incremental-read-only-and-idempotent-req-jts-004
 */
final class SyncSettings {
	public const SETTINGS_KEY = 'jira_tempo_sync';
	public const CURSORS_KEY  = 'jira_tempo_sync_cursors';
	public const POLLED_KEY   = 'jira_tempo_sync_polled_at';
	public const TEMPO_POLLED_KEY = 'jira_tempo_sync_tempo_polled_at';
	public const RETRY_KEY        = 'jira_tempo_sync_retry_issues';
	public const RETRY_LIMIT      = 200;

	/**
	 * The defaults.
	 */
	private const DEFAULTS = [
		'enabled'       => false,
		'dryRun'        => true,
		'site'          => '',
		'projects'      => [],
		'timeZone'      => 'Europe/Amsterdam',
		'caseType'      => '',
		'caseTypes'     => '',
		'userMap'       => [],
		'cases'         => ['register' => 'dossiq', 'schema' => 'case'],
		'results'       => ['register' => 'dossiq', 'schema' => 'result'],
		'timeEntries'   => ['register' => 'humaniq', 'schema' => 'timeEntry'],
		'leaveRequests' => ['register' => 'humaniq', 'schema' => 'leaveRequest'],
		'crm'           => self::CRM_DEFAULTS,
		'strippenkaart' => self::STRIPPENKAART_DEFAULTS,
		'webhookSecret' => '',
		'watchers'      => true,
		'tempoWebhookSecret' => '',
	];

	/**
	 * The defaults of the CRM read (AQ, BEHEER, BKISS into pipelinq), off until enabled.
	 */
	public const CRM_DEFAULTS = [
		'enabled'     => false,
		'pipelines'   => ['register' => 'pipelinq', 'schema' => 'pipeline'],
		'slaPolicies' => ['register' => 'sla', 'schema' => 'slaPolicy'],
		'leads'       => ['register' => 'pipelinq', 'schema' => 'lead'],
		'tickets'     => ['register' => 'pipelinq', 'schema' => 'ticket'],
	];

	/**
	 * The defaults of the strippenkaart pass (Tempo prepaid hour cards into shillinq), off until enabled.
	 */
	public const STRIPPENKAART_DEFAULTS = [
		'enabled'   => false,
		'pools'     => ['register' => 'shillinq', 'schema' => 'retainerPool'],
		'drawdowns' => ['register' => 'shillinq', 'schema' => 'retainerDrawdown'],
	];

	/**
	 * Constructor.
	 *
	 * @param IAppConfig $appConfig integriq's app config.
	 */
	public function __construct(
		private readonly IAppConfig $appConfig,
	) {
	}//end __construct()

	/**
	 * The settings, defaults filled in.
	 *
	 * @return array<string, mixed> The settings.
	 *
	 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-the-sync-is-incremental-read-only-and-idempotent-req-jts-004
	 */
	public function settings(): array {
		$stored = json_decode($this->appConfig->getValueString(AppIdentity::APP_ID, self::SETTINGS_KEY, '{}'), true);
		if (is_array($stored) === false) {
			$stored = [];
		}

		$settings        = array_replace(self::DEFAULTS, array_intersect_key($stored, self::DEFAULTS));
		$settings['crm'] = array_replace(self::CRM_DEFAULTS, array_intersect_key((array)$settings['crm'], self::CRM_DEFAULTS));
		$settings['strippenkaart'] = array_replace(
			self::STRIPPENKAART_DEFAULTS,
			array_intersect_key((array)$settings['strippenkaart'], self::STRIPPENKAART_DEFAULTS)
		);

		return $settings;
	}//end settings()

	/**
	 * The stored cursor of one read.
	 *
	 * @param string $read `jira-issues` or `tempo-worklogs`.
	 *
	 * @return string|null The cursor.
	 *
	 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-the-sync-is-incremental-read-only-and-idempotent-req-jts-004
	 */
	public function cursor(string $read): string|null {
		$cursor = ($this->cursors()[$read] ?? null);
		if (is_string($cursor) === false || $cursor === '') {
			return null;
		}

		return $cursor;
	}//end cursor()

	/**
	 * Store the cursor of one read.
	 *
	 * @param string $read   The read.
	 * @param string $cursor The cursor.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-the-sync-is-incremental-read-only-and-idempotent-req-jts-004
	 */
	public function setCursor(string $read, string $cursor): void {
		$cursors        = $this->cursors();
		$cursors[$read] = $cursor;
		$this->appConfig->setValueString(AppIdentity::APP_ID, self::CURSORS_KEY, (string)json_encode($cursors));
	}//end setCursor()

	/**
	 * Whether the Jira webhook is registered (task 3.4c keeps its id).
	 *
	 * @return bool True when a webhook id is kept.
	 *
	 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-the-sync-is-driven-by-jira-webhooks-req-jts-008
	 */
	public function webhookRegistered(): bool {
		$state = json_decode($this->appConfig->getValueString(AppIdentity::APP_ID, JiraWebhookRegistration::STATE_KEY, '{}'), true);

		return is_array($state) === true && is_string($state['id'] ?? null) === true && $state['id'] !== '';
	}//end webhookRegistered()

	/**
	 * Whether every Tempo worklog subscription is registered (task 3.4d-3 keeps the url and the ids).
	 *
	 * @return bool True when the url and one id per worklog event are kept.
	 *
	 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-tempo-worklogs-arrive-by-webhook-req-jts-016
	 */
	public function tempoWebhookRegistered(): bool {
		$state = json_decode($this->appConfig->getValueString(AppIdentity::APP_ID, TempoWebhookRegistration::STATE_KEY, '{}'), true);
		if (is_array($state) === false || ($state['url'] ?? '') === '') {
			return false;
		}

		return count((array) ($state['ids'] ?? [])) === count(TempoWebhookEvent::WORKLOG_EVENTS);
	}//end tempoWebhookRegistered()

	/**
	 * When the last complete polled read ended, as a Unix time, or null.
	 *
	 * @param string $read The read: Jira issues (default) or Tempo worklogs.
	 *
	 * @return int|null The time.
	 *
	 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-the-sync-is-driven-by-jira-webhooks-req-jts-008
	 */
	public function polledAt(string $read=JiraTempoSyncRun::READ_ISSUES): int|null {
		$value = $this->appConfig->getValueString(AppIdentity::APP_ID, self::polledKey(read: $read), '');
		if (ctype_digit($value) === false) {
			return null;
		}

		return (int) $value;
	}//end polledAt()

	/**
	 * The numeric ids of issues whose write failed in the last complete pass; the next pass reads them again.
	 *
	 * @return list<string> Issue ids.
	 *
	 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-the-sync-is-incremental-read-only-and-idempotent-req-jts-004
	 */
	public function retryIssues(): array {
		$ids = json_decode($this->appConfig->getValueString(AppIdentity::APP_ID, self::RETRY_KEY, '[]'), true);
		if (is_array($ids) === false) {
			return [];
		}

		return array_values(array_filter(array_map('strval', $ids), 'ctype_digit'));
	}//end retryIssues()

	/**
	 * Store the issues to read again, numeric ids only, at most RETRY_LIMIT.
	 *
	 * @param list<string> $ids Issue ids.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-the-sync-is-incremental-read-only-and-idempotent-req-jts-004
	 */
	public function setRetryIssues(array $ids): void {
		$ids = array_slice(array_values(array_unique(array_filter(array_map('strval', $ids), 'ctype_digit'))), 0, self::RETRY_LIMIT);
		$this->appConfig->setValueString(AppIdentity::APP_ID, self::RETRY_KEY, (string)json_encode($ids));
	}//end setRetryIssues()

	/**
	 * Record a complete polled read.
	 *
	 * @param int    $time The Unix time it ended.
	 * @param string $read The read: Jira issues (default) or Tempo worklogs.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-the-sync-is-driven-by-jira-webhooks-req-jts-008
	 */
	public function setPolledAt(int $time, string $read=JiraTempoSyncRun::READ_ISSUES): void {
		$this->appConfig->setValueString(AppIdentity::APP_ID, self::polledKey(read: $read), (string) $time);
	}//end setPolledAt()

	/**
	 * The app config key of a read's last complete poll.
	 *
	 * @param string $read The read.
	 *
	 * @return string The key.
	 */
	private static function polledKey(string $read): string {
		if ($read === JiraTempoSyncRun::READ_WORKLOGS) {
			return self::TEMPO_POLLED_KEY;
		}

		return self::POLLED_KEY;
	}//end polledKey()

	/**
	 * Every stored cursor.
	 *
	 * @return array<string, mixed> Read => cursor.
	 */
	private function cursors(): array {
		$cursors = json_decode($this->appConfig->getValueString(AppIdentity::APP_ID, self::CURSORS_KEY, '{}'), true);
		if (is_array($cursors) === false) {
			return [];
		}

		return $cursors;
	}//end cursors()
}//end class
