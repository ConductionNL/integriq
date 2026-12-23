<?php

/**
 * Uses a brokered credential without a user session, inside OpenRegister's system operation.
 *
 * @category Service
 * @package  OCA\Integriq\Service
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

namespace OCA\Integriq\Service;

use OCP\IUserSession;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use RuntimeException;
use SensitiveParameter;
use Throwable;

/**
 * The two credential uses OpenRegister serves without a user session, each run
 * inside its system-operation scope: checking a webhook delivery's signature
 * (the secret stays inside OpenRegister, only a boolean comes back) and
 * resolving an inject-only secret for a background job of integriq.
 *
 * An OpenRegister without these classes or methods (removed in 2.2.0-beta.6) gets
 * no fallback that reads the secret: a delivery is then refused (logged once per
 * delivery, never open) and a resolve answers null (logged), so the caller keeps
 * its own older path. Neither ever calls a method that is not there.
 *
 * The GitHub App connection uses the same two calls: its background jobs (poll,
 * write-back, case publish) resolve the App credential as its owner, and the
 * GitHub issues receiver checks X-Hub-Signature-256 against the App's broker
 * credential, so GitHub's webhook secret never leaves the broker.
 *
 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-credentials-are-used-without-a-session-only-inside-openregisters-system-operation-req-jts-020
 */
class SessionlessCredentials {
	/**
	 * OpenRegister's sessionless credential use.
	 */
	public const CREDENTIALS_CLASS = 'OCA\OpenRegister\Service\Credential\SystemOperationCredentials';

	/**
	 * OpenRegister's system-operation scope.
	 */
	public const CONTEXT_CLASS = 'OCA\OpenRegister\Kernel\Contracts\SystemOperationContextInterface';

	/**
	 * Why the sessionless path does not apply on this OpenRegister, for the log.
	 */
	public const NO_API = 'OpenRegister has no sessionless credential API (openregister#16509)';

	/**
	 * The two methods the sessionless path calls on {@see CREDENTIALS_CLASS}.
	 */
	public const METHODS = ['verifyWebhookSignature', 'resolveForSystemOperation'];

	/**
	 * Why the sessionless path does not apply while a user is signed in.
	 */
	public const SESSION = 'a user session is present';

	/**
	 * Constructor.
	 *
	 * @param ContainerInterface $container        Resolves OpenRegister's services.
	 * @param LoggerInterface    $logger           Logs refusals, never a secret.
	 * @param string             $credentialsClass The class that serves the sessionless uses.
	 */
	public function __construct(
		private readonly ContainerInterface $container,
		private readonly LoggerInterface $logger,
		private readonly string $credentialsClass = self::CREDENTIALS_CLASS,
	) {
	}//end __construct()

	/**
	 * Whether a class serves both sessionless uses and OpenRegister's system-operation scope exists.
	 *
	 * @param string $credentialsClass The class that would serve them.
	 *
	 * @return bool
	 *
	 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-credentials-are-used-without-a-session-only-inside-openregisters-system-operation-req-jts-020
	 */
	public static function offeredBy(string $credentialsClass = self::CREDENTIALS_CLASS): bool {
		if (class_exists($credentialsClass) === false || interface_exists(self::CONTEXT_CLASS) === false) {
			return false;
		}

		foreach (self::METHODS as $method) {
			if (method_exists($credentialsClass, $method) === false) {
				return false;
			}
		}

		return true;
	}//end offeredBy()

	/**
	 * Whether the installed OpenRegister offers sessionless credential use.
	 *
	 * @return bool
	 *
	 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-credentials-are-used-without-a-session-only-inside-openregisters-system-operation-req-jts-020
	 */
	public function available(): bool {
		return self::offeredBy(credentialsClass: $this->credentialsClass);
	}//end available()

	/**
	 * Why the sessionless path does not apply now, or null when it does. A signed-in user keeps
	 * the broker's session path; an OpenRegister without the API keeps the caller's older path.
	 *
	 * @return string|null
	 *
	 * @spec openspec/changes/github-app-manifest-flow/specs/github-app-connection/spec.md#requirement-background-jobs-and-the-webhook-use-the-app-credential-without-a-session-req-gha-008
	 */
	public function unavailableReason(): ?string {
		if ($this->sessionPresent() === true) {
			return self::SESSION;
		}

		if ($this->available() === false) {
			return self::NO_API;
		}

		return null;
	}//end unavailableReason()

	/**
	 * Whether a GitHub delivery is signed (X-Hub-Signature-256) with the secret held under the credential.
	 * False on a bad signature and on every refusal; the reason is logged, the secret never.
	 *
	 * @param string                                   $credentialId The credential bound to the receiving connection.
	 * @param array{payload: string, signature: string} $delivery     The raw body and the X-Hub-Signature-256 value.
	 *
	 * @return bool
	 *
	 * @spec openspec/changes/github-app-manifest-flow/specs/github-app-connection/spec.md#requirement-background-jobs-and-the-webhook-use-the-app-credential-without-a-session-req-gha-008
	 */
	public function verifyGitHub(string $credentialId, #[SensitiveParameter] array $delivery): bool {
		$reason = $this->unavailableReason();
		if ($reason !== null) {
			$this->logger->warning('integriq.webhook: GitHub signature not verified, '.$reason);
			return false;
		}

		$headers = ['X-Hub-Signature-256' => $delivery['signature']];

		return $this->verifyWebhook(credentialId: $credentialId, delivery: ['scheme' => 'github', 'body' => $delivery['payload'], 'headers' => $headers]);
	}//end verifyGitHub()

	/**
	 * Whether a webhook delivery is signed with the secret of the given credential.
	 *
	 * @param string                                                             $credentialId The webhook's credential, from settings.
	 * @param array{scheme: string, body: string, headers: array<string, string>} $delivery     Scheme, raw body, signature headers.
	 *
	 * @return bool False on a bad signature and on every refusal.
	 *
	 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-credentials-are-used-without-a-session-only-inside-openregisters-system-operation-req-jts-020
	 */
	public function verifyWebhook(string $credentialId, array $delivery): bool {
		if (trim($credentialId) === '' || $this->available() === false) {
			$this->logger->warning('integriq.webhook: delivery refused, no credential set or OpenRegister cannot check it', ['scheme' => $delivery['scheme']]);
			return false;
		}

		try {
			return $this->asSystem(operation: fn (): mixed => $this->container->get($this->credentialsClass)->verifyWebhookSignature(
				$credentialId, BrokeredCallServiceInterface::APP_ID, $delivery['scheme'], $delivery['body'], $delivery['headers']
			)) === true;
		} catch (Throwable $exception) {
			$this->logger->warning('integriq.webhook: signature check failed', ['scheme' => $delivery['scheme'], 'error' => $exception::class]);
			return false;
		}
	}//end verifyWebhook()

	/**
	 * Resolve an inject-only secret for a background job.
	 *
	 * @param string $credentialId The credential.
	 * @param string $purpose      A short audit label.
	 *
	 * @return string|null The secret; null for a proxy credential, and null (logged) when OpenRegister has no sessionless resolve.
	 *
	 * @throws RuntimeException When OpenRegister answers with something other than a secret.
	 * @throws Throwable        OpenRegister's refusal.
	 *
	 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-credentials-are-used-without-a-session-only-inside-openregisters-system-operation-req-jts-020
	 */
	public function resolve(string $credentialId, string $purpose): string|null {
		if ($this->available() === false) {
			$this->logger->warning('integriq.credentials: background resolve not served, '.self::NO_API, ['purpose' => $purpose]);
			return null;
		}

		$secret = $this->asSystem(
			operation: fn (): mixed => $this->container->get($this->credentialsClass)
				->resolveForSystemOperation($credentialId, BrokeredCallServiceInterface::APP_ID, $purpose)
		);
		if ($secret !== null && is_string($secret) === false) {
			throw new RuntimeException('OpenRegister answered the resolve with something other than a secret.');
		}

		return $secret;
	}//end resolve()

	/**
	 * Whether a user is signed in; a container that cannot answer reads as one, which keeps the session path.
	 *
	 * @return bool
	 */
	private function sessionPresent(): bool {
		try {
			$session = $this->container->get(IUserSession::class);
		} catch (Throwable) {
			return true;
		}

		return ($session instanceof IUserSession) === false || $session->getUser() !== null;
	}//end sessionPresent()

	/**
	 * Run one call inside OpenRegister's system-operation scope.
	 *
	 * @param callable $operation The call.
	 *
	 * @return mixed What the call returns.
	 */
	private function asSystem(callable $operation): mixed {
		return $this->container->get(self::CONTEXT_CLASS)->run($operation);
	}//end asSystem()
}//end class
