<?php

/**
 * IntakeConnectionSettingsController
 *
 * The part the admin forms of the intake connections share: the DSO
 * connection (`dso-stam`) and the Open Formulieren connection
 * (`open-formulieren`). Each is one consumer holding a signature trust and the
 * Nextcloud account the intake acts as. Reading, saving, the 409 for more than
 * one consumer and the account checks are the same for both; the trust fields
 * and the wording differ and stay in the subclasses.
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
 * @spec openspec/changes/archive/2026-11-23-dso-intake-through-an-integriq-connection/tasks.md#task-4
 * @spec openspec/changes/archive/2026-11-17-openformulieren-intake-through-an-integriq-connection/tasks.md#task-4
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Controller;

use OCA\Integriq\Exception\DsoConnectionUnavailableException;
use OCA\Integriq\Kernel\AppIdentity;
use OCA\Integriq\Service\Intake\IntakeGroupsInterface;
use OCA\Integriq\Service\OpenFormulieren\OpenFormulierenConnection;
use OCA\Integriq\Service\Portal\PortalConnectionInterface;
use OCA\OpenRegister\Db\ObjectEntity;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IGroupManager;
use OCP\IL10N;
use OCP\IRequest;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Shared admin form logic of the intake connections.
 *
 * @spec openspec/changes/archive/2026-11-23-dso-intake-through-an-integriq-connection/specs/dso-omgevingsloket/spec.md#requirement-the-dso-connections-account-is-chosen-and-checked-by-an-administrator-req-dso-071
 * @spec openspec/changes/archive/2026-11-17-openformulieren-intake-through-an-integriq-connection/specs/open-formulieren-intake/spec.md#requirement-the-open-formulieren-connections-account-is-chosen-and-checked-by-an-administrator-req-007
 *
 * @SuppressWarnings(PHPMD.CouplingBetweenObjects) the connection, its group helpers, the admin check,
 * l10n, logger and the HTTP and OpenRegister types it answers with.
 */
abstract class IntakeConnectionSettingsController extends Controller {
	/**
	 * Constructor.
	 *
	 * @param IRequest                                            $request      The request.
	 * @param PortalConnectionInterface|OpenFormulierenConnection $connection   Finds, checks and saves the consumer.
	 * @param IGroupManager                                       $groupManager Tells an administrator account apart.
	 * @param IntakeGroupsInterface                               $groups       Puts the chosen account in the intake group.
	 * @param IL10N                                               $l            Field errors and warnings.
	 * @param LoggerInterface                                     $logger       Diagnostics.
	 */
	public function __construct(
		IRequest $request,
		protected readonly PortalConnectionInterface|OpenFormulierenConnection $connection,
		protected readonly IGroupManager $groupManager,
		protected readonly IntakeGroupsInterface $groups,
		protected readonly IL10N $l,
		protected readonly LoggerInterface $logger,
	) {
		parent::__construct(appName: AppIdentity::APP_ID, request: $request);

	}//end __construct()

	/**
	 * The intake group the chosen account is put in.
	 *
	 * @return string
	 *
	 * @spec openspec/changes/archive/2026-11-23-dso-intake-through-an-integriq-connection/tasks.md#task-4
	 */
	abstract protected function intakeGroup(): string;

	/**
	 * The consumer type and its name and description when it is new.
	 *
	 * @return array{authorizationType: string, name: string, description: string, secretKey: string}
	 *
	 * @spec openspec/changes/archive/2026-11-23-dso-intake-through-an-integriq-connection/tasks.md#task-4
	 */
	abstract protected function consumerIdentity(): array;

	/**
	 * The translated texts of the form: saveFailed (%s = reason), ambiguous,
	 * uncheckedRights (%s = uid) and missingRights (%1$s = uid, %2$s = rights).
	 *
	 * @param string       $key  Which text.
	 * @param list<string> $args Its arguments.
	 *
	 * @return string
	 *
	 * @spec openspec/changes/archive/2026-11-23-dso-intake-through-an-integriq-connection/tasks.md#task-4
	 */
	abstract protected function text(string $key, array $args=[]): string;

	/**
	 * Read the connection. Never returns the secret.
	 *
	 * @return JSONResponse The connection state, or the 409 answer when more than one consumer exists.
	 *
	 * @spec openspec/changes/archive/2026-11-23-dso-intake-through-an-integriq-connection/tasks.md#task-4
	 * @spec openspec/specs/open-formulieren-intake/spec.md#requirement-the-open-formulieren-account-must-hold-create-on-each-active-mappings-destination-schema-req-011
	 */
	protected function readConfig(): JSONResponse {
		try {
			$consumer = $this->connection->findConsumer();
		} catch (DsoConnectionUnavailableException) {
			return $this->ambiguous();
		}

		return $this->configResponse(stored: new StoredConsumer(consumer: $consumer), configured: ($consumer !== null));

	}//end readConfig()

	/**
	 * The connection as the admin form reads it. Never returns the secret.
	 *
	 * @param StoredConsumer $stored     The consumer's trust and account.
	 * @param bool           $configured Whether the consumer exists.
	 *
	 * @return JSONResponse
	 *
	 * @spec openspec/changes/archive/2026-11-23-dso-intake-through-an-integriq-connection/tasks.md#task-4
	 */
	abstract protected function configResponse(StoredConsumer $stored, bool $configured): JSONResponse;

	/**
	 * Save the submitted connection and answer with it.
	 *
	 * @param SubmittedConnection  $submitted The submitted trust and account.
	 * @param list<string>         $warnings  The warnings so far.
	 * @param array<string, mixed> $answer    The trust fields to echo back.
	 *
	 * @return JSONResponse The saved state, or the 409 or 400 answer.
	 *
	 * @spec openspec/changes/archive/2026-11-23-dso-intake-through-an-integriq-connection/tasks.md#task-4
	 */
	protected function store(SubmittedConnection $submitted, array $warnings, array $answer): JSONResponse {
		$failure = $this->save(submitted: $submitted);
		if ($failure !== null) {
			return $failure;
		}

		return new JSONResponse(
			array_merge(
				$answer,
				[
					'userId' => $submitted->userId,
					'account' => $this->accountState()->describe(userId: $submitted->userId),
					'warnings' => $warnings,
				]
			)
		);

	}//end store()

	/**
	 * The 400 answer for a chosen account that may not be the intake account, or null.
	 *
	 * @param SubmittedConnection $submitted The submitted trust and account.
	 * @param list<string>        $warnings  Collects non-blocking warnings.
	 *
	 * @return JSONResponse|null
	 *
	 * @spec openspec/changes/archive/2026-11-23-dso-intake-through-an-integriq-connection/tasks.md#task-4
	 */
	protected function accountRefusal(SubmittedConnection $submitted, array &$warnings): ?JSONResponse {
		if ($submitted->userId === '') {
			return null;
		}

		return $this->accountCheck()->refusal(fieldError: $this->accountError(userId: $submitted->userId, warnings: $warnings));

	}//end accountRefusal()

	/**
	 * The state of the connection's account.
	 *
	 * @return IntakeAccountState
	 *
	 * @spec openspec/changes/archive/2026-11-23-dso-intake-through-an-integriq-connection/tasks.md#task-4
	 */
	protected function accountState(): IntakeAccountState {
		return new IntakeAccountState(connection: $this->connection, l: $this->l);

	}//end accountState()

	/**
	 * Save the consumer, creating it when there is none, and release the previous account.
	 *
	 * @param SubmittedConnection $submitted The submitted trust and account.
	 *
	 * @return JSONResponse|null The 409 or 400 answer when it was not saved, or null.
	 */
	private function save(SubmittedConnection $submitted): ?JSONResponse {
		try {
			$consumer = $this->connection->findConsumer();
		} catch (DsoConnectionUnavailableException) {
			return $this->ambiguous();
		}

		try {
			$this->connection->saveConsumer(data: $this->consumerData(consumer: $consumer, submitted: $submitted), uuid: $consumer?->getUuid());
		} catch (Throwable $exception) {
			$this->logger->error(
				'['.static::class.'] the connection was not saved',
				['exception' => $exception->getMessage()]
			);
			return new JSONResponse(
				['errors' => [$this->text(key: 'saveFailed', args: [$exception->getMessage()])]],
				Http::STATUS_BAD_REQUEST
			);
		}

		$this->accountCheck()->withdrawPrevious(consumer: $consumer, userId: $submitted->userId);
		return null;

	}//end save()

	/**
	 * The checks on the connection's account.
	 *
	 * @return IntakeAccountCheck
	 */
	private function accountCheck(): IntakeAccountCheck {
		return new IntakeAccountCheck(
			connection: $this->connection,
			groups: $this->groups,
			groupManager: $this->groupManager,
			l: $this->l,
			intakeGroup: $this->intakeGroup()
		);

	}//end accountCheck()

	/**
	 * The consumer data to save. A blank submitted secret keeps the stored one,
	 * so the form can save other fields without re-typing (and re-exposing) it.
	 *
	 * @param ObjectEntity|null   $consumer  The existing consumer, or null for a new one.
	 * @param SubmittedConnection $submitted The submitted trust and account.
	 *
	 * @return array<string, mixed> The consumer data.
	 */
	private function consumerData(?ObjectEntity $consumer, SubmittedConnection $submitted): array {
		$identity = $this->consumerIdentity();
		$secretKey = $identity['secretKey'];
		$trust = $submitted->trust;
		$data = ['name' => $identity['name'], 'description' => $identity['description']];
		if ($consumer !== null) {
			$data = $consumer->getObject();
		}

		if ($trust[$secretKey] === '') {
			$trust[$secretKey] = (string)(((array)($data['authorizationConfiguration'] ?? []))[$secretKey] ?? '');
		}

		$data['authorizationType'] = $identity['authorizationType'];
		$data['authorizationConfiguration'] = $trust;
		$data['userId'] = $submitted->userId;

		return $data;

	}//end consumerData()

	/**
	 * The 409 answer when more than one consumer exists.
	 *
	 * @return JSONResponse
	 */
	private function ambiguous(): JSONResponse {
		return new JSONResponse(['errors' => [$this->text(key: 'ambiguous')]], Http::STATUS_CONFLICT);

	}//end ambiguous()

	/**
	 * Why the account cannot be the intake account, or null when it can.
	 *
	 * @param string       $userId   The chosen uid.
	 * @param list<string> $warnings Collects non-blocking warnings.
	 *
	 * @return string|null The field error, or null.
	 *
	 * @spec openspec/changes/archive/2026-11-23-dso-intake-through-an-integriq-connection/specs/dso-omgevingsloket/spec.md#scenario-an-account-without-rights-is-refused
	 */
	private function accountError(string $userId, array &$warnings): ?string {
		$unresolvable = $this->accountState()->unresolvable(userId: $userId);
		if ($unresolvable !== null) {
			return $unresolvable;
		}

		$missing = $this->accountCheck()->missingRights(userId: $userId);
		if ($missing === null) {
			$warnings[] = $this->text(key: 'uncheckedRights', args: [$userId]);
		} elseif ($missing !== []) {
			return $this->text(key: 'missingRights', args: [$userId, implode(', ', $missing)]);
		}

		$this->accountCheck()->warnAdministrator(userId: $userId, warnings: $warnings);

		return null;

	}//end accountError()
}//end class
