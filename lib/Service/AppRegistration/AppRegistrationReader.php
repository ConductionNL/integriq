<?php

/**
 * Reads a GitHub App connection from OpenRegister's credential broker.
 *
 * @category Service
 * @package  OCA\Integriq\Service\AppRegistration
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

namespace OCA\Integriq\Service\AppRegistration;

use OCA\Integriq\Service\BrokeredCallService;
use OCA\Integriq\Service\BrokeredCallServiceInterface;
use OCA\Integriq\Service\CredentialOwner;
use OCA\Integriq\Service\SessionPresence;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use RuntimeException;
use Throwable;

/**
 * A GitHub App connection is an inject-only broker secret holding a JSON object with `appId`,
 * `installationId`, `privateKeyPem` and, optionally, `webhookSecret`. Every consumer (the
 * issue-tracker sync first) names the connection by its credential id and never holds a token of
 * its own (REQ-GHA-001). The value is handed to the token provider and never
 * logged; an error names the problem, never the secret (REQ-ITS-002).
 *
 * @spec openspec/changes/archive/2026-12-20-issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-the-sync-authenticates-as-a-github-app-installation-within-a-request-budget-req-its-002
 * @spec openspec/changes/archive/2026-12-20-github-app-connection/specs/github-app-connection/spec.md#requirement-a-github-app-connection-is-one-shared-credential-req-gha-001
 */
final class AppRegistrationReader {
	/**
	 * The audit purpose of a sessionless read.
	 */
	public const PURPOSE = 'github-app';

	/**
	 * Why a read cannot go through OpenRegister's injection contract: OpenRegister does not offer it.
	 */
	public const NO_API = 'OpenRegister has no sessionless credential contract (CredentialBrokerInjectionInterface)';

	/**
	 * The credential's owner a sessionless read runs as.
	 *
	 * @var CredentialOwner
	 */
	private readonly CredentialOwner $owner;

	/**
	 * The log, for why a sessionless read fell back to the session path.
	 *
	 * @var LoggerInterface
	 */
	private readonly LoggerInterface $logger;

	/**
	 * Constructor.
	 *
	 * @param ContainerInterface          $container   The server container, to reach the optional broker.
	 * @param LoggerInterface|null        $logger      The log; none when absent.
	 * @param string                      $contract    OpenRegister's injection contract; another name only in tests, for an OpenRegister without it.
	 */
	public function __construct(
		private readonly ContainerInterface $container,
		?LoggerInterface $logger = null,
		private readonly string $contract = BrokeredCallService::INJECTION_CONTRACT,
	) {
		$this->logger = ($logger ?? new NullLogger());
		$this->owner  = new CredentialOwner(container: $container);
	}//end __construct()

	/**
	 * Read and decode the credential. Every background job (poll, write-back, case publish) reads the App
	 * through here. With no session it resolves through OpenRegister's broker injection contract as the
	 * credential's owner; with a session, or without that API, through the session path.
	 *
	 * @param string $credentialId The broker credential id.
	 *
	 * @return array{appId: string, installationId: string, privateKeyPem: string, webhookSecret?: string}
	 *
	 * @throws RuntimeException When the broker is missing, refuses, or the secret is not an App credential.
	 *
	 * @spec openspec/changes/archive/2026-12-20-issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-the-sync-authenticates-as-a-github-app-installation-within-a-request-budget-req-its-002
	 * @spec openspec/changes/github-app-manifest-flow/specs/github-app-connection/spec.md#requirement-background-jobs-and-the-webhook-use-the-app-credential-without-a-session-req-gha-008
	 */
	public function read(string $credentialId): array {
		try {
			$secret = $this->resolve(credentialId: $credentialId);
		} catch (Throwable $exception) {
			throw new RuntimeException(message: 'The GitHub App credential could not be read ('.$exception::class.').');
		}

		if (is_string($secret) === false) {
			throw new RuntimeException(message: 'The GitHub App credential is a host-locked proxy credential; use an inject-only credential.');
		}

		return self::decode(secret: $secret);
	}//end read()

	/**
	 * The stored secret: sessionless through OpenRegister when that applies, else as the session.
	 *
	 * @param string $credentialId The broker credential id.
	 *
	 * @return mixed The secret, or null for a proxy credential.
	 *
	 * @spec openspec/changes/github-app-manifest-flow/specs/github-app-connection/spec.md#requirement-background-jobs-and-the-webhook-use-the-app-credential-without-a-session-req-gha-008
	 */
	private function resolve(string $credentialId): mixed {
		$reason = $this->sessionlessUnavailableReason();
		if ($reason === null) {
			return $this->resolveAsOwner(credentialId: $credentialId);
		}

		if ($reason === self::NO_API) {
			$this->logger->warning(
				'[AppRegistrationReader] No session and '.$reason.'; reading through the session path, which the broker refuses for a personal credential.'
			);
		}

		$broker = $this->container->get(BrokeredCallService::BROKER_CLASS);

		return $broker->resolveInjectable($credentialId, BrokeredCallServiceInterface::APP_ID);
	}//end resolve()

	/**
	 * The secret OpenRegister's injection contract resolves, as the credential's owner.
	 *
	 * @param string $credentialId The broker credential id.
	 *
	 * @return string|null The secret, or null when the credential has no owner to act as.
	 *
	 * @throws RuntimeException When OpenRegister answers with something other than a secret.
	 */
	private function resolveAsOwner(string $credentialId): ?string {
		$actingUser = $this->ownerFor(credentialId: $credentialId);
		if ($actingUser === null) {
			$this->logger->warning('[AppRegistrationReader] background read not served, no credential owner', ['purpose' => self::PURPOSE]);
			return null;
		}

		$secret = $this->container->get($this->contract)
			->resolveInjectable($credentialId, BrokeredCallServiceInterface::APP_ID, $actingUser);
		if ($secret !== null && is_string($secret) === false) {
			throw new RuntimeException('OpenRegister answered the resolve with something other than a secret.');
		}

		return $secret;
	}//end resolveAsOwner()

	/**
	 * The owner a sessionless read runs as, or null for a blank credential or one without an owner.
	 *
	 * @param string $credentialId The broker credential id.
	 *
	 * @return string|null
	 */
	private function ownerFor(string $credentialId): ?string {
		if (trim($credentialId) === '') {
			return null;
		}

		return $this->owner->ownerOf(credentialId: $credentialId);
	}//end ownerFor()

	/**
	 * Why a read cannot go through OpenRegister's injection contract now, or null when it can.
	 *
	 * A session, or a session that cannot be read, sends the read down the session path.
	 *
	 * @return string|null {@see SessionPresence::REASON}, {@see self::NO_API} or null.
	 */
	private function sessionlessUnavailableReason(): ?string {
		if ((new SessionPresence())->presentIn(container: $this->container) === true) {
			return SessionPresence::REASON;
		}

		if (interface_exists($this->contract) === false) {
			return self::NO_API;
		}

		return null;
	}//end sessionlessUnavailableReason()

	/**
	 * Decode the stored JSON.
	 *
	 * @param string $secret The stored value.
	 *
	 * @return array{appId: string, installationId: string, privateKeyPem: string, webhookSecret?: string}
	 *
	 * @throws RuntimeException When a field is missing.
	 *
	 * @spec openspec/changes/archive/2026-12-20-issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-the-sync-authenticates-as-a-github-app-installation-within-a-request-budget-req-its-002
	 */
	public static function decode(string $secret): array {
		$decoded = json_decode($secret, true);
		if (is_array($decoded) === false) {
			throw new RuntimeException(message: 'The GitHub App credential must hold a JSON object with appId, installationId and privateKeyPem.');
		}

		$credential = [
			'appId' => self::field(decoded: $decoded, name: 'appId'),
			'installationId' => self::field(decoded: $decoded, name: 'installationId'),
			'privateKeyPem' => self::field(decoded: $decoded, name: 'privateKeyPem'),
		];
		if (is_string($decoded['webhookSecret'] ?? null) === true && $decoded['webhookSecret'] !== '') {
			$credential['webhookSecret'] = $decoded['webhookSecret'];
		}

		return $credential;
	}//end decode()

	/**
	 * One field of the credential, as a non-empty string; a numeric id is accepted as a number.
	 *
	 * @param array<mixed> $decoded The decoded credential.
	 * @param string       $name    The field.
	 *
	 * @return string
	 *
	 * @throws RuntimeException When the field is missing or empty.
	 */
	private static function field(array $decoded, string $name): string {
		$value = ($decoded[$name] ?? null);
		if (is_int($value) === true) {
			$value = (string) $value;
		}

		if (is_string($value) === false || $value === '') {
			throw new RuntimeException(message: 'The GitHub App credential has no '.$name.'.');
		}

		return $value;
	}//end field()
}//end class
