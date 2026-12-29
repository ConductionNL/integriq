<?php

/**
 * EnsureSyncServiceAccount: the sync service account and its groups.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Repair
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @spec openspec/changes/sync-service-account/specs/sync-service-account/spec.md#requirement-integriq-provides-its-sync-service-account
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Repair;

use OCA\Integriq\Repair\EnsureSyncServiceAccount;
use OCA\Integriq\Service\Intake\IntakeGroupsInterface;
use OCP\IAppConfig;
use OCP\IUser;
use OCP\IUserManager;
use OCP\Migration\IOutput;
use OCP\Security\ISecureRandom;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * The step creates what is missing and changes nothing else.
 */
#[CoversClass(EnsureSyncServiceAccount::class)]
final class EnsureSyncServiceAccountTest extends TestCase {

	/**
	 * Each part of the generated password; the four parts together are the password.
	 */
	private const PART = 'Pw0rdPart';

	/**
	 * The user manager.
	 *
	 * @var IUserManager&MockObject
	 */
	private IUserManager&MockObject $userManager;

	/**
	 * The groups.
	 *
	 * @var IntakeGroupsInterface&MockObject
	 */
	private IntakeGroupsInterface&MockObject $groups;

	/**
	 * OpenRegister's service-account group, as its app config answers.
	 *
	 * @var string
	 */
	private string $serviceGroup = 'service';

	/**
	 * Group memberships of integriq-sync, by group id.
	 *
	 * @var array<string, bool>
	 */
	private array $memberOf = [];

	/**
	 * Every group the step enrolled the account in.
	 *
	 * @var list<string>
	 */
	private array $enrolled = [];

	/**
	 * Every message the step wrote to the repair output.
	 *
	 * @var list<string>
	 */
	private array $messages = [];

	/**
	 * A fresh world.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();

		$this->userManager = $this->createMock(IUserManager::class);
		$this->groups = $this->createMock(IntakeGroupsInterface::class);
		$this->groups->method('isMember')->willReturnCallback(
			fn (string $groupId, string $userId): bool => $userId === 'integriq-sync' && ($this->memberOf[$groupId] ?? false)
		);
		$this->groups->method('enrol')->willReturnCallback(
			function (string $groupId, string $userId): bool {
				$this->enrolled[] = $groupId . ':' . $userId;
				return true;
			}
		);

	}//end setUp()

	/**
	 * The step over the world.
	 *
	 * @return EnsureSyncServiceAccount The step.
	 */
	private function step(): EnsureSyncServiceAccount {
		$random = $this->createMock(ISecureRandom::class);
		$random->method('generate')->willReturn(self::PART);
		$appConfig = $this->createMock(IAppConfig::class);
		$appConfig->method('getValueString')->willReturnCallback(
			fn (string $app, string $key, string $default): string => $app === 'openregister' && $key === 'delegation_service_account_group'
				? $this->serviceGroup
				: $default
		);

		return new EnsureSyncServiceAccount(userManager: $this->userManager, groups: $this->groups, random: $random, appConfig: $appConfig);

	}//end step()

	/**
	 * A repair output that records every message.
	 *
	 * @return IOutput The output.
	 */
	private function repairOutput(): IOutput {
		$output = $this->createMock(IOutput::class);
		$record = function (string $message): void {
			$this->messages[] = $message;
		};
		$output->method('info')->willReturnCallback($record);
		$output->method('warning')->willReturnCallback($record);

		return $output;

	}//end repairOutput()

	/**
	 * An existing account that fails the test when anything about it is changed.
	 *
	 * @return IUser The account.
	 */
	private function untouchableAccount(): IUser {
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('integriq-sync');
		foreach (['setPassword', 'setDisplayName', 'setEnabled', 'setEMailAddress', 'setSystemEMailAddress', 'setPrimaryEMailAddress', 'setQuota', 'delete'] as $method) {
			$user->expects($this->never())->method($method);
		}

		return $user;

	}//end untouchableAccount()

	/**
	 * Without an account the step creates it with a random password, names it, and enrols
	 * it in its own group and OpenRegister's service-account group. The password is
	 * never in the output.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/sync-service-account/specs/sync-service-account/spec.md#scenario-a-fresh-install-creates-the-account
	 */
	public function testAMissingAccountIsCreatedAndEnrolled(): void {
		$created = $this->createMock(IUser::class);
		$created->expects($this->once())->method('setDisplayName')->with('Integriq sync');
		$created->expects($this->never())->method('setEnabled');
		$this->userManager->method('get')->with('integriq-sync')->willReturn(null);
		$this->userManager->expects($this->once())->method('createUser')
			->with('integriq-sync', str_repeat(self::PART, 4))
			->willReturn($created);

		$this->step()->run($this->repairOutput());

		$this->assertSame(['integriq-sync:integriq-sync', 'service:integriq-sync'], $this->enrolled);
		$this->assertContains('Created the integriq-sync service account.', $this->messages);
		$this->assertPasswordNeverPrinted();

	}//end testAMissingAccountIsCreatedAndEnrolled()

	/**
	 * An existing account in both groups is left exactly as it is: no create, no change, no enrol.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/sync-service-account/specs/sync-service-account/spec.md#scenario-an-existing-account-is-left-as-it-is
	 */
	public function testAnExistingAccountInBothGroupsIsANoOp(): void {
		$this->memberOf = ['integriq-sync' => true, 'service' => true];
		$this->userManager->method('get')->willReturn($this->untouchableAccount());
		$this->userManager->expects($this->never())->method('createUser');

		$this->step()->run($this->repairOutput());

		$this->assertSame([], $this->enrolled);
		$this->assertSame([], $this->messages);

	}//end testAnExistingAccountInBothGroupsIsANoOp()

	/**
	 * An existing account only gains the membership it lacks.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/sync-service-account/specs/sync-service-account/spec.md#scenario-an-existing-account-is-left-as-it-is
	 */
	public function testAnExistingAccountOnlyGainsAMissingGroup(): void {
		$this->memberOf = ['service' => true];
		$this->userManager->method('get')->willReturn($this->untouchableAccount());
		$this->userManager->expects($this->never())->method('createUser');

		$this->step()->run($this->repairOutput());

		$this->assertSame(['integriq-sync:integriq-sync'], $this->enrolled);

	}//end testAnExistingAccountOnlyGainsAMissingGroup()

	/**
	 * OpenRegister's configured service-account group is the one the account joins.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/sync-service-account/specs/sync-service-account/spec.md#scenario-a-fresh-install-creates-the-account
	 */
	public function testTheConfiguredServiceGroupIsUsed(): void {
		$this->serviceGroup = 'robots';
		$this->userManager->method('get')->willReturn($this->untouchableAccount());

		$this->step()->run($this->repairOutput());

		$this->assertSame(['integriq-sync:integriq-sync', 'robots:integriq-sync'], $this->enrolled);

	}//end testTheConfiguredServiceGroupIsUsed()

	/**
	 * An account that cannot be created (a password policy, a read-only backend) is a
	 * warning without the password, and nothing is enrolled.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/sync-service-account/specs/sync-service-account/spec.md#scenario-a-fresh-install-creates-the-account
	 */
	public function testACreateFailureWarnsWithoutThePassword(): void {
		$this->userManager->method('get')->willReturn(null);
		$this->userManager->method('createUser')->willThrowException(new RuntimeException('rejected ' . str_repeat(self::PART, 4)));

		$this->step()->run($this->repairOutput());

		$this->assertSame([], $this->enrolled);
		$this->assertSame(['Could not create the integriq-sync account (RuntimeException).'], $this->messages);
		$this->assertPasswordNeverPrinted();

	}//end testACreateFailureWarnsWithoutThePassword()

	/**
	 * The step names itself.
	 *
	 * @return void
	 */
	public function testTheStepNamesWhatItDoes(): void {
		$this->assertSame('Create the integriq-sync service account and its groups', $this->step()->getName());

	}//end testTheStepNamesWhatItDoes()

	/**
	 * No output message holds any part of the password.
	 *
	 * @return void
	 */
	private function assertPasswordNeverPrinted(): void {
		foreach ($this->messages as $message) {
			$this->assertStringNotContainsString(self::PART, $message);
		}

	}//end assertPasswordNeverPrinted()
}//end class
