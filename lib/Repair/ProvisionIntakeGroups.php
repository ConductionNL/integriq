<?php

/**
 * Integriq ProvisionIntakeGroups repair step.
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * `dso_verzoek` and `openformulieren_submission` (retired by
 * open-formulieren-submits-into-its-case 1.4) carried BSNs. Since
 * bsn-intake-records-access-rules their authorization blocks grant them to
 * four groups only (plus administrators): the intake groups `dso-intake` and
 * `openformulieren-intake`, and the handler groups `dso-behandelaars` and
 * `openformulieren-behandelaars`. Since intake-message-and-verdict-access-rules
 * `intake_message` and `verdict` follow the same pattern with
 * `intakekanalen-intake`, `intakekanalen-behandelaars`, `verdicts-intake` and
 * `verdicts-behandelaars`.
 *
 * This step makes an upgraded instance keep working. It creates the eight
 * groups when they are missing, and puts the account each connection
 * already acts as in its intake group. Without that, the account that stored
 * submissions until now would lose `create` and `update`, and every push would
 * answer 503. It never adds anyone to a handler group: who may read BSNs is
 * an administrator's choice.
 *
 * Idempotent. The consumer reads are engine reads of admin configuration;
 * nothing is written to OpenRegister.
 *
 * @category Repair
 * @package  OCA\Integriq\Repair
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 *
 * @spec openspec/changes/archive/2026-10-07-bsn-intake-records-access-rules/tasks.md#task-3
 */

declare(strict_types=1);

namespace OCA\Integriq\Repair;

use OCA\Integriq\Service\DigitalPost\DigitalPostAccountInterface;
use OCA\Integriq\Service\Portal\PortalConnectionInterface;
use OCA\Integriq\Service\Intake\IntakeGroupsInterface;
use OCA\Integriq\Service\Intake\WebhookProfilesInterface;
use OCA\Integriq\Service\OpenFormulieren\OpenFormulierenConnection;
use OCP\Migration\IOutput;
use OCP\Migration\IRepairStep;
use Psr\Container\ContainerInterface;
use Throwable;

/**
 * Creates the intake and handler groups and enrols the existing intake accounts,
 * and the digital post account in the group its schema grants.
 *
 * @spec openspec/changes/archive/2026-10-07-bsn-intake-records-access-rules/tasks.md#task-3
 * @spec openspec/changes/archive/2026-10-07-digital-post-service-account-and-log-redaction/specs/digital-post-adapter/spec.md#requirement-digital-post-is-stored-as-its-service-account-req-dpa-007
 */
class ProvisionIntakeGroups implements IRepairStep {

	/**
	 * The intake group of each connection type.
	 *
	 * @var array<string, string>
	 */
	private const INTAKE_GROUP_OF = [
		PortalConnectionInterface::AUTHORIZATION_TYPE => IntakeGroupsInterface::DSO_INTAKE,
		OpenFormulierenConnection::AUTHORIZATION_TYPE => IntakeGroupsInterface::OPEN_FORMULIEREN_INTAKE,
		DigitalPostAccountInterface::AUTHORIZATION_TYPE => IntakeGroupsInterface::DIGITAL_POST_SENDERS,
	];

	/**
	 * Constructor.
	 *
	 * @param IntakeGroupsInterface       $groups    Creates the groups and enrols the accounts.
	 * @param ContainerInterface $container Resolves the OpenRegister-backed connection lazily.
	 * @param WebhookProfilesInterface $webhookProfiles The fixed webhook profiles.
	 *
	 * @spec openspec/changes/archive/2026-10-07-bsn-intake-records-access-rules/tasks.md#task-3
	 */
	public function __construct(
		private readonly IntakeGroupsInterface $groups,
		private readonly ContainerInterface $container,
		private readonly WebhookProfilesInterface $webhookProfiles,
	) {

	}//end __construct()

	/**
	 * The repair step name.
	 *
	 * @return string
	 *
	 * @spec openspec/changes/archive/2026-10-07-bsn-intake-records-access-rules/tasks.md#task-3
	 */
	public function getName(): string {
		return 'Create the intake and handler groups for DSO verzoeken, Open Formulieren submissions, intake messages and verdicts, '
			. 'and the digital post group';

	}//end getName()

	/**
	 * Create the groups and enrol each connection's account in its intake group.
	 *
	 * @param IOutput $output The repair output.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-10-07-bsn-intake-records-access-rules/tasks.md#task-3
	 */
	public function run(IOutput $output): void {
		foreach (IntakeGroupsInterface::ALL as $groupId) {
			if ($this->groups->ensure(groupId: $groupId) === null) {
				$output->warning('Could not create group ' . $groupId . '.');
			}
		}

		try {
			$connection = $this->container->get(PortalConnectionInterface::class);
		} catch (Throwable $exception) {
			$output->warning('Intake accounts not enrolled: OpenRegister is not available (' . $exception->getMessage() . ').');
			return;
		}

		foreach ($this->intakeGroupOf() as $type => $groupId) {
			foreach ($connection->findConsumers(authorizationType: $type) as $consumer) {
				$userId = (string)($consumer->getObject()['userId'] ?? '');
				if ($userId === '' || $this->groups->isMember(groupId: $groupId, userId: $userId) === true) {
					continue;
				}

				if ($this->groups->enrol(groupId: $groupId, userId: $userId) === true) {
					$output->info('Added the ' . $type . ' intake account ' . $userId . ' to group ' . $groupId . '.');
				}
			}
		}

	}//end run()

	/**
	 * The intake group of each consumer type: DSO, Open Formulieren, and every
	 * webhook whose schema grants one (the intake channels and the verdicts).
	 *
	 * @return array<string, string>
	 *
	 * @spec openspec/changes/archive/2026-10-07-intake-message-and-verdict-access-rules/specs/intake-access/spec.md#scenario-an-upgraded-instance-keeps-its-webhook-accounts
	 *
	 * @SuppressWarnings(PHPMD.StaticAccess) WebhookProfiles is a static catalogue of constants, as in WebhookConnectionsSettingsController.
	 */
	private function intakeGroupOf(): array {
		$groupOf = self::INTAKE_GROUP_OF;
		foreach ($this->webhookProfiles->profiles() as $profile) {
			if ($profile->intakeGroup !== null) {
				$groupOf[$profile->authorizationType] = $profile->intakeGroup;
			}
		}

		return $groupOf;

	}//end intakeGroupOf()
}//end class
