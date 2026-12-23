<?php

/**
 * Registers and removes the Jira Cloud admin webhook of the sync.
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

use OCP\IAppConfig;
use OCP\IURLGenerator;

/**
 * Keeps exactly one Jira admin webhook in step with the settings (task 3.4c).
 *
 * - Enabled, not a dry run, with projects and a readable secret: the webhook is
 *   registered (`POST /rest/webhooks/1.0/webhook`) for the events of REQ-JTS-008,
 *   filtered on `project in (...)`, signed with the broker-held secret, pointing
 *   at this instance's receiver. Its id and a fingerprint of url, projects and
 *   secret are kept in the app config (`jira_tempo_sync_webhook`), never the secret.
 * - When the fingerprint changes, the old webhook is removed and a new one made.
 * - Switched off (or back to a dry run, or without projects): the kept webhook
 *   is removed (`DELETE`) and forgotten. A removal Jira refuses keeps the id, so
 *   the next pass tries again.
 *
 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-the-sync-is-driven-by-jira-webhooks-req-jts-008
 */
final class JiraWebhookRegistration {
	public const STATE_KEY = 'jira_tempo_sync_webhook';
	public const ENDPOINT  = '/rest/webhooks/1.0/webhook';
	public const ROUTE     = 'integriq.jiraWebhook.receive';
	public const EVENTS    = [
		'jira:issue_created',
		'jira:issue_updated',
		'jira:issue_deleted',
		'comment_created',
		'comment_updated',
		'comment_deleted',
		'worklog_created',
		'worklog_updated',
		'worklog_deleted',
		'issuelink_created',
		'issuelink_deleted',
		'project_created',
		'project_updated',
		'project_deleted',
	];

	/**
	 * Constructor.
	 *
	 * @param SyncSettings      $settings  The sync settings.
	 * @param JiraWebhookSecret $secrets   The broker-held webhook secret.
	 * @param SourceWriter      $writer    Sends the registration through the brokered source.
	 * @param IAppConfig        $appConfig Keeps the webhook id and fingerprint.
	 * @param IURLGenerator     $urls      The receiver's absolute URL.
	 *
	 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-the-sync-is-driven-by-jira-webhooks-req-jts-008
	 */
	public function __construct(
		private readonly SyncSettings $settings,
		private readonly JiraWebhookSecret $secrets,
		private readonly SourceWriter $writer,
		private readonly IAppConfig $appConfig,
		private readonly IURLGenerator $urls,
	) {
	}//end __construct()

	/**
	 * Bring the Jira webhook in line with the settings.
	 *
	 * @return array{outcome: string, error?: string} registered, kept, removed, absent, or why nothing was done.
	 *
	 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-the-sync-is-driven-by-jira-webhooks-req-jts-008
	 */
	public function ensure(): array {
		$settings = $this->settings->settings();
		$projects = self::projects(keys: (array) $settings['projects']);
		$kept     = $this->state();
		if ($settings['enabled'] !== true || $settings['dryRun'] !== false || $projects === []) {
			return $this->remove(kept: $kept, outcome: 'absent');
		}

		$secret = $this->secrets->secret(credentialId: (string) $settings['webhookSecret']);
		if ($secret === '') {
			return ['outcome' => 'no-secret'];
		}

		return $this->converge(kept: $kept, wanted: ['url' => $this->urls->linkToRouteAbsolute(self::ROUTE), 'projects' => $projects, 'secret' => $secret]);
	}//end ensure()

	/**
	 * Keep the webhook whose fingerprint still matches, else replace it.
	 *
	 * @param array<string, string>                                   $kept   The kept id and fingerprint.
	 * @param array{url: string, projects: list<string>, secret: string} $wanted The receiver URL, the project keys and the signing secret.
	 *
	 * @return array{outcome: string, error?: string} kept, registered, or why not.
	 */
	private function converge(array $kept, array $wanted): array {
		$wanted['fingerprint'] = hash('sha256', $wanted['url']."\n".implode(',', $wanted['projects'])."\n".hash('sha256', $wanted['secret']));
		if (($kept['id'] ?? '') !== '' && ($kept['fingerprint'] ?? '') === $wanted['fingerprint']) {
			return ['outcome' => 'kept'];
		}

		$removed = $this->remove(kept: $kept, outcome: 'absent');
		if ($removed['outcome'] === 'remove-failed') {
			return $removed;
		}

		return $this->register(wanted: $wanted);
	}//end converge()

	/**
	 * Register the webhook and keep its id.
	 *
	 * @param array<string, mixed> $wanted `{url, projects, secret, fingerprint}`: receiver URL, project keys, signing secret, fingerprint.
	 *
	 * @return array{outcome: string, error?: string} registered or register-failed.
	 */
	private function register(array $wanted): array {
		$request = ['endpoint' => self::ENDPOINT, 'method' => 'POST', 'body' => self::webhook(wanted: $wanted)];
		$answer  = $this->writer->send(slug: JiraIssuePager::SOURCE, request: $request);
		$id      = self::idOf(body: $answer['body']);
		if ($answer['error'] !== '') {
			return ['outcome' => 'register-failed', 'error' => $answer['error']];
		}

		if ($id === '') {
			return ['outcome' => 'register-failed', 'error' => 'Jira answered no webhook id.'];
		}

		$this->keep(state: ['id' => $id, 'fingerprint' => $wanted['fingerprint']]);
		return ['outcome' => 'registered'];
	}//end register()

	/**
	 * The webhook Jira is asked to create.
	 *
	 * @param array{url: string, projects: list<string>, secret: string} $wanted The receiver URL, project keys and signing secret.
	 *
	 * @return array<string, mixed> The request body.
	 */
	private static function webhook(array $wanted): array {
		return [
			'name'        => 'Integriq Jira and Tempo sync',
			'url'         => $wanted['url'],
			'events'      => self::EVENTS,
			'filters'     => ['issue-related-events-section' => 'project in ("'.implode('", "', $wanted['projects']).'")'],
			'excludeBody' => false,
			'secret'      => $wanted['secret'],
		];
	}//end webhook()

	/**
	 * Remove the kept webhook, if any.
	 *
	 * @param array<string, string> $kept    The kept id and fingerprint.
	 * @param string                $outcome The outcome when nothing was kept.
	 *
	 * @return array{outcome: string, error?: string} removed, the given outcome, or remove-failed.
	 */
	private function remove(array $kept, string $outcome): array {
		$id = (string) ($kept['id'] ?? '');
		if ($id === '') {
			return ['outcome' => $outcome];
		}

		$answer = $this->writer->send(slug: JiraIssuePager::SOURCE, request: ['endpoint' => self::ENDPOINT.'/'.rawurlencode($id), 'method' => 'DELETE']);
		if ($answer['error'] !== '' && $answer['status'] !== 404) {
			return ['outcome' => 'remove-failed', 'error' => $answer['error']];
		}

		$this->keep(state: []);
		return ['outcome' => 'removed'];
	}//end remove()

	/**
	 * The webhook id in Jira's answer: `self` ends in `/webhook/<id>`.
	 *
	 * @param array<string, mixed> $body The decoded answer.
	 *
	 * @return string The id, or ''.
	 */
	private static function idOf(array $body): string {
		$self = (string) ($body['self'] ?? '');
		if (preg_match('#/webhook/([0-9]+)$#', $self, $match) === 1) {
			return $match[1];
		}

		return '';
	}//end idOf()

	/**
	 * The valid project keys, sorted, so the fingerprint ignores order.
	 *
	 * @param array<int, mixed> $keys The configured keys.
	 *
	 * @return list<string> The keys.
	 */
	private static function projects(array $keys): array {
		$valid = array_values(array_filter(array_map('strval', $keys), static fn (string $key): bool => preg_match('/^[A-Z][A-Z0-9_]*$/', $key) === 1));
		sort($valid);
		return $valid;
	}//end projects()

	/**
	 * The kept webhook state.
	 *
	 * @return array<string, string> The id and fingerprint, or [].
	 */
	private function state(): array {
		return (new KeptState(appConfig: $this->appConfig, key: self::STATE_KEY))->read();
	}//end state()

	/**
	 * Keep the webhook state.
	 *
	 * @param array<string, string> $state The id and fingerprint, or [] to forget.
	 *
	 * @return void
	 */
	private function keep(array $state): void {
		(new KeptState(appConfig: $this->appConfig, key: self::STATE_KEY))->keep(state: $state);
	}//end keep()
}//end class
