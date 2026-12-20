<?php

/**
 * Points the issue sync and the GitHub webhook receiver at a newly connected App.
 *
 * @category Service
 * @package  OCA\Integriq\Service\GitHubApp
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

namespace OCA\Integriq\Service\GitHubApp;

use OCA\Integriq\Service\Dso\DsoConnection;
use OCA\Integriq\Service\Intake\WebhookConnection;
use OCA\Integriq\Service\Intake\WebhookConnectionInterface;
use OCA\Integriq\Service\Intake\WebhookProfiles;
use OCA\Integriq\Service\Intake\WebhookProfilesInterface;
use OCA\Integriq\Service\IssueTrackerSync\IssueSyncConfig;
use OCA\Integriq\Service\WebhookSignatureServiceInterface;
use OCP\IConfig;
use Psr\Container\ContainerInterface;
use SensitiveParameter;
use Throwable;

/**
 * After the one-click flow stores an App, two places still have to know about it: the issue sync
 * (issue_tracker_sync.credentialId, set only when empty so a hand-picked credential stays) and the
 * webhook receiver, which verifies deliveries against the `github-issues-webhook` consumer's secret.
 * GitHub hands the webhook secret over once, in the conversion; it is written into that consumer here
 * so deliveries verify. When OpenRegister verifies webhook signatures itself (lane
 * or-sessionless-inject-resolve), the consumer write is replaced by the broker seam in WebhookConnection.
 *
 * @spec openspec/changes/github-app-manifest-flow/specs/github-app-connection/spec.md#requirement-the-manifest-callbacks-are-integriq-routes-guarded-by-a-one-hour-nonce-req-gha-006
 */
final class GitHubAppSyncWiring {
	/**
	 * Constructor.
	 *
	 * @param IConfig            $config    The config holding issue_tracker_sync.
	 * @param ContainerInterface $container The server container, to reach the webhook consumer services.
	 */
	public function __construct(
		private readonly IConfig $config,
		private readonly ContainerInterface $container,
	) {
	}//end __construct()

	/**
	 * Point the issue sync at the credential when it names none yet.
	 *
	 * @param string $credentialId The App's broker credential.
	 *
	 * @return bool Whether the sync now uses this credential.
	 *
	 * @spec openspec/changes/github-app-manifest-flow/specs/github-app-connection/spec.md#requirement-the-manifest-callbacks-are-integriq-routes-guarded-by-a-one-hour-nonce-req-gha-006
	 */
	public function wireSync(string $credentialId): bool {
		$sync = json_decode((string) $this->config->getAppValue('integriq', IssueSyncConfig::APP_CONFIG_KEY, ''), true);
		if (is_array($sync) === false) {
			$sync = [];
		}

		$current = trim((string) ($sync['credentialId'] ?? ''));
		if ($current !== '') {
			return $current === $credentialId;
		}

		$sync['credentialId'] = $credentialId;
		$this->config->setAppValue('integriq', IssueSyncConfig::APP_CONFIG_KEY, json_encode($sync, (JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)));

		return true;
	}//end wireSync()

	/**
	 * Write GitHub's webhook secret into the `github-issues-webhook` consumer, keeping its account.
	 *
	 * @param string $userId The administrator, the consumer's account when it has none yet.
	 * @param string $secret The webhook secret GitHub generated for the App ('' when it made none).
	 *
	 * @return bool Whether deliveries signed with the secret now verify.
	 *
	 * @spec openspec/changes/github-app-manifest-flow/specs/github-app-connection/spec.md#requirement-the-manifest-callbacks-are-integriq-routes-guarded-by-a-one-hour-nonce-req-gha-006
	 */
	public function wireWebhook(string $userId, #[SensitiveParameter] string $secret): bool {
		if ($secret === '') {
			return false;
		}

		try {
			$profiles  = $this->container->get(WebhookProfiles::class);
			$webhooks  = $this->container->get(WebhookConnection::class);
			$consumers = $this->container->get(DsoConnection::class);
			$lookups   = ($profiles instanceof WebhookProfilesInterface && $webhooks instanceof WebhookConnectionInterface);
			$usable    = ($lookups === true && $consumers instanceof DsoConnection);
			if ($usable === false) {
				return false;
			}

			$profile  = $profiles->forAuthorizationType(authorizationType: WebhookProfilesInterface::GITHUB_ISSUES);
			$consumer = $webhooks->findConsumer(profile: $profile);
			$data     = self::consumerData(existing: ($consumer?->getObject() ?? []), userId: $userId, secret: $secret);
			$consumers->saveConsumer(data: $data, uuid: $consumer?->getUuid());
		} catch (Throwable) {
			return false;
		}

		return true;
	}//end wireWebhook()

	/**
	 * The consumer with GitHub's scheme and the App's secret, keeping an account already chosen.
	 *
	 * @param array<string, mixed> $existing The stored consumer, or [].
	 * @param string               $userId   The administrator.
	 * @param string               $secret   The webhook secret.
	 *
	 * @return array<string, mixed>
	 *
	 * @spec openspec/changes/github-app-manifest-flow/specs/github-app-connection/spec.md#requirement-the-manifest-callbacks-are-integriq-routes-guarded-by-a-one-hour-nonce-req-gha-006
	 */
	public static function consumerData(array $existing, string $userId, #[SensitiveParameter] string $secret): array {
		$data = $existing + [
			'name'        => 'GitHub issues webhook',
			'description' => 'Signed deliveries of the GitHub App. Every delivery is stored as the account in userId.',
		];

		$data['authorizationType']          = WebhookProfilesInterface::GITHUB_ISSUES;
		$data['authorizationConfiguration'] = [
			'scheme'           => 'github',
			'secret'           => $secret,
			'header'           => 'X-Hub-Signature-256',
			'toleranceSeconds' => WebhookSignatureServiceInterface::DEFAULT_TOLERANCE_SECONDS,
		];
		if (trim((string) ($data['userId'] ?? '')) === '') {
			$data['userId'] = $userId;
		}

		return $data;
	}//end consumerData()
}//end class
