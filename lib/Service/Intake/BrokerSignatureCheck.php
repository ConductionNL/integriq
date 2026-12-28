<?php

/**
 * Integriq Broker Signature Check.
 *
 * Asks OpenRegister's credential broker whether a webhook delivery's signature
 * matches a broker-held secret, as the credential's owner, without a session.
 * Split out of WebhookConnection, which decides when the broker is asked.
 *
 * @category Service
 * @package  OCA\Integriq\Service\Intake
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @link https://conduction.nl
 *
 * @spec openspec/changes/github-app-manifest-flow/specs/github-app-connection/spec.md#requirement-background-jobs-and-the-webhook-use-the-app-credential-without-a-session-req-gha-008
 */

declare(strict_types=1);

namespace OCA\Integriq\Service\Intake;

use OCA\Integriq\Service\BrokeredCallServiceInterface;
use OCA\Integriq\Service\CredentialOwner;
use OCA\Integriq\Service\WebhookSignatureProfile;
use OCA\OpenRegister\Kernel\Contracts\Integrations\HmacCheck;
use OCA\OpenRegister\Kernel\Contracts\Integrations\HmacScheme;
use OCA\OpenRegister\Kernel\Contracts\Integrations\HmacSignature;
use OCA\Integriq\Service\SessionPresence;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Throwable;

/**
 * A webhook signature checked by OpenRegister's broker, as the credential's owner.
 *
 * @spec openspec/changes/github-app-manifest-flow/specs/github-app-connection/spec.md#requirement-background-jobs-and-the-webhook-use-the-app-credential-without-a-session-req-gha-008
 */
final class BrokerSignatureCheck {

	/**
	 * OpenRegister's contract that checks an HMAC against a broker-held secret without a session.
	 *
	 * @var string
	 */
	public const HMAC_CONTRACT = 'OCA\\OpenRegister\\Kernel\\Contracts\\Integrations\\CredentialBrokerHmacInterface';

	/**
	 * Why the broker cannot check a signature: OpenRegister does not offer the contract.
	 *
	 * @var string
	 */
	public const NO_API = 'OpenRegister has no sessionless HMAC contract (CredentialBrokerHmacInterface)';

	/**
	 * Why the broker cannot check a signature: the request carries a user session.
	 *
	 * @var string
	 */
	public const SESSION = SessionPresence::REASON;

	/**
	 * Constructor.
	 *
	 * @param ContainerInterface|null $container       Serves OpenRegister's HMAC contract and the session; without it nothing is checked.
	 * @param string                  $hmacContract    OpenRegister's HMAC contract; another name only in tests, for an OpenRegister without it.
	 */
	public function __construct(
		private readonly ?ContainerInterface $container,
		private readonly string $hmacContract = self::HMAC_CONTRACT,
	) {
	}//end __construct()

	/**
	 * Whether OpenRegister's broker accepts a GitHub delivery's signature for the credential, as its owner.
	 *
	 * Refused, and logged, when there is a session, when OpenRegister has no HMAC
	 * contract, when the credential has no owner, or when the check itself fails.
	 *
	 * @param string                                                              $credentialId The broker credential id.
	 * @param array{scheme: string, body: string, headers: array<string, string>} $delivery     The delivery.
	 *
	 * @return bool
	 *
	 * @spec openspec/changes/github-app-manifest-flow/specs/github-app-connection/spec.md#requirement-background-jobs-and-the-webhook-use-the-app-credential-without-a-session-req-gha-008
	 */
	public function matches(string $credentialId, array $delivery): bool {
		$check = $this->checkFor(credentialId: $credentialId, delivery: $delivery);
		if ($check === null) {
			return false;
		}

		try {
			return $this->anySelectorMatches(check: $check['check'], parts: $check['parts']);
		} catch (Throwable $exception) {
			$this->log()->warning('integriq.webhook: signature check failed', ['scheme' => $delivery['scheme'], 'error' => $exception::class]);
			return false;
		}
	}//end matches()

	/**
	 * What the broker is asked for a delivery, or null (logged) when it cannot be asked.
	 *
	 * @param string                                                              $credentialId The broker credential id.
	 * @param array{scheme: string, body: string, headers: array<string, string>} $delivery     The delivery.
	 *
	 * @return array{check: array{credentialId: string, actingUser: string}, parts: array{message: string, given: string, selectors: list<string>}}|null
	 */
	private function checkFor(string $credentialId, array $delivery): ?array {
		$reason = $this->unavailableReason();
		if ($reason !== null) {
			$this->log()->warning('integriq.webhook: GitHub signature not verified, '.$reason);
			return null;
		}

		$actingUser = $this->ownerOf(credentialId: $credentialId);
		$parts      = (new WebhookSignatureProfile())->partsOf(scheme: $delivery['scheme'], delivery: $delivery);
		if ($actingUser === null || $parts === null) {
			$this->log()->warning('integriq.webhook: delivery refused, no credential, owner or signature to check it', ['scheme' => $delivery['scheme']]);
			return null;
		}

		return ['check' => ['credentialId' => $credentialId, 'actingUser' => $actingUser], 'parts' => $parts];
	}//end checkFor()

	/**
	 * The container's log; none when it serves none.
	 *
	 * @return LoggerInterface
	 */
	private function log(): LoggerInterface {
		try {
			$logger = $this->container?->get(LoggerInterface::class);
		} catch (Throwable) {
			$logger = null;
		}

		if ($logger instanceof LoggerInterface) {
			return $logger;
		}

		return new NullLogger();
	}//end log()

	/**
	 * Whether any of the profile's secret selectors makes the broker accept the signature.
	 *
	 * @param array{credentialId: string, actingUser: string}                      $check The credential and its owner.
	 * @param array{message: string, given: string, selectors: list<string>}      $parts The signed message, the given signature and the selectors.
	 *
	 * @return bool
	 */
	private function anySelectorMatches(array $check, array $parts): bool {
		$broker = $this->container->get($this->hmacContract);
		foreach ($parts['selectors'] as $selector) {
			$signature = new HmacSignature(scheme: new HmacScheme(secretSelector: $selector), message: $parts['message'], given: $parts['given']);
			if ($broker->verifyHmac(new HmacCheck($check['credentialId'], BrokeredCallServiceInterface::APP_ID, $check['actingUser'], $signature)) === true) {
				return true;
			}
		}

		return false;
	}//end anySelectorMatches()

	/**
	 * The owner a broker check runs as, or null for a blank credential or one without an owner.
	 *
	 * @param string $credentialId The broker credential id.
	 *
	 * @return string|null
	 */
	private function ownerOf(string $credentialId): ?string {
		if (trim($credentialId) === '' || $this->container === null) {
			return null;
		}

		return $this->credentialOwner(container: $this->container)->ownerOf(credentialId: $credentialId);
	}//end ownerOf()

	/**
	 * The container's credential-owner reader, or one built over the container.
	 *
	 * @param ContainerInterface $container The container.
	 *
	 * @return CredentialOwner
	 */
	private function credentialOwner(ContainerInterface $container): CredentialOwner {
		try {
			$owner = $container->get(CredentialOwner::class);
		} catch (Throwable) {
			$owner = null;
		}

		if ($owner instanceof CredentialOwner) {
			return $owner;
		}

		return new CredentialOwner(container: $container);
	}//end credentialOwner()

	/**
	 * Why OpenRegister's broker cannot check a signature now, or null when it can.
	 *
	 * A session means the delivery is not a background webhook, and an unreadable
	 * session counts as one, so the broker is never asked as someone else.
	 *
	 * @return string|null {@see self::SESSION}, {@see self::NO_API} or null.
	 *
	 * @spec openspec/changes/github-app-manifest-flow/specs/github-app-connection/spec.md#requirement-background-jobs-and-the-webhook-use-the-app-credential-without-a-session-req-gha-008
	 */
	public function unavailableReason(): ?string {
		if ((new SessionPresence())->presentIn(container: $this->container) === true) {
			return self::SESSION;
		}

		if (interface_exists($this->hmacContract) === false) {
			return self::NO_API;
		}

		return null;
	}//end unavailableReason()
}//end class
