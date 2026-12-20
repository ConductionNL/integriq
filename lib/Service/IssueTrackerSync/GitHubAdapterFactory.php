<?php

/**
 * Builds the GitHub adapter for the configured App credential, for polling and for write-back.
 *
 * @category Service
 * @package  OCA\Integriq\Service\IssueTrackerSync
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

use GuzzleHttp\ClientInterface;
use OCA\Integriq\Service\GitHubApp\GitHubAppCredentialReader;
use OCA\Integriq\Service\GitHubApp\GitHubAppTokenProvider;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * With no repository in scope or another adapter it builds nothing; without a credential it logs
 * why. Otherwise it mints installation tokens from the brokered App credential and gives the
 * adapter a fresh request budget (REQ-ITS-002).
 *
 * @spec openspec/changes/issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-the-sync-authenticates-as-a-github-app-installation-within-a-request-budget-req-its-002
 */
final class GitHubAdapterFactory {
	/**
	 * Constructor.
	 *
	 * @param GitHubAppCredentialReader $credentials The broker read of the App credential.
	 * @param LoggerInterface           $logger      The run log.
	 */
	public function __construct(
		private readonly GitHubAppCredentialReader $credentials,
		private readonly LoggerInterface $logger,
	) {
	}//end __construct()

	/**
	 * The GitHub adapter for this run, or null when nothing may run: no scope, another adapter, no
	 * credential, or a credential that is not a GitHub App installation.
	 *
	 * @param IssueSyncConfig $config The configuration.
	 * @param ClientInterface $http   The HTTP client.
	 *
	 * @return GitHubIssueAdapter|null
	 *
	 * @spec openspec/changes/issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-the-sync-authenticates-as-a-github-app-installation-within-a-request-budget-req-its-002
	 */
	public function adapterFor(IssueSyncConfig $config, ClientInterface $http): ?GitHubIssueAdapter {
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
			$this->logger->warning('Issue-tracker sync: no GitHub App credential is configured; nothing synced.');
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
