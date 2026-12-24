<?php

/**
 * WebhookConnectionsSettingsController
 *
 * Admin-only API for the signed public webhooks on the consumer model: one
 * consumer per webhook ({@see WebhookProfiles::all()}), holding the signature
 * trust and the Nextcloud account the webhook acts as. It is the Open
 * Formulieren connection settings with the webhook as a parameter. Both
 * endpoints are gated at the middleware layer via #[AuthorizedAdminSetting],
 * so no in-body authorization is required.
 *
 * @category Controller
 * @package  OCA\Integriq\Controller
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
 * @spec openspec/changes/archive/2026-10-07-public-webhooks-on-the-consumer-model/specs/consumer-management/spec.md#requirement-an-administrator-chooses-each-webhooks-account-req-cm-021
 */

declare(strict_types=1);

namespace OCA\Integriq\Controller;

use OCA\Integriq\Kernel\AppIdentity;
use OCA\Integriq\Exception\DsoConnectionUnavailableException;
use OCA\Integriq\Service\Helper\RegisterSave;
use OCA\Integriq\Service\Portal\PortalConnectionInterface;
use OCA\Integriq\Service\Intake\IntakeGroupsInterface;
use OCA\Integriq\Service\Intake\WebhookConnectionInterface;
use OCA\Integriq\Service\Intake\WebhookProfile;
use OCA\Integriq\Service\Intake\WebhookProfilesInterface;
use OCA\Integriq\Service\WebhookSignatureServiceInterface;
use OCA\Integriq\Settings\IntegriqAdmin;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Service\ObjectService as ORObjectService;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\AuthorizedAdminSetting;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IGroupManager;
use OCP\IL10N;
use OCP\IRequest;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Admin-only controller for the webhook connections.
 *
 * @spec openspec/changes/archive/2026-10-07-public-webhooks-on-the-consumer-model/specs/consumer-management/spec.md#requirement-an-administrator-chooses-each-webhooks-account-req-cm-021
 *
 * @SuppressWarnings(PHPMD.CouplingBetweenObjects) the connection, the profiles, the admin check, l10n,
 * logger and the HTTP and OpenRegister types it answers with; one admin form, one class.
 *
 * @SuppressWarnings(PHPMD.StaticAccess) WebhookProfiles is a final catalogue of pure lookups; there is nothing to inject.
 */
class WebhookConnectionsSettingsController extends Controller {

	/**
	 * The signature schemes WebhookSignatureService verifies.
	 *
	 * @var list<string>
	 */
	public const SCHEMES = ['openconnector', 'stripe', 'github', 'teams'];

	/**
	 * Constructor.
	 *
	 * @param IRequest          $request       The request.
	 * @param WebhookConnectionInterface $webhooks      Finds and checks each webhook's consumer and account.
	 * @param ORObjectService   $objectService Saves a consumer as the administrator, under RBAC.
	 * @param IGroupManager     $groupManager  Tells an administrator account apart.
	 * @param IntakeGroupsInterface      $groups        Puts a webhook's account in the intake group its schema grants.
	 * @param IL10N             $l             Field errors and warnings.
	 * @param LoggerInterface   $logger        Diagnostics.
	 * @param WebhookProfilesInterface $webhookProfiles The fixed webhook profiles.
	 *
	 * @spec openspec/changes/archive/2026-10-07-public-webhooks-on-the-consumer-model/design.md
	 */
	public function __construct(
		IRequest $request,
		private readonly WebhookConnectionInterface $webhooks,
		private readonly ORObjectService $objectService,
		private readonly IGroupManager $groupManager,
		private readonly IntakeGroupsInterface $groups,
		private readonly IL10N $l,
		private readonly LoggerInterface $logger,
		private readonly WebhookProfilesInterface $webhookProfiles,
	) {
		parent::__construct(appName: AppIdentity::APP_ID, request: $request);

	}//end __construct()

	/**
	 * List every webhook connection. Never returns a secret.
	 *
	 * @return JSONResponse `{connections: [...]}`.
	 *
	 * @spec openspec/changes/archive/2026-10-07-public-webhooks-on-the-consumer-model/specs/consumer-management/spec.md#scenario-the-settings-list-every-webhook-without-its-secret
	 */
	#[AuthorizedAdminSetting(IntegriqAdmin::class)]
	public function getConfig(): JSONResponse {
		$connections = [];
		foreach ($this->webhookProfiles->profiles() as $profile) {
			$connections[] = $this->describe(profile: $profile);
		}

		return new JSONResponse(['connections' => $connections]);

	}//end getConfig()

	/**
	 * Save one webhook connection: its trust and its account.
	 *
	 * Refuses, with a field error, an account that does not exist, is
	 * disabled, or lacks the webhook's rights on its schema. Warns, without
	 * refusing, when the account is an administrator. A blank secret keeps the
	 * stored one.
	 *
	 * @param string $authorizationType The webhook's consumer type.
	 *
	 * @return JSONResponse The saved state, or 400/404/409 with errors.
	 *
	 * @spec openspec/changes/archive/2026-10-07-public-webhooks-on-the-consumer-model/specs/consumer-management/spec.md#scenario-an-administrator-chooses-a-webhooks-account
	 */
	#[AuthorizedAdminSetting(IntegriqAdmin::class)]
	public function setConfig(string $authorizationType): JSONResponse {
		$profile = $this->webhookProfiles->forAuthorizationType(authorizationType: $authorizationType);
		if ($profile === null) {
			return new JSONResponse(['errors' => [$this->l->t('Unknown webhook %s.', [$authorizationType])]], Http::STATUS_NOT_FOUND);
		}

		$scheme = (string)$this->request->getParam('scheme', $profile->defaultScheme);
		if (in_array($scheme, self::SCHEMES, true) === false) {
			return $this->fieldRefusal(field: 'scheme', message: $this->l->t('Unknown signature scheme %s.', [$scheme]));
		}

		$userId = trim((string)$this->request->getParam('userId', ''));
		$warnings = [];
		if ($userId !== '') {
			$fieldError = $this->accountError(profile: $profile, userId: $userId, warnings: $warnings);
			if ($fieldError !== null) {
				return $this->fieldRefusal(field: 'userId', message: $fieldError);
			}
		}

		try {
			$consumer = $this->webhooks->findConsumer(profile: $profile);
		} catch (DsoConnectionUnavailableException) {
			return new JSONResponse(
				['errors' => [$this->l->t('More than one %s connection exists. Remove all but one on the Consumers page.', [$profile->label])]],
				Http::STATUS_CONFLICT
			);
		}

		$trust = $this->trustFromRequest(profile: $profile, scheme: $scheme);

		$refusal = $this->persist(profile: $profile, consumer: $consumer, trust: $trust, userId: $userId);
		if ($refusal !== null) {
			return $refusal;
		}

		$this->withdrawPrevious(profile: $profile, consumer: $consumer, userId: $userId);

		return new JSONResponse(['connection' => $this->describe(profile: $profile), 'warnings' => $warnings]);

	}//end setConfig()

	/**
	 * Save the consumer object with its trust and account.
	 *
	 * @param WebhookProfile $profile  The webhook.
	 * @param ObjectEntity|null $consumer The existing consumer, or null for a new one.
	 * @param array<string, mixed> $trust The signature trust.
	 * @param string         $userId   The account, or blank.
	 *
	 * @return JSONResponse|null The refusal when the save failed, otherwise null.
	 */
	private function persist(WebhookProfile $profile, ?ObjectEntity $consumer, array $trust, string $userId): ?JSONResponse {
		try {
			$this->objectService->saveObject(
				object: $this->consumerData(profile: $profile, consumer: $consumer, trust: $trust, userId: $userId),
				options: RegisterSave::options(
					register: PortalConnectionInterface::REGISTER,
					schema: PortalConnectionInterface::SCHEMA_CONSUMER,
					uuid: $consumer?->getUuid()
				)
			);
		} catch (Throwable $exception) {
			return $this->saveRefusal(profile: $profile, exception: $exception);
		}

		return null;

	}//end persist()

	/**
	 * A 400 answer that names the form field at fault.
	 *
	 * @param string $field   The form field.
	 * @param string $message The translated error.
	 *
	 * @return JSONResponse The refusal.
	 */
	private function fieldRefusal(string $field, string $message): JSONResponse {
		return new JSONResponse(['errors' => [$message], 'fieldErrors' => [$field => $message]], Http::STATUS_BAD_REQUEST);
	}//end fieldRefusal()

	/**
	 * The signature trust the request asks for: scheme, secret, header (blank keeps the default) and tolerance.
	 *
	 * @param WebhookProfile $profile The webhook.
	 * @param string         $scheme  The validated signature scheme.
	 *
	 * @return array<string, mixed> The trust settings.
	 */
	private function trustFromRequest(WebhookProfile $profile, string $scheme): array {
		$header = trim((string)$this->request->getParam('header', $profile->defaultHeader));
		if ($header === '') {
			$header = $profile->defaultHeader;
		}

		return [
			'scheme' => $scheme,
			'secret' => (string)$this->request->getParam('secret', ''),
			'header' => $header,
			'toleranceSeconds' => max(
				1,
				(int)$this->request->getParam('toleranceSeconds', WebhookSignatureServiceInterface::DEFAULT_TOLERANCE_SECONDS)
			),
		];
	}//end trustFromRequest()

	/**
	 * Log a failed save and answer 400.
	 *
	 * @param WebhookProfile $profile   The webhook.
	 * @param Throwable      $exception What stopped the save.
	 *
	 * @return JSONResponse The refusal.
	 */
	private function saveRefusal(WebhookProfile $profile, Throwable $exception): JSONResponse {
		$this->logger->error(
			'[WebhookConnectionsSettingsController] the ' . $profile->label . ' connection was not saved',
			['exception' => $exception->getMessage()]
		);
		return new JSONResponse(
			['errors' => [$this->l->t('The %1$s connection was not saved: %2$s', [$profile->label, $exception->getMessage()])]],
			Http::STATUS_BAD_REQUEST
		);
	}//end saveRefusal()

	/**
	 * The state of one webhook connection, without its secret.
	 *
	 * @param WebhookProfile $profile The webhook.
	 *
	 * @return array<string, mixed>
	 */
	private function describe(WebhookProfile $profile): array {
		$ambiguous = false;
		try {
			$consumer = $this->webhooks->findConsumer(profile: $profile);
		} catch (DsoConnectionUnavailableException) {
			$consumer = null;
			$ambiguous = true;
		}

		$data = ($consumer?->getObject() ?? []);
		$trust = ($data['authorizationConfiguration'] ?? []);
		if (is_array($trust) === false) {
			$trust = [];
		}

		$userId = (string)($data['userId'] ?? '');

		return [
			'authorizationType' => $profile->authorizationType,
			'label' => $profile->label,
			'schema' => $profile->schema,
			'configured' => ($consumer !== null),
			'ambiguous' => $ambiguous,
			'scheme' => (string)($trust['scheme'] ?? $profile->defaultScheme),
			'secretConfigured' => ((string)($trust['secret'] ?? '') !== '' || (string)($trust['credentialRef'] ?? '') !== ''),
			'header' => (string)($trust['header'] ?? $profile->defaultHeader),
			'toleranceSeconds' => (int)($trust['toleranceSeconds'] ?? WebhookSignatureServiceInterface::DEFAULT_TOLERANCE_SECONDS),
			'userId' => $userId,
			'account' => $this->describeAccount(profile: $profile, userId: $userId),
			'handlerGroup' => $this->describeHandlerGroup(profile: $profile),
		];

	}//end describe()

	/**
	 * The handler group of a webhook and whether it is empty, or null when its schema names none.
	 *
	 * @param WebhookProfile $profile The webhook.
	 *
	 * @return array{id: string, empty: bool}|null
	 *
	 * @spec openspec/changes/archive/2026-10-07-intake-message-and-verdict-access-rules/specs/intake-access/spec.md#requirement-the-webhook-settings-say-when-nobody-can-read-what-a-webhook-stores-req-iac-003
	 */
	private function describeHandlerGroup(WebhookProfile $profile): ?array {
		if ($profile->handlerGroup === null) {
			return null;
		}

		return $this->groups->describe(groupId: $profile->handlerGroup);

	}//end describeHandlerGroup()

	/**
	 * Take the account the webhook used before out of its intake group.
	 *
	 * Several intake channels share one intake group, so the account stays a
	 * member while another channel of the same group still acts as it.
	 *
	 * @param WebhookProfile    $profile  The webhook.
	 * @param ObjectEntity|null $consumer The consumer as it was before the save.
	 * @param string            $userId   The account it has now, or ''.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-10-07-intake-message-and-verdict-access-rules/specs/intake-access/spec.md#scenario-the-chosen-account-joins-the-intake-group
	 */
	private function withdrawPrevious(WebhookProfile $profile, ?ObjectEntity $consumer, string $userId): void {
		$previous = (string)(($consumer?->getObject() ?? [])['userId'] ?? '');
		if ($profile->intakeGroup === null || $previous === '' || $previous === $userId) {
			return;
		}

		if ($this->usedElsewhere(profile: $profile, userId: $previous) === true) {
			return;
		}

		$this->groups->withdraw(groupId: $profile->intakeGroup, userId: $previous);

	}//end withdrawPrevious()

	/**
	 * Whether another webhook with the same intake group acts as the account.
	 *
	 * @param WebhookProfile $profile The webhook being saved.
	 * @param string         $userId  The uid.
	 *
	 * @return bool
	 */
	private function usedElsewhere(WebhookProfile $profile, string $userId): bool {
		foreach ($this->webhookProfiles->profiles() as $other) {
			if ($other->authorizationType === $profile->authorizationType || $other->intakeGroup !== $profile->intakeGroup) {
				continue;
			}

			foreach ($this->webhooks->findConsumers(profile: $other) as $consumer) {
				if ((string)($consumer->getObject()['userId'] ?? '') === $userId) {
					return true;
				}
			}
		}

		return false;

	}//end usedElsewhere()

	/**
	 * The consumer data to save, keeping the stored secret when none was sent and the broker
	 * credential a connected GitHub App named.
	 *
	 * @param WebhookProfile       $profile  The webhook.
	 * @param ObjectEntity|null    $consumer The existing consumer, or null.
	 * @param array<string, mixed> $trust    The submitted trust.
	 * @param string               $userId   The chosen account, or ''.
	 *
	 * @return array<string, mixed>
	 */
	private function consumerData(WebhookProfile $profile, ?ObjectEntity $consumer, array $trust, string $userId): array {
		$data = [
			'name' => $profile->label . ' webhook',
			'description' => 'Signed deliveries of ' . $profile->label . '. Every delivery is stored as the account in userId.',
		];
		if ($consumer !== null) {
			$data = $consumer->getObject();
		}

		$data['authorizationType'] = $profile->authorizationType;
		$data['authorizationConfiguration'] = self::keptTrust(trust: $trust, stored: (array)($data['authorizationConfiguration'] ?? []));
		$data['userId'] = $userId;

		return $data;

	}//end consumerData()

	/**
	 * The submitted trust, keeping the stored secret when none was sent and a broker credential a GitHub App named.
	 *
	 * @param array<string, mixed> $trust  The submitted trust.
	 * @param array<string, mixed> $stored The stored trust.
	 *
	 * @return array<string, mixed>
	 *
	 * @spec openspec/changes/github-app-manifest-flow/specs/github-app-connection/spec.md#requirement-background-jobs-and-the-webhook-use-the-app-credential-without-a-session-req-gha-008
	 */
	private static function keptTrust(array $trust, array $stored): array {
		if ($trust['secret'] === '') {
			$trust['secret'] = (string)($stored['secret'] ?? '');
		}

		if ((string)($stored['credentialRef'] ?? '') !== '') {
			$trust['credentialRef'] = (string)$stored['credentialRef'];
		}

		return $trust;

	}//end keptTrust()

	/**
	 * Why the account cannot be the webhook's account, or null when it can.
	 *
	 * @param WebhookProfile $profile  The webhook.
	 * @param string         $userId   The chosen uid.
	 * @param list<string>   $warnings Collects non-blocking warnings.
	 *
	 * @return string|null The field error, or null.
	 */
	private function accountError(WebhookProfile $profile, string $userId, array &$warnings): ?string {
		try {
			$this->webhooks->resolveAccount(profile: $profile, userId: $userId);
		} catch (DsoConnectionUnavailableException $exception) {
			if ($exception->getReason() === DsoConnectionUnavailableException::ACCOUNT_DISABLED) {
				return $this->l->t('Account %s is disabled.', [$userId]);
			}

			return $this->l->t('Account %s does not exist.', [$userId]);
		}

		$missing = $this->checkRights(profile: $profile, userId: $userId);
		if ($missing === null) {
			$warnings[] = $this->l->t('The rights of account %s could not be checked. Deliveries are refused until they can be.', [$userId]);
		} elseif ($missing !== []) {
			return $this->l->t('Account %1$s lacks the %2$s right on %3$s.', [$userId, implode(', ', $missing), $profile->schema]);
		}

		if ($this->groupManager->isAdmin($userId) === true) {
			$warnings[] = $this->l->t('Account %s is an administrator. A dedicated account keeps the audit trail readable.', [$userId]);
		}

		return null;

	}//end accountError()

	/**
	 * The rights the account lacks, after putting it in the webhook's intake group.
	 *
	 * The authorization block grants the intake group, so the chosen account
	 * joins it before its rights are checked. It leaves again when the check
	 * still refuses it and it was not a member before.
	 *
	 * @param WebhookProfile $profile The webhook.
	 * @param string         $userId  The chosen uid.
	 *
	 * @return list<string>|null The missing actions, or null when they could not be checked.
	 *
	 * @spec openspec/changes/archive/2026-10-07-intake-message-and-verdict-access-rules/specs/intake-access/spec.md#scenario-the-chosen-account-joins-the-intake-group
	 */
	private function checkRights(WebhookProfile $profile, string $userId): ?array {
		if ($profile->intakeGroup === null) {
			return $this->webhooks->missingRights(profile: $profile, userId: $userId);
		}

		$wasMember = $this->groups->isMember(groupId: $profile->intakeGroup, userId: $userId);
		$this->groups->enrol(groupId: $profile->intakeGroup, userId: $userId);

		$missing = $this->webhooks->missingRights(profile: $profile, userId: $userId);
		if ($missing !== null && $missing !== [] && $wasMember === false) {
			$this->groups->withdraw(groupId: $profile->intakeGroup, userId: $userId);
		}

		return $missing;

	}//end checkRights()

	/**
	 * The one-line state of an account.
	 *
	 * @param WebhookProfile $profile The webhook.
	 * @param string         $userId  The uid, or ''.
	 *
	 * @return array{state: string, displayName: string}
	 */
	private function describeAccount(WebhookProfile $profile, string $userId): array {
		if ($userId === '') {
			return ['state' => 'none', 'displayName' => ''];
		}

		try {
			$account = $this->webhooks->resolveAccount(profile: $profile, userId: $userId);
		} catch (DsoConnectionUnavailableException $exception) {
			$state = 'unknown';
			if ($exception->getReason() === DsoConnectionUnavailableException::ACCOUNT_DISABLED) {
				$state = 'disabled';
			}

			return ['state' => $state, 'displayName' => $userId];
		}

		return ['state' => 'ok', 'displayName' => $account->getDisplayName()];

	}//end describeAccount()
}//end class
