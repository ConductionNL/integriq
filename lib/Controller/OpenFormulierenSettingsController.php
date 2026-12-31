<?php

/**
 * OpenFormulierenSettingsController
 *
 * Admin-only API for the Open Formulieren connection: the instance's one
 * `open-formulieren` consumer. It holds the webhook signature trust (scheme,
 * secret, header, tolerance) and the Nextcloud account the intake acts as.
 * Both endpoints are gated at the middleware layer via
 * #[AuthorizedAdminSetting], so no in-body authorization is required.
 * It mirrors DsoPkiSettingsController.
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
 * @spec openspec/changes/archive/2026-11-17-openformulieren-intake-through-an-integriq-connection/tasks.md#task-4
 */

declare(strict_types=1);

namespace OCA\Integriq\Controller;

use OCA\Integriq\Service\Intake\IntakeGroupsInterface;
use OCA\Integriq\Service\OpenFormulieren\OpenFormulierenConnection;
use OCA\Integriq\Service\WebhookSignatureServiceInterface;
use OCA\Integriq\Settings\IntegriqAdmin;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\AuthorizedAdminSetting;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IGroupManager;
use OCP\IL10N;
use OCP\IRequest;
use Psr\Log\LoggerInterface;

/**
 * Admin-only controller for the Open Formulieren connection (`open-formulieren` consumer).
 *
 * @spec openspec/changes/archive/2026-11-17-openformulieren-intake-through-an-integriq-connection/specs/open-formulieren-intake/spec.md#requirement-the-open-formulieren-connections-account-is-chosen-and-checked-by-an-administrator-req-007
 */
class OpenFormulierenSettingsController extends IntakeConnectionSettingsController {

	/**
	 * The signature schemes WebhookSignatureService verifies.
	 *
	 * @var list<string>
	 */
	public const SCHEMES = ['openconnector', 'stripe', 'github', 'teams'];

	/**
	 * Constructor.
	 *
	 * @param IRequest                  $request      The request.
	 * @param OpenFormulierenConnection $connection   Finds, checks and saves the consumer.
	 * @param IGroupManager             $groupManager Tells an administrator account apart.
	 * @param IntakeGroupsInterface     $groups       Puts the chosen account in the openformulieren-intake group.
	 * @param IL10N                     $l            Field errors and warnings.
	 * @param LoggerInterface           $logger       Diagnostics.
	 *
	 * @spec openspec/changes/archive/2026-11-17-openformulieren-intake-through-an-integriq-connection/tasks.md#task-4
	 */
	public function __construct(
		IRequest $request,
		OpenFormulierenConnection $connection,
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
	 * @spec openspec/changes/archive/2026-11-17-openformulieren-intake-through-an-integriq-connection/tasks.md#task-4
	 */
	#[AuthorizedAdminSetting(IntegriqAdmin::class)]
	public function getConfig(): JSONResponse {
		return $this->readConfig();

	}//end getConfig()

	/**
	 * Save the Open Formulieren connection.
	 *
	 * Refuses, with a field error, an account that does not exist, is
	 * disabled, or lacks `create` on the destination schema of an enabled
	 * form mapping.
	 * Warns, without refusing, when the account is an administrator. A blank
	 * secret keeps the stored one.
	 *
	 * @return JSONResponse The saved state, or 400/409 with errors.
	 *
	 * @spec openspec/changes/archive/2026-11-17-openformulieren-intake-through-an-integriq-connection/specs/open-formulieren-intake/spec.md#requirement-the-open-formulieren-connections-account-is-chosen-and-checked-by-an-administrator-req-007
	 */
	#[AuthorizedAdminSetting(IntegriqAdmin::class)]
	public function setConfig(): JSONResponse {
		$submitted = $this->submitted();
		if ($submitted instanceof JSONResponse) {
			return $submitted;
		}

		$warnings = [];
		$refusal = $this->accountRefusal(submitted: $submitted, warnings: $warnings);
		if ($refusal !== null) {
			return $refusal;
		}

		return $this->store(submitted: $submitted, warnings: $warnings, answer: ['scheme' => $submitted->trust['scheme']]);

	}//end setConfig()

	/**
	 * The Open Formulieren connection as the admin form reads it. Never returns the secret.
	 *
	 * @param StoredConsumer $stored     The consumer's trust configuration and account.
	 * @param bool           $configured Whether the consumer exists.
	 *
	 * @return JSONResponse The connection state.
	 *
	 * @spec openspec/changes/archive/2026-11-17-openformulieren-intake-through-an-integriq-connection/tasks.md#task-4
	 */
	protected function configResponse(StoredConsumer $stored, bool $configured): JSONResponse {
		$trust = $stored->trust;

		return new JSONResponse(
			[
				'configured' => $configured,
				'scheme' => (string)($trust['scheme'] ?? OpenFormulierenConnection::DEFAULT_SCHEME),
				'secretConfigured' => ((string)($trust['secret'] ?? '') !== ''),
				'header' => (string)($trust['header'] ?? OpenFormulierenConnection::DEFAULT_HEADER),
				'toleranceSeconds' => (int)($trust['toleranceSeconds'] ?? WebhookSignatureServiceInterface::DEFAULT_TOLERANCE_SECONDS),
				'userId' => $stored->userId,
				'account' => $this->accountState()->describe(userId: $stored->userId),
				'handlerGroup' => $this->groups->describe(groupId: IntakeGroupsInterface::OPEN_FORMULIEREN_HANDLERS),
			]
		);
	}//end configResponse()

	/**
	 * The intake group the chosen account is put in.
	 *
	 * @return string
	 *
	 * @spec openspec/changes/archive/2026-11-17-openformulieren-intake-through-an-integriq-connection/tasks.md#task-4
	 */
	protected function intakeGroup(): string {
		return IntakeGroupsInterface::OPEN_FORMULIEREN_INTAKE;

	}//end intakeGroup()

	/**
	 * The `open-formulieren` consumer type, and its name and description when it is new.
	 *
	 * @return array{authorizationType: string, name: string, description: string, secretKey: string}
	 *
	 * @spec openspec/changes/archive/2026-11-17-openformulieren-intake-through-an-integriq-connection/tasks.md#task-4
	 */
	protected function consumerIdentity(): array {
		return [
			'authorizationType' => OpenFormulierenConnection::AUTHORIZATION_TYPE,
			'name' => 'Open Formulieren',
			'description' => 'Signed submissions of Open Formulieren. Every submission is stored as the account in userId.',
			'secretKey' => 'secret',
		];

	}//end consumerIdentity()

	/**
	 * The translated texts of the Open Formulieren form.
	 *
	 * @param string       $key  Which text.
	 * @param list<string> $args Its arguments.
	 *
	 * @return string
	 *
	 * @spec openspec/changes/archive/2026-11-17-openformulieren-intake-through-an-integriq-connection/tasks.md#task-4
	 */
	protected function text(string $key, array $args=[]): string {
		return match ($key) {
			'saveFailed' => $this->l->t('The Open Formulieren connection was not saved: %s', $args),
			'ambiguous' => $this->l->t('More than one Open Formulieren connection exists. Remove all but one on the Consumers page.'),
			'uncheckedRights' => $this->l->t('The rights of account %s could not be checked. Submissions are refused until they can be.', $args),
			default => $this->l->t('Account %1$s lacks %2$s, which the enabled form mappings write.', $args),
		};

	}//end text()

	/**
	 * The trust and account the request submits, or the 400 answer for an unknown scheme.
	 *
	 * @return SubmittedConnection|JSONResponse
	 */
	private function submitted(): SubmittedConnection|JSONResponse {
		$scheme = (string)$this->request->getParam('scheme', OpenFormulierenConnection::DEFAULT_SCHEME);
		if (in_array($scheme, self::SCHEMES, true) === false) {
			$schemeError = $this->l->t('Unknown signature scheme %s.', [$scheme]);
			return new JSONResponse(
				['errors' => [$schemeError], 'fieldErrors' => ['scheme' => $schemeError]],
				Http::STATUS_BAD_REQUEST
			);
		}

		return new SubmittedConnection(
			trust: $this->submittedTrust(scheme: $scheme),
			userId: trim((string)$this->request->getParam('userId', ''))
		);
	}//end submitted()

	/**
	 * The submitted trust: scheme, secret, header (default when blank) and tolerance (at least 1).
	 *
	 * @param string $scheme The known signature scheme.
	 *
	 * @return array<string, mixed>
	 */
	private function submittedTrust(string $scheme): array {
		$header = trim((string)$this->request->getParam('header', OpenFormulierenConnection::DEFAULT_HEADER));
		if ($header === '') {
			$header = OpenFormulierenConnection::DEFAULT_HEADER;
		}

		return [
			'scheme' => $scheme,
			'secret' => (string)$this->request->getParam('secret', ''),
			'header' => $header,
			'toleranceSeconds' => max(1, (int)$this->request->getParam('toleranceSeconds', WebhookSignatureServiceInterface::DEFAULT_TOLERANCE_SECONDS)),
		];
	}//end submittedTrust()
}//end class
