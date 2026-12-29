<?php

/**
 * Integriq EnsureSyncServiceAccount repair step.
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * The sync flows of the configuration packages write as the service account
 * `integriq-sync`, a member of the group `integriq-sync`. Sibling apps grant
 * that group what a sync needs (dossiq and pipelinq `assign`, planninq's
 * `import_sync_group`). This step makes sure the group and the account exist,
 * and puts the account in that group and in OpenRegister's service-account
 * group, the group an administrator's standing grant may act over.
 *
 * An existing account is never changed apart from a missing group membership.
 * A new account gets a random password that is not stored, printed or logged:
 * nobody signs in as it, flows act as it through OpenRegister's `runAs`. The
 * account stays enabled, because OpenRegister refuses a disabled `runAs`.
 *
 * The step never writes a flow's `runAs`: naming another account there needs a
 * delegation grant, which only an administrator gives.
 *
 * Idempotent and never throws.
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
 * @spec openspec/changes/sync-service-account/specs/sync-service-account/spec.md#requirement-integriq-provides-its-sync-service-account
 */

declare(strict_types=1);

namespace OCA\Integriq\Repair;

use OCA\Integriq\Service\Intake\IntakeGroupsInterface;
use OCP\IAppConfig;
use OCP\IUser;
use OCP\IUserManager;
use OCP\Migration\IOutput;
use OCP\Migration\IRepairStep;
use OCP\Security\ISecureRandom;
use Throwable;

/**
 * Creates the sync service account and its groups when they are missing.
 *
 * @spec openspec/changes/sync-service-account/specs/sync-service-account/spec.md#requirement-integriq-provides-its-sync-service-account
 */
class EnsureSyncServiceAccount implements IRepairStep {

	/**
	 * The uid of the sync service account.
	 */
	public const USER_ID = 'integriq-sync';

	/**
	 * The group sibling apps grant the sync's rights to.
	 */
	public const GROUP_ID = 'integriq-sync';

	/**
	 * The display name a new account gets.
	 */
	public const DISPLAY_NAME = 'Integriq sync';

	/**
	 * OpenRegister's app-config key naming its service-account group.
	 */
	public const SERVICE_GROUP_KEY = 'delegation_service_account_group';

	/**
	 * OpenRegister's service-account group when that key is unset.
	 */
	public const SERVICE_GROUP_DEFAULT = 'service';

	/**
	 * Length of each character-class part of the random password.
	 */
	private const PASSWORD_PART = 16;

	/**
	 * Constructor.
	 *
	 * @param IUserManager          $userManager Finds and creates the account.
	 * @param IntakeGroupsInterface $groups      Creates the groups and enrols the account.
	 * @param ISecureRandom         $random      Generates the unused password.
	 * @param IAppConfig            $appConfig   Reads OpenRegister's service-account group.
	 *
	 * @spec openspec/changes/sync-service-account/specs/sync-service-account/spec.md#requirement-integriq-provides-its-sync-service-account
	 */
	public function __construct(
		private readonly IUserManager $userManager,
		private readonly IntakeGroupsInterface $groups,
		private readonly ISecureRandom $random,
		private readonly IAppConfig $appConfig,
	) {

	}//end __construct()

	/**
	 * The repair step name.
	 *
	 * @return string
	 *
	 * @spec openspec/changes/sync-service-account/specs/sync-service-account/spec.md#requirement-integriq-provides-its-sync-service-account
	 */
	public function getName(): string {
		return 'Create the integriq-sync service account and its groups';

	}//end getName()

	/**
	 * Ensure the account, then its memberships.
	 *
	 * @param IOutput $output The repair output.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/sync-service-account/specs/sync-service-account/spec.md#scenario-a-fresh-install-creates-the-account
	 * @spec openspec/changes/sync-service-account/specs/sync-service-account/spec.md#scenario-an-existing-account-is-left-as-it-is
	 */
	public function run(IOutput $output): void {
		$user = $this->account(output: $output);
		if ($user === null) {
			return;
		}

		foreach ($this->groupIds() as $groupId) {
			$this->enrol(output: $output, groupId: $groupId);
		}

	}//end run()

	/**
	 * Add the account to one group it is not in yet.
	 *
	 * @param IOutput $output  The repair output.
	 * @param string  $groupId The group.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/sync-service-account/specs/sync-service-account/spec.md#scenario-an-existing-account-is-left-as-it-is
	 */
	private function enrol(IOutput $output, string $groupId): void {
		if ($this->groups->isMember(groupId: $groupId, userId: self::USER_ID) === true) {
			return;
		}

		if ($this->groups->enrol(groupId: $groupId, userId: self::USER_ID) === true) {
			$output->info('Added ' . self::USER_ID . ' to group ' . $groupId . '.');
			return;
		}

		$output->warning('Could not add ' . self::USER_ID . ' to group ' . $groupId . '.');

	}//end enrol()

	/**
	 * The existing account, else a new one; null when it cannot be created.
	 *
	 * @param IOutput $output The repair output.
	 *
	 * @return IUser|null The account.
	 *
	 * @spec openspec/changes/sync-service-account/specs/sync-service-account/spec.md#scenario-a-fresh-install-creates-the-account
	 */
	private function account(IOutput $output): ?IUser {
		$user = $this->userManager->get(self::USER_ID);
		if ($user !== null) {
			return $user;
		}

		return $this->create(output: $output);

	}//end account()

	/**
	 * A new account; null when it cannot be created.
	 *
	 * @param IOutput $output The repair output.
	 *
	 * @return IUser|null The account.
	 *
	 * @spec openspec/changes/sync-service-account/specs/sync-service-account/spec.md#scenario-a-fresh-install-creates-the-account
	 */
	private function create(IOutput $output): ?IUser {
		try {
			$created = $this->userManager->createUser(self::USER_ID, $this->password());
		} catch (Throwable $exception) {
			$output->warning('Could not create the ' . self::USER_ID . ' account (' . get_class($exception) . ').');
			return null;
		}

		if ($created === false) {
			$output->warning('Could not create the ' . self::USER_ID . ' account.');
			return null;
		}

		$created->setDisplayName(self::DISPLAY_NAME);
		$output->info('Created the ' . self::USER_ID . ' service account.');

		return $created;

	}//end create()

	/**
	 * The groups the account belongs in: its own and OpenRegister's service-account group.
	 *
	 * @return list<string>
	 *
	 * @spec openspec/changes/sync-service-account/specs/sync-service-account/spec.md#scenario-a-fresh-install-creates-the-account
	 */
	private function groupIds(): array {
		$serviceGroup = trim(
			$this->appConfig->getValueString('openregister', self::SERVICE_GROUP_KEY, self::SERVICE_GROUP_DEFAULT)
		);
		if ($serviceGroup === '') {
			$serviceGroup = self::SERVICE_GROUP_DEFAULT;
		}

		return array_values(array_unique([self::GROUP_ID, $serviceGroup]));

	}//end groupIds()

	/**
	 * A password nobody knows, with every character class a password policy may ask for.
	 *
	 * @return string The password.
	 *
	 * @spec openspec/changes/sync-service-account/specs/sync-service-account/spec.md#scenario-a-fresh-install-creates-the-account
	 */
	private function password(): string {
		return $this->random->generate(self::PASSWORD_PART, ISecureRandom::CHAR_UPPER)
			. $this->random->generate(self::PASSWORD_PART, ISecureRandom::CHAR_LOWER)
			. $this->random->generate(self::PASSWORD_PART, ISecureRandom::CHAR_DIGITS)
			. $this->random->generate(self::PASSWORD_PART, '!@#$%^&*()-_=+');

	}//end password()
}//end class
