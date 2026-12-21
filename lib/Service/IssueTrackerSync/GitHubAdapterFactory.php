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
use OCP\IConfig;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * With no repository in scope or another adapter it builds nothing; without a credential it logs
 * why. Otherwise it mints installation tokens from the brokered App credential and gives the
 * adapter a fresh request budget (REQ-ITS-002).
 *
 * @spec openspec/changes/archive/2026-12-20-issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-the-sync-authenticates-as-a-github-app-installation-within-a-request-budget-req-its-002
 */
final class GitHubAdapterFactory {
	/**
	 * The system configuration key (config.php, never an admin setting) that points the adapter at a
	 * mock of the GitHub API on this machine, for tests with recorded fixtures.
	 */
	public const API_BASE_OVERRIDE_KEY = 'integriq.github_api_base_override';

	/**
	 * The real API root.
	 */
	public const API_BASE = 'https://api.github.com';

	/**
	 * Constructor.
	 *
	 * @param GitHubAppCredentialReader $credentials The broker read of the App credential.
	 * @param LoggerInterface           $logger      The run log.
	 * @param IConfig|null              $config      The system configuration, read for the test-only API root override.
	 */
	public function __construct(
		private readonly GitHubAppCredentialReader $credentials,
		private readonly LoggerInterface $logger,
		private readonly ?IConfig $config=null,
	) {
	}//end __construct()

	/**
	 * The outbound target for this run: the adapter on the App connection with its configuration,
	 * or null when nothing may run (see adapterFor).
	 *
	 * @param IssueSyncConfig $config The configuration.
	 * @param ClientInterface $http   The HTTP client.
	 *
	 * @return OutboundTarget|null
	 *
	 * @spec openspec/changes/archive/2026-12-20-issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-the-sync-authenticates-as-a-github-app-installation-within-a-request-budget-req-its-002
	 */
	public function targetFor(IssueSyncConfig $config, ClientInterface $http): ?OutboundTarget {
		$adapter = $this->adapterFor(config: $config, http: $http);
		if ($adapter === null) {
			return null;
		}

		return new OutboundTarget(adapter: $adapter, config: $config);
	}//end targetFor()

	/**
	 * The GitHub adapter for this run, or null when nothing may run: no scope, another adapter, no
	 * credential, or a credential that is not a GitHub App installation.
	 *
	 * @param IssueSyncConfig $config The configuration.
	 * @param ClientInterface $http   The HTTP client.
	 *
	 * @return GitHubIssueAdapter|null
	 *
	 * @spec openspec/changes/archive/2026-12-20-issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-the-sync-authenticates-as-a-github-app-installation-within-a-request-budget-req-its-002
	 */
	public function adapterFor(IssueSyncConfig $config, ClientInterface $http): ?GitHubIssueAdapter {
		if ($config->repositories === [] || $config->adapter !== 'github') {
			return null;
		}

		$tokens = $this->tokensFor(config: $config, http: $http);
		if ($tokens === null) {
			return null;
		}

		return new GitHubIssueAdapter(client: $http, tokenProvider: $tokens, apiBase: $this->apiBase(), budget: new RequestBudget());
	}//end adapterFor()

	/**
	 * The API root: https://api.github.com, unless config.php names a mock on this machine.
	 *
	 * The override is honoured only for a loopback host (localhost, 127.0.0.1, ::1), so the App's
	 * installation token can never be sent to another machine through it; any other value is
	 * ignored with a warning. It is a system value, so only whoever edits config.php (or runs occ)
	 * can set it, never an admin in the web interface.
	 *
	 * @return string The API root without a trailing slash.
	 *
	 * @spec openspec/changes/archive/2026-12-20-case-publish-to-github/specs/issue-tracker-sync/spec.md#requirement-a-case-is-published-as-a-new-issue-req-its-010
	 */
	public function apiBase(): string {
		$override = trim((string) ($this->config?->getSystemValueString(self::API_BASE_OVERRIDE_KEY, '') ?? ''));
		if ($override === '') {
			return self::API_BASE;
		}

		if (self::isLoopbackRoot(url: $override) === true) {
			return rtrim($override, '/');
		}

		$this->logger->warning('Issue-tracker sync: '.self::API_BASE_OVERRIDE_KEY.' is not a loopback http(s) URL; it is ignored.');
		return self::API_BASE;
	}//end apiBase()

	/**
	 * Whether a URL is an http(s) root on this machine.
	 *
	 * @param string $url The configured URL.
	 *
	 * @return bool
	 */
	private static function isLoopbackRoot(string $url): bool {
		$parts  = parse_url($url);
		$scheme = strtolower((string) ($parts['scheme'] ?? ''));
		$host   = strtolower(trim((string) ($parts['host'] ?? ''), '[]'));

		return in_array($scheme, ['http', 'https'], true) === true
			&& in_array($host, ['localhost', '127.0.0.1', '::1'], true) === true
			&& isset($parts['user']) === false;
	}//end isLoopbackRoot()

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
			return $this->providerFor(credentialId: $config->credentialId, http: $http);
		} catch (Throwable $failure) {
			$this->logger->error('Issue-tracker sync: '.$failure->getMessage());
			return null;
		}
	}//end tokensFor()

	/**
	 * The installation-token provider for one brokered App credential.
	 *
	 * @param string          $credentialId The credential broker id.
	 * @param ClientInterface $http         The HTTP client.
	 *
	 * @return GitHubAppTokenProvider
	 */
	private function providerFor(string $credentialId, ClientInterface $http): GitHubAppTokenProvider {
		$credential = $this->credentials->read(credentialId: $credentialId);

		return new GitHubAppTokenProvider(http: $http, credential: $credential, apiBase: $this->apiBase());
	}//end providerFor()
}//end class
