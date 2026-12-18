<?php

/**
 * DsoPkiSettingsController
 *
 * Admin-only API for the DSO connection: the instance's one `dso-stam`
 * consumer. It holds the STAM signature trust (signing mode, HMAC secret,
 * PKIoverheid certificate chain) and the Nextcloud account the intake acts
 * as. Both endpoints are gated at the middleware layer via
 * #[AuthorizedAdminSetting], so no in-body authorization is required.
 *
 * Until dso-intake-through-an-integriq-connection this read and wrote app
 * config keys (`dso_pki_*`). Those are now read once, by the
 * MigrateDsoStamConnection repair step.
 *
 * @category Controller
 * @package  OCA\Integriq\Controller
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 *
 * @spec openspec/changes/archive/2026-07-15-dso-stam-pkioverheid-signature-verification/tasks.md#task-2
 * @spec openspec/changes/archive/2026-11-23-dso-intake-through-an-integriq-connection/tasks.md#task-4
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Controller;

use OCA\Integriq\Service\Portal\PortalConnectionInterface;
use OCA\Integriq\Service\SignedPayloadVerifierInterface;
use OCA\Integriq\Service\Intake\IntakeGroupsInterface;
use OCA\Integriq\Settings\IntegriqAdmin;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\AuthorizedAdminSetting;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IGroupManager;
use OCP\IL10N;
use OCP\IRequest;
use Psr\Log\LoggerInterface;

/**
 * Admin-only controller for the DSO connection (`dso-stam` consumer).
 *
 * @spec openspec/changes/archive/2026-11-23-dso-intake-through-an-integriq-connection/specs/dso-omgevingsloket/spec.md#requirement-the-dso-connections-account-is-chosen-and-checked-by-an-administrator-req-dso-071
 */
class DsoPkiSettingsController extends IntakeConnectionSettingsController {
	/**
	 * Constructor.
	 *
	 * @param IRequest                       $request           The request.
	 * @param PortalConnectionInterface      $connection        Finds, checks and saves the consumer.
	 * @param SignedPayloadVerifierInterface $signatureVerifier Chain-validation helper.
	 * @param IGroupManager                  $groupManager      Tells an administrator account apart.
	 * @param IntakeGroupsInterface          $groups            Puts the chosen account in the dso-intake group.
	 * @param IL10N                          $l                 Field errors and warnings.
	 * @param LoggerInterface                $logger            Diagnostics.
	 *
	 * @spec openspec/changes/archive/2026-11-23-dso-intake-through-an-integriq-connection/tasks.md#task-4
	 */
	public function __construct(
		IRequest $request,
		PortalConnectionInterface $connection,
		private readonly SignedPayloadVerifierInterface $signatureVerifier,
		IGroupManager $groupManager,
		IntakeGroupsInterface $groups,
		IL10N $l,
		LoggerInterface $logger,
	) {
		parent::__construct(request: $request, connection: $connection, groupManager: $groupManager, groups: $groups, l: $l, logger: $logger);

	}//end __construct()

	/**
	 * Read the connection. Never returns the secret.
	 *
	 * @return JSONResponse The connection state, or the 409 answer when more than one consumer exists.
	 *
	 * @spec openspec/changes/archive/2026-11-23-dso-intake-through-an-integriq-connection/tasks.md#task-4
	 */
	#[AuthorizedAdminSetting(IntegriqAdmin::class)]
	public function getConfig(): JSONResponse {
		return $this->readConfig();

	}//end getConfig()

	/**
	 * Write the DSO connection, creating the `dso-stam` consumer when there is none.
	 *
	 * Refuses an account that does not exist, is disabled, or lacks `create`
	 * or `update` on `dso_verzoek`, with a field error. Warns, without
	 * refusing, for an administrator account or when the rights cannot be checked.
	 *
	 * @return JSONResponse The saved mode and account, with warnings; 400 with errors.
	 *
	 * @spec openspec/changes/archive/2026-11-23-dso-intake-through-an-integriq-connection/tasks.md#task-4
	 */
	#[AuthorizedAdminSetting(IntegriqAdmin::class)]
	public function setConfig(): JSONResponse {
		$submitted = $this->submitted();

		$warnings = [];
		$refusal = $this->chainRefusal(trust: $submitted->trust) ?? $this->accountRefusal(submitted: $submitted, warnings: $warnings);
		if ($refusal !== null) {
			return $refusal;
		}

		return $this->store(submitted: $submitted, warnings: $warnings, answer: ['mode' => $submitted->trust['mode']]);

	}//end setConfig()

	/**
	 * The DSO connection as the admin form reads it. Never returns the HMAC secret.
	 *
	 * @param StoredConsumer $stored     The consumer's trust configuration and account.
	 * @param bool           $configured Whether the consumer exists.
	 *
	 * @return JSONResponse The mode, which trust is set, the PEM chain, and the account.
	 *
	 * @spec openspec/changes/archive/2026-11-23-dso-intake-through-an-integriq-connection/tasks.md#task-4
	 */
	protected function configResponse(StoredConsumer $stored, bool $configured): JSONResponse {
		$trust = $stored->trust;

		return new JSONResponse(
			[
				'configured' => $configured,
				'mode' => $this->signatureVerifier->normalizeMode(mode: ($trust['mode'] ?? null)),
				'hmacSecretConfigured' => ((string)($trust['hmacSecret'] ?? '') !== ''),
				'signingCertificate' => (string)($trust['signingCertificate'] ?? ''),
				'intermediateChain' => (string)($trust['intermediateChain'] ?? ''),
				'rootCa' => (string)($trust['rootCa'] ?? ''),
				'userId' => $stored->userId,
				'account' => $this->accountState()->describe(userId: $stored->userId),
				'handlerGroup' => $this->groups->describe(groupId: IntakeGroupsInterface::DSO_HANDLERS),
			]
		);
	}//end configResponse()

	/**
	 * The intake group the chosen account is put in.
	 *
	 * @return string
	 *
	 * @spec openspec/changes/archive/2026-11-23-dso-intake-through-an-integriq-connection/tasks.md#task-4
	 */
	protected function intakeGroup(): string {
		return IntakeGroupsInterface::DSO_INTAKE;

	}//end intakeGroup()

	/**
	 * The `dso-stam` consumer type, and its name and description when it is new.
	 *
	 * @return array{authorizationType: string, name: string, description: string, secretKey: string}
	 *
	 * @spec openspec/changes/archive/2026-11-23-dso-intake-through-an-integriq-connection/tasks.md#task-4
	 */
	protected function consumerIdentity(): array {
		return [
			'authorizationType' => PortalConnectionInterface::AUTHORIZATION_TYPE,
			'name' => 'DSO-LV (STAM)',
			'description' => 'The STAM koppelvlak of the Omgevingsloket (DSO-LV). Every push is stored as the account in userId.',
			'secretKey' => 'hmacSecret',
		];

	}//end consumerIdentity()

	/**
	 * The translated texts of the DSO form.
	 *
	 * @param string       $key  Which text.
	 * @param list<string> $args Its arguments.
	 *
	 * @return string
	 *
	 * @spec openspec/changes/archive/2026-11-23-dso-intake-through-an-integriq-connection/tasks.md#task-4
	 */
	protected function text(string $key, array $args=[]): string {
		return match ($key) {
			'saveFailed' => $this->l->t('The DSO connection was not saved: %s', $args),
			'ambiguous' => $this->l->t('More than one DSO connection exists. Remove all but one on the Consumers page.'),
			'uncheckedRights' => $this->l->t('The rights of account %s could not be checked. Pushes are refused until they can be.', $args),
			default => $this->l->t('Account %1$s lacks the %2$s right on DSO verzoeken.', $args),
		};

	}//end text()

	/**
	 * The trust configuration and account the request submits.
	 *
	 * @return SubmittedConnection
	 */
	private function submitted(): SubmittedConnection {
		$mode = $this->signatureVerifier->normalizeMode(mode: $this->request->getParam('mode', SignedPayloadVerifierInterface::MODE_HMAC));

		return new SubmittedConnection(
			trust: [
				'mode' => $mode,
				'hmacSecret' => (string)$this->request->getParam('hmacSecret', ''),
				'signingCertificate' => (string)$this->request->getParam('signingCertificate', ''),
				'intermediateChain' => (string)$this->request->getParam('intermediateChain', ''),
				'rootCa' => (string)$this->request->getParam('rootCa', ''),
			],
			userId: trim((string)$this->request->getParam('userId', ''))
		);
	}//end submitted()

	/**
	 * The 400 answer for a PKIoverheid chain that may not be saved, or null.
	 *
	 * @param array<string, mixed> $trust The submitted trust configuration.
	 *
	 * @return JSONResponse|null The refusal.
	 */
	private function chainRefusal(array $trust): ?JSONResponse {
		if ($trust['mode'] !== SignedPayloadVerifierInterface::MODE_PKIOVERHEID) {
			return null;
		}

		$errors = $this->signatureVerifier->validateChainConfig(
			certPem: $trust['signingCertificate'],
			rootPem: $trust['rootCa'],
			intermediatePem: $trust['intermediateChain']
		);
		if (empty($errors) === false) {
			return new JSONResponse(['errors' => $errors], Http::STATUS_BAD_REQUEST);
		}

		return null;

	}//end chainRefusal()
}//end class
