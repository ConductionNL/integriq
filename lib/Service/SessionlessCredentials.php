<?php

/**
 * Uses a brokered credential without a user session, through OpenRegister's public broker contracts.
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

use OCA\OpenRegister\Kernel\Contracts\Integrations\HmacCheck;
use OCA\OpenRegister\Kernel\Contracts\Integrations\HmacScheme;
use OCA\OpenRegister\Kernel\Contracts\Integrations\HmacSignature;
use OCP\IUserSession;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use RuntimeException;
use SensitiveParameter;
use Throwable;

/**
 * The two credential uses OpenRegister serves without a user session: checking a
 * webhook delivery's signature (the secret stays inside OpenRegister, only a boolean
 * comes back, {@see HMAC_CONTRACT}) and resolving an inject-only secret for a
 * background job of integriq ({@see INJECTION_CONTRACT}). Both act as the
 * credential's owner ({@see CredentialOwner}), so the broker's owner, allowedApps
 * and inject-only guards decide.
 *
 * Feature detection is by contract: an OpenRegister without them gets no fallback
 * that reads the secret. A delivery is then refused (logged, never open) and a
 * resolve answers null (logged), so the caller keeps its own older path.
 *
 * The GitHub App connection uses the same two calls: its background jobs (poll,
 * write-back, case publish) resolve the App credential as its owner, and the
 * GitHub issues receiver checks X-Hub-Signature-256 against the App's broker
 * credential, so GitHub's webhook secret never leaves the broker.
 *
 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-credentials-are-used-without-a-session-only-inside-openregisters-system-operation-req-jts-020
 * @spec openspec/changes/sessionless-credentials-broker-contracts/specs/jira-tempo-sync/spec.md#requirement-sessionless-credential-use-goes-through-openregisters-public-broker-contracts
 */
class SessionlessCredentials {
	/**
	 * OpenRegister's contract for checking an inbound HMAC inside the broker.
	 */
	public const HMAC_CONTRACT = 'OCA\OpenRegister\Kernel\Contracts\Integrations\CredentialBrokerHmacInterface';

	/**
	 * OpenRegister's contract for resolving an inject-only secret.
	 */
	public const INJECTION_CONTRACT = 'OCA\OpenRegister\Kernel\Contracts\Integrations\CredentialBrokerInjectionInterface';

	/**
	 * Both contracts, by role; tests swap in absent names.
	 */
	public const CONTRACTS = ['hmac' => self::HMAC_CONTRACT, 'injection' => self::INJECTION_CONTRACT];

	/**
	 * Why the sessionless path does not apply on this OpenRegister, for the log.
	 */
	public const NO_API = 'OpenRegister has no sessionless credential contract (CredentialBrokerHmacInterface, CredentialBrokerInjectionInterface)';

	/**
	 * Why the sessionless path does not apply while a user is signed in.
	 */
	public const SESSION = 'a user session is present';

	/**
	 * Reads the credential owner the uses act as.
	 *
	 * @var CredentialOwner
	 */
	private readonly CredentialOwner $owner;

	/**
	 * Constructor.
	 *
	 * @param ContainerInterface    $container Resolves OpenRegister's services.
	 * @param LoggerInterface       $logger    Logs refusals, never a secret.
	 * @param array<string, string> $contracts The contract names by role, {@see CONTRACTS}.
	 * @param CredentialOwner|null  $owner     Reads the acting owner; built from the container when absent.
	 */
	public function __construct(
		private readonly ContainerInterface $container,
		private readonly LoggerInterface $logger,
		private readonly array $contracts = self::CONTRACTS,
		?CredentialOwner $owner = null,
	) {
		$this->owner = ($owner ?? new CredentialOwner(container: $container));
	}//end __construct()

	/**
	 * Whether OpenRegister offers a contract; by default the HMAC check the webhook receivers need.
	 *
	 * @param string $contract The contract interface name.
	 *
	 * @return bool
	 *
	 * @spec openspec/changes/sessionless-credentials-broker-contracts/specs/jira-tempo-sync/spec.md#requirement-sessionless-credential-use-goes-through-openregisters-public-broker-contracts
	 */
	public static function offeredBy(string $contract = self::HMAC_CONTRACT): bool {
		return interface_exists($contract) === true;
	}//end offeredBy()

	/**
	 * Whether the installed OpenRegister offers both sessionless uses.
	 *
	 * @return bool
	 *
	 * @spec openspec/changes/sessionless-credentials-broker-contracts/specs/jira-tempo-sync/spec.md#requirement-sessionless-credential-use-goes-through-openregisters-public-broker-contracts
	 */
	public function available(): bool {
		return self::offeredBy(contract: $this->contracts['hmac']) && self::offeredBy(contract: $this->contracts['injection']);
	}//end available()

	/**
	 * Why the sessionless path does not apply now, or null when it does. A signed-in user keeps
	 * the broker's session path; an OpenRegister without the contracts keeps the caller's older path.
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
	 * @param string                                    $credentialId The credential bound to the receiving connection.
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
	 * Whether a webhook delivery is signed with the secret of the given credential, checked by the broker as the credential's owner.
	 *
	 * @param string                                                              $credentialId The webhook's credential, from settings.
	 * @param array{scheme: string, body: string, headers: array<string, string>} $delivery     Scheme, raw body, signature headers.
	 *
	 * @return bool False on a bad signature and on every refusal.
	 *
	 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-credentials-are-used-without-a-session-only-inside-openregisters-system-operation-req-jts-020
	 * @spec openspec/changes/sessionless-credentials-broker-contracts/specs/jira-tempo-sync/spec.md#requirement-sessionless-credential-use-goes-through-openregisters-public-broker-contracts
	 */
	public function verifyWebhook(string $credentialId, array $delivery): bool {
		$actingUser = $this->actingUser(credentialId: $credentialId, contract: $this->contracts['hmac']);
		$parts      = (new WebhookSignatureProfile())->partsOf(scheme: $delivery['scheme'], delivery: $delivery);
		if ($actingUser === null || $parts === null) {
			$this->logger->warning(
				'integriq.webhook: delivery refused, no credential, owner, signature or contract to check it',
				['scheme' => $delivery['scheme']]
			);
			return false;
		}

		try {
			return $this->anySelectorMatches(check: ['credentialId' => $credentialId, 'actingUser' => $actingUser], parts: $parts);
		} catch (Throwable $exception) {
			$this->logger->warning('integriq.webhook: signature check failed', ['scheme' => $delivery['scheme'], 'error' => $exception::class]);
			return false;
		}
	}//end verifyWebhook()

	/**
	 * Resolve an inject-only secret for a background job, as the credential's owner.
	 *
	 * @param string $credentialId The credential.
	 * @param string $purpose      A short audit label, for integriq's log.
	 *
	 * @return string|null The secret; null for a proxy credential, and null (logged) without the contract or an owner.
	 *
	 * @throws RuntimeException When OpenRegister answers with something other than a secret.
	 * @throws Throwable        OpenRegister's refusal.
	 *
	 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-credentials-are-used-without-a-session-only-inside-openregisters-system-operation-req-jts-020
	 * @spec openspec/changes/sessionless-credentials-broker-contracts/specs/jira-tempo-sync/spec.md#requirement-sessionless-credential-use-goes-through-openregisters-public-broker-contracts
	 */
	public function resolve(string $credentialId, string $purpose): string|null {
		$actingUser = $this->actingUser(credentialId: $credentialId, contract: $this->contracts['injection']);
		if ($actingUser === null) {
			$this->logger->warning('integriq.credentials: background resolve not served, no contract or credential owner', ['purpose' => $purpose]);
			return null;
		}

		$secret = $this->container->get($this->contracts['injection'])
			->resolveInjectable($credentialId, BrokeredCallServiceInterface::APP_ID, $actingUser);
		if ($secret !== null && is_string($secret) === false) {
			throw new RuntimeException('OpenRegister answered the resolve with something other than a secret.');
		}

		return $secret;
	}//end resolve()

	/**
	 * The credential owner a use acts as, or null without a credential id, the contract or an enabled owner.
	 *
	 * @param string $credentialId The credential.
	 * @param string $contract     The contract the use needs.
	 *
	 * @return string|null
	 */
	private function actingUser(string $credentialId, string $contract): ?string {
		if (trim($credentialId) === '' || self::offeredBy(contract: $contract) === false) {
			return null;
		}

		return $this->owner->ownerOf(credentialId: $credentialId);
	}//end actingUser()

	/**
	 * Whether the broker finds the signature valid under any of the scheme's secret selectors.
	 *
	 * @param array{credentialId: string, actingUser: string}                $check The credential and the identity it is checked as.
	 * @param array{message: string, given: string, selectors: list<string>} $parts The signed message, claimed digest and selectors.
	 *
	 * @return bool
	 */
	private function anySelectorMatches(array $check, array $parts): bool {
		$broker = $this->container->get($this->contracts['hmac']);
		foreach ($parts['selectors'] as $selector) {
			$signature = new HmacSignature(scheme: new HmacScheme(secretSelector: $selector), message: $parts['message'], given: $parts['given']);
			if ($broker->verifyHmac(new HmacCheck($check['credentialId'], BrokeredCallServiceInterface::APP_ID, $check['actingUser'], $signature)) === true) {
				return true;
			}
		}

		return false;
	}//end anySelectorMatches()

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
}//end class
