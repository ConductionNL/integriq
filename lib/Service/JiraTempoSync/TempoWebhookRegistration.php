<?php

/**
 * Keeps the Tempo webhook subscriptions in step with the settings.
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
use OCP\IURLGenerator;

/**
 * Keeps one Tempo subscription per worklog event in step with the settings (task 3.4d-3).
 *
 * - Enabled, not a dry run, with a `tempoWebhookSecret` credential: each worklog
 *   event gets a subscription (`POST /4/webhooks/subscriptions`) pointing at this
 *   instance's receiver. The shared secrets from the create answers are written
 *   over that credential (`TempoSecretWriter`); the app config keeps only the url
 *   and the subscription ids (`jira_tempo_sync_tempo_webhooks`).
 * - Kept and the url unchanged: a subscription Tempo inactivated after failed
 *   deliveries is reactivated (`PATCH .../refresh`).
 * - Switched off, back to a dry run, or a new url: the kept subscriptions are
 *   removed (`DELETE`). A removal Tempo refuses keeps its id for the next pass.
 *
 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-tempo-worklogs-arrive-by-webhook-req-jts-016
 */
final class TempoWebhookRegistration {
	public const STATE_KEY = 'jira_tempo_sync_tempo_webhooks';
	public const ENDPOINT  = '/4/webhooks/subscriptions';
	public const ROUTE     = 'integriq.tempoWebhook.receive';

	/**
	 * Constructor.
	 *
	 * @param SyncSettings      $settings  The sync settings.
	 * @param SourceWriter      $writer    Calls Tempo with the brokered token.
	 * @param TempoSecretWriter $secrets   Stores the shared secrets in the broker.
	 * @param IAppConfig        $appConfig Keeps the url and the subscription ids.
	 * @param IURLGenerator     $urls      This instance's receiver url.
	 */
	public function __construct(
		private readonly SyncSettings $settings,
		private readonly SourceWriter $writer,
		private readonly TempoSecretWriter $secrets,
		private readonly IAppConfig $appConfig,
		private readonly IURLGenerator $urls,
	) {
	}//end __construct()

	/**
	 * Bring the Tempo subscriptions in line with the settings.
	 *
	 * @return array{outcome: string, error?: string} `absent`, `removed`, `kept`, `refreshed`, `registered` or a failure.
	 *
	 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-tempo-worklogs-arrive-by-webhook-req-jts-016
	 */
	public function ensure(): array {
		$settings = $this->settings->settings();
		$kept     = $this->state();
		$credential = (string) ($settings['tempoWebhookSecret'] ?? '');
		if ($settings['enabled'] !== true || $settings['dryRun'] !== false || $credential === '') {
			return $this->remove(kept: $kept);
		}

		$url = $this->urls->linkToRouteAbsolute(self::ROUTE);
		if (($kept['url'] ?? '') === $url && count((array) ($kept['ids'] ?? [])) === count(TempoWebhookEvent::WORKLOG_EVENTS)) {
			return $this->refresh(ids: (array) $kept['ids']);
		}

		$removed = $this->remove(kept: $kept);
		if ($removed['outcome'] === 'remove-failed') {
			return $removed;
		}

		return $this->register(url: $url, credential: $credential);
	}//end ensure()

	/**
	 * Create one subscription per worklog event and store their secrets.
	 *
	 * @param string $url        The receiver url.
	 * @param string $credential The broker credential for the secrets.
	 *
	 * @return array{outcome: string, error?: string} The outcome.
	 */
	private function register(string $url, string $credential): array {
		$ids     = [];
		$secrets = [];
		foreach (array_keys(TempoWebhookEvent::WORKLOG_EVENTS) as $event) {
			$body   = ['url' => $url, 'name' => 'Integriq Jira and Tempo sync', 'event' => $event];
			$answer = $this->writer->send(slug: TempoWorklogPager::SOURCE, endpoint: self::ENDPOINT, method: 'POST', body: $body);
			$id     = (string) ($answer['body']['id'] ?? '');
			if ($answer['error'] !== '' || $id === '' || (string) ($answer['body']['sharedSecret'] ?? '') === '') {
				$this->keep(state: ['url' => $url, 'ids' => $ids]);
				return ['outcome' => 'register-failed', 'error' => self::failure(error: $answer['error'])];
			}

			$ids[$event]     = $id;
			$secrets[$event] = (string) $answer['body']['sharedSecret'];
		}

		$this->keep(state: ['url' => $url, 'ids' => $ids]);
		if ($this->secrets->write(credentialId: $credential, secrets: $secrets) === false) {
			$this->keep(state: ['url' => '', 'ids' => $ids]);
			return ['outcome' => 'secret-store-failed'];
		}

		return ['outcome' => 'registered'];
	}//end register()

	/**
	 * Why a create failed, secret-free.
	 *
	 * @param string $error The source's error, '' when it answered without id or secret.
	 *
	 * @return string The reason.
	 */
	private static function failure(string $error): string {
		if ($error !== '') {
			return $error;
		}

		return 'Tempo answered no id or secret.';
	}//end failure()

	/**
	 * Reactivate the kept subscriptions Tempo inactivated.
	 *
	 * @param array<string, string> $ids Event => subscription id.
	 *
	 * @return array{outcome: string} `kept` or `refreshed`.
	 */
	private function refresh(array $ids): array {
		$outcome = 'kept';
		foreach ($ids as $id) {
			$answer = $this->writer->send(slug: TempoWorklogPager::SOURCE, endpoint: self::ENDPOINT.'/'.rawurlencode((string) $id), method: 'GET');
			if ($answer['error'] === '' && ($answer['body']['active'] ?? true) === false) {
				$this->writer->send(slug: TempoWorklogPager::SOURCE, endpoint: self::ENDPOINT.'/'.rawurlencode((string) $id).'/refresh', method: 'PATCH');
				$outcome = 'refreshed';
			}
		}

		return ['outcome' => $outcome];
	}//end refresh()

	/**
	 * Remove the kept subscriptions; a refused removal keeps its id.
	 *
	 * @param array<string, mixed> $kept The kept state.
	 *
	 * @return array{outcome: string, error?: string} `absent`, `removed` or `remove-failed`.
	 */
	private function remove(array $kept): array {
		$ids = (array) ($kept['ids'] ?? []);
		if ($ids === []) {
			return ['outcome' => 'absent'];
		}

		$left = [];
		foreach ($ids as $event => $id) {
			$answer = $this->writer->send(slug: TempoWorklogPager::SOURCE, endpoint: self::ENDPOINT.'/'.rawurlencode((string) $id), method: 'DELETE');
			if ($answer['error'] !== '' && $answer['status'] !== 404) {
				$left[$event] = $id;
			}
		}

		$this->keep(state: ['url' => '', 'ids' => $left]);
		if ($left !== []) {
			return ['outcome' => 'remove-failed', 'error' => 'Tempo refused a removal.'];
		}

		return ['outcome' => 'removed'];
	}//end remove()

	/**
	 * The kept state.
	 *
	 * @return array<string, mixed> The url and the ids.
	 */
	private function state(): array {
		$state = json_decode($this->appConfig->getValueString(AppIdentity::APP_ID, self::STATE_KEY, '{}'), true);
		if (is_array($state) === false) {
			return [];
		}

		return $state;
	}//end state()

	/**
	 * Keep the state.
	 *
	 * @param array<string, mixed> $state The url and the ids.
	 *
	 * @return void
	 */
	private function keep(array $state): void {
		$this->appConfig->setValueString(AppIdentity::APP_ID, self::STATE_KEY, (string) json_encode($state));
	}//end keep()
}//end class
