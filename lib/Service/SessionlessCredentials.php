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

use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Throwable;

/**
 * The two credential uses OpenRegister serves without a user session, each run
 * inside its system-operation scope: checking a webhook delivery's signature
 * (the secret stays inside OpenRegister, only a boolean comes back) and
 * resolving an inject-only secret for a background job of integriq.
 *
 * An OpenRegister without these classes gets no fallback that reads the secret:
 * a delivery is then refused (logged once per delivery, never open) and a
 * resolve throws, so the caller keeps its own older path.
 *
 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-credentials-are-used-without-a-session-only-inside-openregisters-system-operation-req-jts-020
 */
final class SessionlessCredentials {
	/**
	 * OpenRegister's sessionless credential use.
	 */
	public const CREDENTIALS_CLASS = 'OCA\OpenRegister\Service\Credential\SystemOperationCredentials';

	/**
	 * OpenRegister's system-operation scope.
	 */
	public const CONTEXT_CLASS = 'OCA\OpenRegister\Kernel\Contracts\SystemOperationContextInterface';

	/**
	 * Constructor.
	 *
	 * @param ContainerInterface $container Resolves OpenRegister's services.
	 * @param LoggerInterface    $logger    Logs refusals, never a secret.
	 */
	public function __construct(
		private readonly ContainerInterface $container,
		private readonly LoggerInterface $logger,
	) {
	}//end __construct()

	/**
	 * Whether the installed OpenRegister offers sessionless credential use.
	 *
	 * @return bool
	 *
	 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-credentials-are-used-without-a-session-only-inside-openregisters-system-operation-req-jts-020
	 */
	public function available(): bool {
		return class_exists(self::CREDENTIALS_CLASS) === true && interface_exists(self::CONTEXT_CLASS) === true;
	}//end available()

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
			return $this->asSystem(operation: fn (): mixed => $this->container->get(self::CREDENTIALS_CLASS)->verifyWebhookSignature(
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
	 * @return string|null The secret, null for a proxy credential.
	 *
	 * @throws RuntimeException When OpenRegister cannot serve the resolve.
	 * @throws Throwable        OpenRegister's refusal.
	 *
	 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-credentials-are-used-without-a-session-only-inside-openregisters-system-operation-req-jts-020
	 */
	public function resolve(string $credentialId, string $purpose): string|null {
		if ($this->available() === false) {
			throw new RuntimeException('OpenRegister has no sessionless credential resolve.');
		}

		$secret = $this->asSystem(
			operation: fn (): mixed => $this->container->get(self::CREDENTIALS_CLASS)
				->resolveForSystemOperation($credentialId, BrokeredCallServiceInterface::APP_ID, $purpose)
		);
		if ($secret !== null && is_string($secret) === false) {
			throw new RuntimeException('OpenRegister answered the resolve with something other than a secret.');
		}

		return $secret;
	}//end resolve()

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
