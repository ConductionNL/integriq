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

use OCP\IAppConfig;
use OCP\IURLGenerator;

/**
 * Keeps one Tempo subscription per worklog event in step with the settings (task 3.4d-3).
 *
 * - Enabled, not a dry run, with a `tempoWebhookSecret` credential: each worklog
 *   event gets a subscription (`POST /webhooks/subscriptions` under the source's `/4` location) pointing at this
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
	public const ENDPOINT  = '/webhooks/subscriptions';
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
		$kept       = $this->kept()->read();
		$settings   = $this->settings->settings();
		$credential = (string) ($settings['tempoWebhookSecret'] ?? '');
		if ($settings['enabled'] !== true || $settings['dryRun'] !== false || $credential === '') {
			return $this->remove(kept: $kept);
		}

		return $this->converge(kept: $kept, wanted: ['url' => $this->urls->linkToRouteAbsolute(self::ROUTE), 'credential' => $credential]);
	}//end ensure()

	/**
	 * Refresh the kept subscriptions while they still point here, else replace them.
	 *
	 * @param array<string, mixed>                     $kept   The kept url and ids.
	 * @param array{url: string, credential: string} $wanted The receiver url and the broker credential for the secrets.
	 *
	 * @return array{outcome: string, error?: string} The outcome.
	 */
	private function converge(array $kept, array $wanted): array {
		$ids = (array) ($kept['ids'] ?? []);
		if (($kept['url'] ?? '') === $wanted['url'] && count($ids) === count(TempoWebhookEvent::WORKLOG_EVENTS)) {
			return $this->refresh(ids: $ids);
		}

		$removed = $this->remove(kept: $kept);
		if ($removed['outcome'] === 'remove-failed') {
			return $removed;
		}

		return $this->register(url: $wanted['url'], credential: $wanted['credential']);
	}//end converge()

	/**
	 * Create one subscription per worklog event and store their secrets.
	 *
	 * @param string $url        The receiver url.
	 * @param string $credential The broker credential for the secrets.
	 *
	 * @return array{outcome: string, error?: string} The outcome.
	 */
	private function register(string $url, string $credential): array {
		$made = $this->subscribe(url: $url);
		$this->kept()->keep(state: ['url' => $url, 'ids' => $made['ids']]);
		if (isset($made['failure']) === true) {
			return ['outcome' => 'register-failed', 'error' => $made['failure']];
		}

		if ($this->secrets->write(credentialId: $credential, secrets: $made['secrets']) === false) {
			$this->kept()->keep(state: ['url' => '', 'ids' => $made['ids']]);
			return ['outcome' => 'secret-store-failed'];
		}

		return ['outcome' => 'registered'];
	}//end register()

	/**
	 * Create the subscriptions, stopping at the first Tempo refuses.
	 *
	 * @param string $url The receiver url.
	 *
	 * @return array<string, mixed> `{ids, secrets}` (event => id, event => shared secret) of those made, plus `failure` when one was refused.
	 */
	private function subscribe(string $url): array {
		$made = ['ids' => [], 'secrets' => []];
		foreach (array_keys(TempoWebhookEvent::WORKLOG_EVENTS) as $event) {
			$body   = ['url' => $url, 'name' => 'Integriq Jira and Tempo sync', 'event' => $event];
			$answer = $this->writer->send(slug: TempoWorklogPager::SOURCE, request: ['endpoint' => self::ENDPOINT, 'method' => 'POST', 'body' => $body]);
			$id     = (string) ($answer['body']['id'] ?? '');
			$secret = (string) ($answer['body']['sharedSecret'] ?? '');
			if ($answer['error'] !== '' || $id === '' || $secret === '') {
				return $made + ['failure' => self::failure(error: $answer['error'])];
			}

			$made['ids'][$event]     = $id;
			$made['secrets'][$event] = $secret;
		}

		return $made;
	}//end subscribe()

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
			$path   = self::ENDPOINT.'/'.rawurlencode((string) $id);
			$answer = $this->writer->send(slug: TempoWorklogPager::SOURCE, request: ['endpoint' => $path, 'method' => 'GET']);
			if ($answer['error'] === '' && ($answer['body']['active'] ?? true) === false) {
				$this->writer->send(slug: TempoWorklogPager::SOURCE, request: ['endpoint' => $path.'/refresh', 'method' => 'PATCH']);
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

		$left = $this->unsubscribe(ids: $ids);
		$this->kept()->keep(state: ['url' => '', 'ids' => $left]);
		if ($left !== []) {
			return ['outcome' => 'remove-failed', 'error' => 'Tempo refused a removal.'];
		}

		return ['outcome' => 'removed'];
	}//end remove()

	/**
	 * Delete the subscriptions; one already gone counts as removed.
	 *
	 * @param array<string, mixed> $ids Event => subscription id.
	 *
	 * @return array<string, mixed> Event => id of those Tempo refused to remove.
	 */
	private function unsubscribe(array $ids): array {
		$left = [];
		foreach ($ids as $event => $id) {
			$path   = self::ENDPOINT.'/'.rawurlencode((string) $id);
			$answer = $this->writer->send(slug: TempoWorklogPager::SOURCE, request: ['endpoint' => $path, 'method' => 'DELETE']);
			if ($answer['error'] !== '' && $answer['status'] !== 404) {
				$left[$event] = $id;
			}
		}

		return $left;
	}//end remove()

	/**
	 * Where the url and the subscription ids are kept.
	 *
	 * @return KeptState The state under `jira_tempo_sync_tempo_webhooks`.
	 */
	private function kept(): KeptState {
		return new KeptState(appConfig: $this->appConfig, key: self::STATE_KEY);
	}//end kept()
}//end class
