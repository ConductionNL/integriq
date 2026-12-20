<?php

/**
 * Sessionless use of a broker credential through OpenRegister's system-operation API.
 *
 * @category Service
 * @package  OCA\Integriq\Service\Credential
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

namespace OCA\Integriq\Service\Credential;

use OCA\Integriq\Service\BrokeredCallServiceInterface;
use OCP\IUserSession;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use ReflectionMethod;
use RuntimeException;
use SensitiveParameter;
use Throwable;

/**
 * A background job and a public webhook receiver run with no user session, so the broker's
 * session path refuses a personal credential. OpenRegister answers both inside a system
 * operation, acting as the credential's owner or organisation: a background resolve of an
 * inject-only secret, and a webhook signature check whose secret never leaves OpenRegister.
 * OpenRegister's `SystemOperationCredentials` (openregister#16509) is used, as is the
 * value-object variant `SystemCredentialAccess`; without either, callers keep the session path.
 *
 * @spec openspec/changes/github-app-manifest-flow/specs/github-app-connection/spec.md#requirement-background-jobs-and-the-webhook-use-the-app-credential-without-a-session-req-gha-008
 */
class SessionlessCredentials {
	/**
	 * The value-object variant of OpenRegister's sessionless credential entry point.
	 */
	public const ACCESS_CLASS = 'OCA\OpenRegister\Service\Credential\SystemCredentialAccess';

	/**
	 * The credential-and-app value the entry point takes.
	 */
	public const USE_CLASS = 'OCA\OpenRegister\Service\Credential\SystemCredentialUse';

	/**
	 * The delivery value the webhook check takes.
	 */
	public const DELIVERY_CLASS = 'OCA\OpenRegister\Service\Credential\WebhookDelivery';

	/**
	 * OpenRegister's sessionless credential entry point, with plain string arguments.
	 */
	public const LEGACY_CLASS = 'OCA\OpenRegister\Service\Credential\SystemOperationCredentials';

	/**
	 * OpenRegister's injected system-operation scope.
	 */
	public const CONTEXT_INTERFACE = 'OCA\OpenRegister\Kernel\Contracts\SystemOperationContextInterface';

	/**
	 * OpenRegister's static system-operation scope (before the injected contract).
	 */
	public const CONTEXT_CLASS = 'OCA\OpenRegister\Service\SystemOperationContext';

	/**
	 * Why the API is missing, for the log.
	 */
	public const NO_API = 'OpenRegister has no sessionless credential API (openregister#16509)';

	/**
	 * The log.
	 *
	 * @var LoggerInterface
	 */
	private readonly LoggerInterface $logger;

	/**
	 * Constructor.
	 *
	 * @param ContainerInterface   $container The server container, to reach the optional OpenRegister classes.
	 * @param LoggerInterface|null $logger    The log; none when absent.
	 */
	public function __construct(
		private readonly ContainerInterface $container,
		?LoggerInterface $logger = null,
	) {
		$this->logger = ($logger ?? new NullLogger());
	}//end __construct()

	/**
	 * Whether this OpenRegister offers the sessionless credential API at all.
	 *
	 * @return bool
	 *
	 * @spec openspec/changes/github-app-manifest-flow/specs/github-app-connection/spec.md#requirement-background-jobs-and-the-webhook-use-the-app-credential-without-a-session-req-gha-008
	 */
	public function apiPresent(): bool {
		return class_exists(self::ACCESS_CLASS) === true || class_exists(self::LEGACY_CLASS) === true;
	}//end apiPresent()

	/**
	 * Why the sessionless path does not apply now, or null when it does.
	 *
	 * @return string|null
	 *
	 * @spec openspec/changes/github-app-manifest-flow/specs/github-app-connection/spec.md#requirement-background-jobs-and-the-webhook-use-the-app-credential-without-a-session-req-gha-008
	 */
	public function unavailableReason(): ?string {
		if ($this->sessionPresent() === true) {
			return 'a user session is present';
		}

		if ($this->apiPresent() === false) {
			return self::NO_API;
		}

		return null;
	}//end unavailableReason()

	/**
	 * Resolve an inject-only secret with no session, as the credential's owner or organisation.
	 *
	 * @param string $credentialId The credential id from integriq's own configuration.
	 * @param string $purpose      A short audit label, such as `github-app`.
	 *
	 * @return string|null The secret, or null for a proxy credential.
	 *
	 * @throws RuntimeException When the path does not apply or OpenRegister refuses (the reason, never a secret).
	 *
	 * @spec openspec/changes/github-app-manifest-flow/specs/github-app-connection/spec.md#requirement-background-jobs-and-the-webhook-use-the-app-credential-without-a-session-req-gha-008
	 */
	public function resolve(string $credentialId, string $purpose): ?string {
		$this->requireAvailable();
		try {
			return $this->inSystemOperation(
				operation: fn (): ?string => $this->resolveWith(access: $this->access(), use: [$credentialId, $purpose])
			);
		} catch (Throwable $exception) {
			throw new RuntimeException(message: 'OpenRegister refused the sessionless resolve ('.$exception::class.').');
		}
	}//end resolve()

	/**
	 * Whether a GitHub delivery is signed with the secret held under the credential.
	 * False on a bad signature and on every refusal; the reason is logged, the secret never.
	 *
	 * @param string                                   $credentialId The credential bound to the receiving connection.
	 * @param array{payload: string, signature: string} $delivery     The raw body and the X-Hub-Signature-256 value.
	 *
	 * @return bool
	 *
	 * @spec openspec/changes/github-app-manifest-flow/specs/github-app-connection/spec.md#requirement-background-jobs-and-the-webhook-use-the-app-credential-without-a-session-req-gha-008
	 */
	public function verifyGitHub(string $credentialId, array $delivery): bool {
		try {
			$this->requireAvailable();
			$verified = $this->inSystemOperation(
				operation: fn (): bool => $this->verifyWith(access: $this->access(), credentialId: $credentialId, delivery: $delivery)
			);
		} catch (Throwable $exception) {
			$this->logger->warning('[SessionlessCredentials] GitHub signature not verified: '.$exception->getMessage());
			return false;
		}

		return ($verified === true);
	}//end verifyGitHub()

	/**
	 * Fail with the reason when the sessionless path does not apply.
	 *
	 * @return void
	 *
	 * @throws RuntimeException With the reason.
	 */
	private function requireAvailable(): void {
		$reason = $this->unavailableReason();
		if ($reason !== null) {
			throw new RuntimeException(message: 'The sessionless credential path does not apply: '.$reason.'.');
		}
	}//end requireAvailable()

	/**
	 * Whether a user is signed in; anything that is not a session reads as one, which keeps the session path.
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
	 * OpenRegister's entry point: the value-object variant when present, else SystemOperationCredentials.
	 *
	 * @return object
	 *
	 * @throws RuntimeException When the container answers no object.
	 */
	private function access(): object {
		$class = self::LEGACY_CLASS;
		if (class_exists(self::ACCESS_CLASS) === true) {
			$class = self::ACCESS_CLASS;
		}

		$access = $this->container->get($class);
		if (is_object($access) === false) {
			throw new RuntimeException(message: self::NO_API);
		}

		return $access;
	}//end access()

	/**
	 * Run an operation inside OpenRegister's system-operation scope.
	 *
	 * @param callable $operation The one call to make.
	 *
	 * @return mixed What the operation returns.
	 *
	 * @throws RuntimeException When OpenRegister has no system-operation scope.
	 */
	private function inSystemOperation(callable $operation): mixed {
		$context = $this->injectedContext();
		if ($context !== null) {
			return $context->run($operation);
		}

		if (class_exists(self::CONTEXT_CLASS) === true && (new ReflectionMethod(self::CONTEXT_CLASS, 'run'))->isStatic() === true) {
			return call_user_func([self::CONTEXT_CLASS, 'run'], $operation);
		}

		throw new RuntimeException(message: 'OpenRegister has no system operation scope.');
	}//end inSystemOperation()

	/**
	 * OpenRegister's injected system-operation scope, or null when this OpenRegister has none.
	 *
	 * @return object|null
	 */
	private function injectedContext(): ?object {
		if (interface_exists(self::CONTEXT_INTERFACE) === false) {
			return null;
		}

		$context = $this->container->get(self::CONTEXT_INTERFACE);
		if (is_object($context) === true && method_exists($context, 'run') === true) {
			return $context;
		}

		return null;
	}//end injectedContext()

	/**
	 * The background resolve on either shape of the entry point.
	 *
	 * @param object                      $access The entry point.
	 * @param array{0: string, 1: string} $use    The credential id and the audit purpose.
	 *
	 * @return string|null
	 */
	private function resolveWith(object $access, array $use): ?string {
		$secret = null;
		if (method_exists($access, 'resolveForBackgroundJob') === true) {
			$secret = $access->resolveForBackgroundJob(use: $this->useOf(credentialId: $use[0]));
		}

		if (method_exists($access, 'resolveForBackgroundJob') === false) {
			$secret = $access->resolveForSystemOperation($use[0], BrokeredCallServiceInterface::APP_ID, $use[1]);
		}

		if (is_string($secret) === true) {
			return $secret;
		}

		return null;
	}//end resolveWith()

	/**
	 * The GitHub signature check on either shape of the entry point.
	 *
	 * @param object                                    $access       The entry point.
	 * @param string                                    $credentialId The credential.
	 * @param array{payload: string, signature: string} $delivery     The raw body and the signature header.
	 *
	 * @return bool
	 */
	private function verifyWith(object $access, string $credentialId, #[SensitiveParameter] array $delivery): bool {
		$headers = ['X-Hub-Signature-256' => $delivery['signature']];
		if (method_exists($access, 'resolveForBackgroundJob') === true) {
			$class = self::DELIVERY_CLASS;
			$value = (new $class(scheme: constant($class.'::SCHEME_GITHUB'), payload: $delivery['payload']))->withHeaders($headers);

			return $access->verifyWebhookSignature(use: $this->useOf(credentialId: $credentialId), delivery: $value) === true;
		}

		return $access->verifyWebhookSignature($credentialId, BrokeredCallServiceInterface::APP_ID, 'github', $delivery['payload'], $headers) === true;
	}//end verifyWith()

	/**
	 * OpenRegister's credential-and-app value for integriq.
	 *
	 * @param string $credentialId The credential.
	 *
	 * @return object
	 */
	private function useOf(string $credentialId): object {
		$class = self::USE_CLASS;

		return new $class(credentialId: $credentialId, appId: BrokeredCallServiceInterface::APP_ID);
	}//end useOf()
}//end class
