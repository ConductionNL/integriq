<?php

/**
 * One polling run of the issue-tracker sync, from configuration to report.
 *
 * @category Service
 * @package  OCA\Integriq\Service\\IssueTrackerSync
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * @link https://www.integriq.nl
 */

declare(strict_types=1);

namespace OCA\Integriq\Service\IssueTrackerSync;

use GuzzleHttp\Client;
use GuzzleHttp\ClientInterface;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Reads the configuration; with no repository in scope it does nothing, and without a credential
 * it logs why and stops. Otherwise it mints installation tokens from the brokered App credential,
 * builds the GitHub adapter with a fresh request budget and polls every repository (REQ-ITS-004).
 *
 * @spec openspec/changes/issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-polling-backfills-and-catches-missed-events-req-its-004
 */
final class IssuePollRunner {
	/**
	 * Constructor.
	 *
	 * @param IssueSyncSettings          $settings    The stored configuration.
	 * @param GitHubAppCredentialReader  $credentials The broker read of the App credential.
	 * @param IssuePoller                $poller      The poller.
	 * @param LoggerInterface            $logger      The run log.
	 */
	public function __construct(
		private readonly IssueSyncSettings $settings,
		private readonly GitHubAppCredentialReader $credentials,
		private readonly IssuePoller $poller,
		private readonly LoggerInterface $logger,
	) {
	}//end __construct()

	/**
	 * Run one poll.
	 *
	 * @param ClientInterface|null $http The HTTP client; null for a new Guzzle client.
	 *
	 * @return array<string, array<string, mixed>> Per repository, as IssuePoller::pollAll reports; empty when nothing ran.
	 *
	 * @spec openspec/changes/issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-polling-backfills-and-catches-missed-events-req-its-004
	 */
	public function run(?ClientInterface $http=null): array {
		$config  = $this->settings->current();
		$adapter = $this->adapterFor(config: $config, http: ($http ?? new Client(['timeout' => 30])));
		if ($adapter === null) {
			return [];
		}

		return $this->poller->pollAll(adapter: $adapter, config: $config);
	}//end run()

	/**
	 * The GitHub adapter for this run, or null when nothing may run: no scope, another adapter, no
	 * credential, or a credential that is not a GitHub App installation.
	 *
	 * @param IssueSyncConfig $config The configuration.
	 * @param ClientInterface $http   The HTTP client.
	 *
	 * @return GitHubIssueAdapter|null
	 */
	private function adapterFor(IssueSyncConfig $config, ClientInterface $http): ?GitHubIssueAdapter {
		if ($config->repositories === [] || $config->adapter !== 'github') {
			return null;
		}

		$tokens = $this->tokensFor(config: $config, http: $http);
		if ($tokens === null) {
			return null;
		}

		return new GitHubIssueAdapter(client: $http, tokenProvider: $tokens, budget: new RequestBudget());
	}//end adapterFor()

	/**
	 * The installation-token provider from the brokered App credential, or null (logged) without one.
	 *
	 * @param IssueSyncConfig $config The configuration.
	 * @param ClientInterface $http   The HTTP client.
	 *
	 * @return GitHubAppTokenProvider|null
	 */
	private function tokensFor(IssueSyncConfig $config, ClientInterface $http): ?GitHubAppTokenProvider {
		if ($config->credentialId === null) {
			$this->logger->warning('Issue-tracker sync: no GitHub App credential is configured; polling skipped.');
			return null;
		}

		try {
			return new GitHubAppTokenProvider(http: $http, credential: $this->credentials->read(credentialId: $config->credentialId));
		} catch (Throwable $failure) {
			$this->logger->error('Issue-tracker sync: '.$failure->getMessage());
			return null;
		}
	}//end tokensFor()
}//end class
