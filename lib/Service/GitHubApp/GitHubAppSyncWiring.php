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

use OCA\Integriq\Service\SessionlessCredentials;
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
 * webhook receiver, which verifies deliveries through the `github-issues-webhook` consumer. The
 * consumer names the App's broker credential (`credentialRef`); when OpenRegister verifies signatures
 * itself, the secret GitHub handed over in the conversion stays in the broker only. Without that
 * OpenRegister API the secret is also written into the consumer, so deliveries still verify.
 *
 * @spec openspec/changes/github-app-manifest-flow/specs/github-app-connection/spec.md#requirement-the-manifest-callbacks-are-integriq-routes-guarded-by-a-one-hour-nonce-req-gha-006
 */
final class GitHubAppSyncWiring {
	/**
	 * Whether OpenRegister verifies the signature from the broker credential.
	 *
	 * @var bool
	 */
	private readonly bool $brokerVerifies;

	/**
	 * Constructor.
	 *
	 * @param IConfig            $config         The config holding issue_tracker_sync.
	 * @param ContainerInterface $container      The server container, to reach the webhook consumer services.
	 * @param bool|null          $brokerVerifies Whether OpenRegister verifies signatures; detected when null.
	 *
	 * @SuppressWarnings(PHPMD.StaticAccess) SessionlessCredentials::offeredBy() is a pure class and method probe.
	 */
	public function __construct(
		private readonly IConfig $config,
		private readonly ContainerInterface $container,
		?bool $brokerVerifies = null,
	) {
		$this->brokerVerifies = ($brokerVerifies ?? SessionlessCredentials::offeredBy());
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
	 * Point the `github-issues-webhook` consumer at the App's broker credential, keeping its account.
	 *
	 * @param GitHubAppCredentialWrite $app The administrator (the consumer's account when it has none yet),
	 *                                      the credential id as target, and the connection JSON.
	 *
	 * @return bool Whether deliveries signed with the App's webhook secret now verify.
	 *
	 * @spec openspec/changes/github-app-manifest-flow/specs/github-app-connection/spec.md#requirement-the-manifest-callbacks-are-integriq-routes-guarded-by-a-one-hour-nonce-req-gha-006
	 * @spec openspec/changes/github-app-manifest-flow/specs/github-app-connection/spec.md#requirement-background-jobs-and-the-webhook-use-the-app-credential-without-a-session-req-gha-008
	 */
	public function wireWebhook(GitHubAppCredentialWrite $app): bool {
		if ((string) ($app->secret['webhookSecret'] ?? '') === '' || $app->target === '') {
			return false;
		}

		try {
			$services = $this->consumerServices();
			if ($services === null) {
				return false;
			}

			$this->saveConsumer(services: $services, app: $app);
		} catch (Throwable) {
			return false;
		}

		return true;
	}//end wireWebhook()

	/**
	 * Create or update the `github-issues-webhook` consumer for the App.
	 *
	 * @param array{0: WebhookProfilesInterface, 1: WebhookConnectionInterface, 2: DsoConnection} $services The consumer services.
	 * @param GitHubAppCredentialWrite                                                            $app      The App.
	 *
	 * @return void
	 */
	private function saveConsumer(array $services, GitHubAppCredentialWrite $app): void {
		[$profiles, $webhooks, $consumers] = $services;
		$consumer = $webhooks->findConsumer(profile: $profiles->forAuthorizationType(authorizationType: WebhookProfilesInterface::GITHUB_ISSUES));
		$data     = $this->consumerData(existing: ($consumer?->getObject() ?? []), app: $app);
		$consumers->saveConsumer(data: $data, uuid: $consumer?->getUuid());
	}//end saveConsumer()

	/**
	 * The webhook profiles, the consumer lookup and the consumer write, or null when one is missing.
	 *
	 * @return array{0: WebhookProfilesInterface, 1: WebhookConnectionInterface, 2: DsoConnection}|null
	 */
	private function consumerServices(): ?array {
		$profiles  = $this->container->get(WebhookProfiles::class);
		$webhooks  = $this->container->get(WebhookConnection::class);
		$consumers = $this->container->get(DsoConnection::class);
		$lookups   = ($profiles instanceof WebhookProfilesInterface && $webhooks instanceof WebhookConnectionInterface);
		if ($lookups === false || ($consumers instanceof DsoConnection) === false) {
			return null;
		}

		return [$profiles, $webhooks, $consumers];
	}//end consumerServices()

	/**
	 * The consumer with GitHub's scheme and the App's credential, keeping an account already chosen.
	 * The secret is written only when OpenRegister cannot verify from the broker.
	 *
	 * @param array<string, mixed>     $existing The stored consumer, or [].
	 * @param GitHubAppCredentialWrite $app      The administrator, the credential id and the connection JSON.
	 *
	 * @return array<string, mixed>
	 *
	 * @spec openspec/changes/github-app-manifest-flow/specs/github-app-connection/spec.md#requirement-the-manifest-callbacks-are-integriq-routes-guarded-by-a-one-hour-nonce-req-gha-006
	 * @spec openspec/changes/github-app-manifest-flow/specs/github-app-connection/spec.md#requirement-background-jobs-and-the-webhook-use-the-app-credential-without-a-session-req-gha-008
	 */
	public function consumerData(array $existing, #[SensitiveParameter] GitHubAppCredentialWrite $app): array {
		$data = $existing + [
			'name'        => 'GitHub issues webhook',
			'description' => 'Signed deliveries of the GitHub App. Every delivery is stored as the account in userId.',
		];

		$data['authorizationType']          = WebhookProfilesInterface::GITHUB_ISSUES;
		$data['authorizationConfiguration'] = [
			'scheme'           => 'github',
			'credentialRef'    => $app->target,
			'header'           => 'X-Hub-Signature-256',
			'toleranceSeconds' => WebhookSignatureServiceInterface::DEFAULT_TOLERANCE_SECONDS,
		];
		if ($this->brokerVerifies === false) {
			$data['authorizationConfiguration']['secret'] = (string) $app->secret['webhookSecret'];
		}

		if (trim((string) ($data['userId'] ?? '')) === '') {
			$data['userId'] = $app->userId;
		}

		return $data;
	}//end consumerData()
}//end class
