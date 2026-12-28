<?php

/**
 * Integriq Webhook Connection.
 *
 * The consumer model of the DSO STAM and Open Formulieren intakes, with the
 * webhook as a parameter. A partner posts without a Nextcloud session. Its
 * consumer (one per {@see WebhookProfile::$authorizationType}) holds the
 * signature trust and, in `userId`, the Nextcloud account every write runs as.
 *
 * `authenticate()` finds that consumer, verifies the signature against its
 * trust, resolves its account and checks the account's rights on the
 * profile's schema, all before the first write. A bad signature throws
 * {@see DsoSignatureException} (401). Every other problem throws
 * {@see DsoConnectionUnavailableException} on the profile's channel (503, so
 * the partner delivers again).
 *
 * It reuses the building blocks of the two intakes: the raw consumer read of
 * {@see DsoConnection::findConsumers()}, the rights check of
 * {@see DsoAccountRights}, and OpenRegister's `ObjectService::runAs()`.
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
 * @spec openspec/changes/archive/2026-10-07-public-webhooks-on-the-consumer-model/specs/consumer-management/spec.md#requirement-a-signed-webhook-acts-as-its-consumers-account-req-cm-020
 */

declare(strict_types=1);

namespace OCA\Integriq\Service\Intake;

use OCA\Integriq\Exception\DsoConnectionUnavailableException;
use OCA\Integriq\Exception\DsoSignatureException;
use OCA\Integriq\Service\Dso\DsoAccountRights;
use OCA\Integriq\Service\CredentialOwner;
use OCA\Integriq\Service\Dso\DsoConnection;
use OCA\Integriq\Service\Dso\DsoIdentity;
use OCA\Integriq\Service\WebhookSignatureProfile;
use OCA\Integriq\Service\WebhookSignatureService;
use OCA\Integriq\Service\BrokeredCallServiceInterface;
use OCA\OpenRegister\Kernel\Contracts\Integrations\HmacCheck;
use OCA\OpenRegister\Kernel\Contracts\Integrations\HmacScheme;
use OCA\OpenRegister\Kernel\Contracts\Integrations\HmacSignature;
use OCA\OpenRegister\Db\ObjectEntity;
use OCP\IUser;
use OCP\IUserManager;
use OCP\IUserSession;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Throwable;

/**
 * Resolves, verifies and checks the identity of a signed webhook delivery.
 *
 * @spec openspec/changes/archive/2026-10-07-public-webhooks-on-the-consumer-model/specs/consumer-management/spec.md#requirement-a-signed-webhook-acts-as-its-consumers-account-req-cm-020
 */
class WebhookConnection implements WebhookConnectionInterface {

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
	public const SESSION = 'a user session is present';

	/**
	 * Constructor.
	 *
	 * @param DsoConnection           $consumers        The raw consumer read and runAs(), shared with DSO.
	 * @param WebhookSignatureService $signatureService Verifies a delivery against the consumer's trust.
	 * @param IUserManager            $userManager      Resolves the consumer's account.
	 * @param DsoAccountRights        $rights           Checks the account's rights on the profile's schema.
	 * @param ContainerInterface|null $container        Serves OpenRegister's HMAC contract; without it the broker is not asked.
	 * @param LoggerInterface|null    $logger           Logs why a broker check refused a delivery.
	 * @param CredentialOwner|null    $credentialOwner  The credential's owner the check runs as; read from the container when absent.
	 * @param string                  $hmacContract     OpenRegister's HMAC contract; another name only in tests, for an OpenRegister without it.
	 *
	 * @spec openspec/changes/archive/2026-10-07-public-webhooks-on-the-consumer-model/design.md
	 */
	public function __construct(
		private readonly DsoConnection $consumers,
		private readonly WebhookSignatureService $signatureService,
		private readonly IUserManager $userManager,
		private readonly DsoAccountRights $rights,
		private readonly ?ContainerInterface $container = null,
		private readonly ?LoggerInterface $logger = null,
		private readonly ?CredentialOwner $credentialOwner = null,
		private readonly string $hmacContract = self::HMAC_CONTRACT,
	) {

	}//end __construct()

	/**
	 * Authenticate a delivery and return the identity its writes run as.
	 *
	 * @param WebhookProfile           $profile  The webhook.
	 * @param string                   $rawBody  The exact raw request body.
	 * @param callable(string): string $headerOf Reads a request header by name.
	 *
	 * @return DsoIdentity The account and the consumer's uuid.
	 *
	 * @throws DsoConnectionUnavailableException When the connection, the account or its rights are missing.
	 * @throws DsoSignatureException When the signature does not verify.
	 *
	 * @spec openspec/changes/archive/2026-10-07-public-webhooks-on-the-consumer-model/specs/consumer-management/spec.md#requirement-a-signed-webhook-acts-as-its-consumers-account-req-cm-020
	 */
	public function authenticate(WebhookProfile $profile, string $rawBody, callable $headerOf): DsoIdentity {
		$consumer = $this->requireConsumer(profile: $profile);
		$data = $consumer->getObject();

		$trust = self::trustOf(data: $data);

		$headerValue = (string)$headerOf((string)($trust['header'] ?? $profile->defaultHeader));
		$check = self::signatureConfig(trust: $trust, profile: $profile);
		$check['headerValue'] = $headerValue;
		if ($this->signatureVerified(rawBody: $rawBody, check: $check) === false) {
			throw new DsoSignatureException(message: $profile->label . ' webhook signature validation failed');
		}

		return $this->identityOf(profile: $profile, consumer: $consumer);

	}//end authenticate()

	/**
	 * The one place a delivery's signature is checked. A GitHub consumer that names a broker
	 * credential (`credentialRef`) is verified by OpenRegister, so the secret never leaves the
	 * broker; any other consumer against its stored secret.
	 *
	 * @param string               $rawBody The raw request body.
	 * @param array<string, mixed> $check   The signature config plus the header's value under `headerValue`.
	 *
	 * @return bool
	 *
	 * @spec openspec/changes/github-app-manifest-flow/specs/github-app-connection/spec.md#requirement-background-jobs-and-the-webhook-use-the-app-credential-without-a-session-req-gha-008
	 */
	private function signatureVerified(string $rawBody, array $check): bool {
		if ($this->container !== null && $this->brokerVerifies(check: $check) === true) {
			$delivery = ['scheme' => 'github', 'body' => $rawBody, 'headers' => ['X-Hub-Signature-256' => (string)$check['headerValue']]];

			return $this->brokerSignatureMatches(credentialId: (string)$check['credentialRef'], delivery: $delivery);
		}

		$config = array_diff_key($check, ['headerValue' => true, 'credentialRef' => true]);

		return $this->signatureService->verify(rawBody: $rawBody, headerValue: (string)$check['headerValue'], config: $config);

	}//end signatureVerified()

	/**
	 * Whether the broker credential decides: a GitHub consumer naming one, with no secret of its
	 * own or with OpenRegister's sessionless path available.
	 *
	 * @param array<string, mixed> $check The signature config.
	 *
	 * @return bool
	 *
	 * @spec openspec/changes/github-app-manifest-flow/specs/github-app-connection/spec.md#requirement-background-jobs-and-the-webhook-use-the-app-credential-without-a-session-req-gha-008
	 */
	private function brokerVerifies(array $check): bool {
		if (($check['credentialRef'] ?? '') === '' || $check['scheme'] !== 'github') {
			return false;
		}

		return ($check['secret'] ?? '') === '' || $this->brokerUnavailableReason() === null;

	}//end brokerVerifies()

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
	private function brokerSignatureMatches(string $credentialId, array $delivery): bool {
		$logger = ($this->logger ?? new NullLogger());
		$reason = $this->brokerUnavailableReason();
		if ($reason !== null) {
			$logger->warning('integriq.webhook: GitHub signature not verified, '.$reason);
			return false;
		}

		$actingUser = $this->ownerOf(credentialId: $credentialId);
		$parts      = (new WebhookSignatureProfile())->partsOf(scheme: $delivery['scheme'], delivery: $delivery);
		if ($actingUser === null || $parts === null) {
			$logger->warning('integriq.webhook: delivery refused, no credential, owner or signature to check it', ['scheme' => $delivery['scheme']]);
			return false;
		}

		try {
			return $this->anySelectorMatches(check: ['credentialId' => $credentialId, 'actingUser' => $actingUser], parts: $parts);
		} catch (Throwable $exception) {
			$logger->warning('integriq.webhook: signature check failed', ['scheme' => $delivery['scheme'], 'error' => $exception::class]);
			return false;
		}
	}//end brokerSignatureMatches()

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

		return ($this->credentialOwner ?? new CredentialOwner(container: $this->container))->ownerOf(credentialId: $credentialId);
	}//end ownerOf()

	/**
	 * Why OpenRegister's broker cannot check a signature now, or null when it can.
	 *
	 * A session means the delivery is not a background webhook, and an unreadable
	 * session counts as one, so the broker is never asked as someone else.
	 *
	 * @return string|null {@see self::SESSION}, {@see self::NO_API} or null.
	 */
	private function brokerUnavailableReason(): ?string {
		try {
			$session = $this->container?->get(IUserSession::class);
		} catch (Throwable) {
			return self::SESSION;
		}

		if (($session instanceof IUserSession) === false || $session->getUser() !== null) {
			return self::SESSION;
		}

		if (interface_exists($this->hmacContract) === false) {
			return self::NO_API;
		}

		return null;
	}//end brokerUnavailableReason()

	/**
	 * Resolve the webhook's consumer, account and rights, without a body signature.
	 *
	 * For a webhook whose delivery is checked by something else before its
	 * first write: an SMS delivery receipt is picked by its route token and
	 * checked against the vendor signature with the source's own key, which
	 * no scheme of {@see WebhookSignatureService} reproduces. The caller MUST
	 * make that check before it writes anything.
	 *
	 * @param WebhookProfile $profile The webhook.
	 *
	 * @return DsoIdentity The account and the consumer's uuid.
	 *
	 * @throws DsoConnectionUnavailableException When the connection, the account or its rights are missing.
	 *
	 * @spec openspec/changes/archive/2026-11-30-sms-status-callback-on-the-consumer-model/specs/notifynl-sms-channel/spec.md#requirement-a-vendor-delivery-receipt-acts-as-the-sms-status-connections-account-req-smsp-006
	 */
	public function authorize(WebhookProfile $profile): DsoIdentity {
		return $this->identityOf(profile: $profile, consumer: $this->requireConsumer(profile: $profile));

	}//end authorize()

	/**
	 * The consumer's account, once it exists, is enabled and holds the profile's rights.
	 *
	 * @param WebhookProfile $profile  The webhook.
	 * @param ObjectEntity   $consumer The consumer, read raw.
	 *
	 * @return DsoIdentity The account and the consumer's uuid.
	 *
	 * @throws DsoConnectionUnavailableException When the account or its rights are missing.
	 */
	private function identityOf(WebhookProfile $profile, ObjectEntity $consumer): DsoIdentity {
		$account = $this->resolveAccount(profile: $profile, userId: (string)($consumer->getObject()['userId'] ?? ''));
		$this->requireRights(profile: $profile, account: $account);

		return new DsoIdentity(account: $account, consumerUuid: (string)$consumer->getUuid());

	}//end identityOf()

	/**
	 * The consumer's signature trust settings; anything that is not an array reads as none.
	 *
	 * @param array<string, mixed> $data The consumer data.
	 *
	 * @return array<string, mixed>
	 *
	 * @spec openspec/changes/archive/2026-10-07-public-webhooks-on-the-consumer-model/specs/consumer-management/spec.md#requirement-a-signed-webhook-acts-as-its-consumers-account-req-cm-020
	 */
	private static function trustOf(array $data): array {
		$trust = ($data['authorizationConfiguration'] ?? []);
		if (is_array($trust) === false) {
			return [];
		}

		return $trust;
	}//end trustOf()

	/**
	 * The signature check to make: the consumer's scheme, secret and tolerance, else the profile's defaults.
	 *
	 * @param array<string, mixed> $trust   The consumer's trust settings.
	 * @param WebhookProfile       $profile The intake profile.
	 *
	 * @return array{scheme: string, secret: string, credentialRef: string, toleranceSeconds: int}
	 *
	 * @spec openspec/changes/archive/2026-10-07-public-webhooks-on-the-consumer-model/specs/consumer-management/spec.md#requirement-a-signed-webhook-acts-as-its-consumers-account-req-cm-020
	 * @spec openspec/changes/github-app-manifest-flow/specs/github-app-connection/spec.md#requirement-background-jobs-and-the-webhook-use-the-app-credential-without-a-session-req-gha-008
	 */
	private static function signatureConfig(array $trust, WebhookProfile $profile): array {
		return [
			'scheme' => (string)($trust['scheme'] ?? $profile->defaultScheme),
			'secret' => (string)($trust['secret'] ?? ''),
			'credentialRef' => (string)($trust['credentialRef'] ?? ''),
			'toleranceSeconds' => (int)($trust['toleranceSeconds'] ?? WebhookSignatureService::DEFAULT_TOLERANCE_SECONDS),
		];
	}//end signatureConfig()

	/**
	 * The consumers of the webhook on this instance, read raw.
	 *
	 * @param WebhookProfile $profile The webhook.
	 *
	 * @return list<ObjectEntity> The consumers, normally zero or one.
	 *
	 * @spec openspec/changes/archive/2026-11-23-dso-intake-through-an-integriq-connection/design.md#contract-gaps
	 */
	public function findConsumers(WebhookProfile $profile): array {
		return $this->consumers->findConsumers(authorizationType: $profile->authorizationType);

	}//end findConsumers()

	/**
	 * The one consumer of the webhook, or null when there is none.
	 *
	 * @param WebhookProfile $profile The webhook.
	 *
	 * @return ObjectEntity|null The consumer, read raw.
	 *
	 * @throws DsoConnectionUnavailableException When two or more exist.
	 *
	 * @spec openspec/changes/archive/2026-10-07-public-webhooks-on-the-consumer-model/design.md
	 */
	public function findConsumer(WebhookProfile $profile): ?ObjectEntity {
		$consumers = $this->findConsumers(profile: $profile);
		if (count($consumers) > 1) {
			throw $this->unavailable(
				profile: $profile,
				reason: DsoConnectionUnavailableException::AMBIGUOUS_CONNECTION,
				message: count($consumers) . ' ' . $profile->authorizationType . ' consumers exist; the webhook does not guess which account to use.'
			);
		}

		return ($consumers[0] ?? null);

	}//end findConsumer()

	/**
	 * Resolve a uid to an enabled Nextcloud account.
	 *
	 * @param WebhookProfile $profile The webhook.
	 * @param string         $userId  The uid on the consumer.
	 *
	 * @return IUser The account.
	 *
	 * @throws DsoConnectionUnavailableException With reason no_account, account_unknown or account_disabled.
	 *
	 * @spec openspec/changes/archive/2026-10-07-public-webhooks-on-the-consumer-model/specs/consumer-management/spec.md#requirement-a-signed-webhook-acts-as-its-consumers-account-req-cm-020
	 */
	public function resolveAccount(WebhookProfile $profile, string $userId): IUser {
		if ($userId === '') {
			throw $this->unavailable(
				profile: $profile,
				reason: DsoConnectionUnavailableException::NO_ACCOUNT,
				message: 'The ' . $profile->label . ' connection names no account to act as.'
			);
		}

		$account = $this->userManager->get($userId);
		if ($account === null) {
			throw $this->unavailable(
				profile: $profile,
				reason: DsoConnectionUnavailableException::ACCOUNT_UNKNOWN,
				message: 'The ' . $profile->label . ' connection account "' . $userId . '" does not exist.'
			);
		}

		if ($account->isEnabled() === false) {
			throw $this->unavailable(
				profile: $profile,
				reason: DsoConnectionUnavailableException::ACCOUNT_DISABLED,
				message: 'The ' . $profile->label . ' connection account "' . $userId . '" is disabled.'
			);
		}

		return $account;

	}//end resolveAccount()

	/**
	 * The rights the account lacks on the profile's schema.
	 *
	 * A profile with `rightsSchemas` is checked on each of those instead, and
	 * names every missing right with its schema (`create on case`).
	 *
	 * @param WebhookProfile $profile The webhook.
	 * @param string         $userId  The uid to check.
	 *
	 * @return list<string>|null The missing actions (empty when all are held), or null
	 *                           when OpenRegister cannot answer the question.
	 *
	 * @spec openspec/changes/archive/2026-11-23-dso-intake-through-an-integriq-connection/design.md#contract-gaps
	 * @spec openspec/specs/open-formulieren-intake/spec.md#requirement-the-open-formulieren-account-must-hold-create-on-each-active-mappings-destination-schema-req-011
	 */
	public function missingRights(WebhookProfile $profile, string $userId): ?array {
		$schemas = $profile->rightsSchemas();
		if ($schemas === null) {
			return $this->rights->missing(userId: $userId, actions: $profile->requiredActions, schema: $profile->schema);
		}

		$missing = [];
		foreach ($schemas as $schema) {
			$lacking = $this->rights->missing(userId: $userId, actions: $profile->requiredActions, schema: $schema);
			if ($lacking === null) {
				return null;
			}

			foreach ($lacking as $action) {
				$missing[] = $action . ' on ' . $schema;
			}
		}

		return $missing;

	}//end missingRights()

	/**
	 * Run an operation as the account, restoring the previous user afterwards.
	 *
	 * The same OpenRegister `ObjectService::runAs()` the DSO intake uses
	 * (ADR-099: `setVolatileActiveUser()`, restored in a `finally`).
	 *
	 * @param IUser    $account   The account to act as.
	 * @param callable $operation The operation.
	 *
	 * @return mixed Whatever the operation returns.
	 *
	 * @spec openspec/changes/archive/2026-10-07-public-webhooks-on-the-consumer-model/specs/consumer-management/spec.md#requirement-a-signed-webhook-acts-as-its-consumers-account-req-cm-020
	 */
	public function runAs(IUser $account, callable $operation): mixed {
		return $this->consumers->runAs(account: $account, operation: $operation);

	}//end runAs()

	/**
	 * Find the one consumer of the webhook, or fail with a reason.
	 *
	 * @param WebhookProfile $profile The webhook.
	 *
	 * @return ObjectEntity The consumer, read raw.
	 *
	 * @throws DsoConnectionUnavailableException With reason no_connection or ambiguous_connection.
	 */
	private function requireConsumer(WebhookProfile $profile): ObjectEntity {
		$consumer = $this->findConsumer(profile: $profile);
		if ($consumer === null) {
			throw $this->unavailable(
				profile: $profile,
				reason: DsoConnectionUnavailableException::NO_CONNECTION,
				message: 'No ' . $profile->authorizationType . ' consumer is configured.'
			);
		}

		return $consumer;

	}//end requireConsumer()

	/**
	 * Fail unless the account holds the profile's rights on its schema.
	 *
	 * @param WebhookProfile $profile The webhook.
	 * @param IUser          $account The account.
	 *
	 * @return void
	 *
	 * @throws DsoConnectionUnavailableException With reason account_lacks_rights or rights_unverifiable.
	 */
	private function requireRights(WebhookProfile $profile, IUser $account): void {
		$missing = $this->missingRights(profile: $profile, userId: $account->getUID());
		if ($missing === null) {
			throw $this->unavailable(
				profile: $profile,
				reason: DsoConnectionUnavailableException::RIGHTS_UNVERIFIABLE,
				message: 'The rights of ' . $profile->label . ' connection account "' . $account->getUID() . '" could not be checked.'
			);
		}

		if ($missing !== []) {
			$where = ' on ' . $profile->schema;
			if ($profile->rightsSchemas() !== null) {
				$where = '';
			}

			throw $this->unavailable(
				profile: $profile,
				reason: DsoConnectionUnavailableException::ACCOUNT_LACKS_RIGHTS,
				message: $profile->label . ' connection account "' . $account->getUID() . '" lacks ' . implode(', ', $missing) . $where . '.'
			);
		}

	}//end requireRights()

	/**
	 * Build a refusal on the profile's channel.
	 *
	 * @param WebhookProfile $profile The webhook.
	 * @param string         $reason  One of the reason constants.
	 * @param string         $message A secret-free description.
	 *
	 * @return DsoConnectionUnavailableException The refusal.
	 */
	private function unavailable(WebhookProfile $profile, string $reason, string $message): DsoConnectionUnavailableException {
		return new DsoConnectionUnavailableException(reason: $reason, message: $message, channel: $profile->channel);

	}//end unavailable()
}//end class
