<?php

/**
 * Unit tests for ScimProvisioningService — a deactivation disables the account
 * and never deletes it, and no password is kept.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Directory
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @spec openspec/changes/archive/2026-10-07-directory-and-group-sync/specs/directory-sync/spec.md
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Directory;

use OCA\Integriq\Directory\DirectorySource;
use OCA\Integriq\Directory\GroupMappingResolver;
use OCA\Integriq\Directory\OpenWorkReporter;
use OCA\Integriq\Directory\PrivilegedAccountGuard;
use OCA\Integriq\Directory\ScimProvisioningService;
use OCA\Integriq\Exception\DirectorySyncRefusalException;
use OCA\OpenRegister\Db\ObjectEntity;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\Group\ISubAdmin;
use OCP\IGroup;
use OCP\IGroupManager;
use OCP\IUser;
use OCP\IUserManager;
use OCP\Security\ISecureRandom;
use OCP\Settings\IManager as ISettingsManager;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * Tests for SCIM provisioning.
 *
 * @spec openspec/changes/archive/2026-10-07-directory-and-group-sync/specs/directory-sync/spec.md#requirement-scim-provisioning-creates-changes-and-deactivates-accounts-req-ds-003
 */
class ScimProvisioningServiceTest extends TestCase {

	/**
	 * @var IUserManager|\PHPUnit\Framework\MockObject\MockObject
	 */
	private $userManager;

	/**
	 * @var IGroupManager|\PHPUnit\Framework\MockObject\MockObject
	 */
	private $groupManager;

	/**
	 * @var ISubAdmin|\PHPUnit\Framework\MockObject\MockObject
	 */
	private $subAdmin;

	/**
	 * @var ISettingsManager|\PHPUnit\Framework\MockObject\MockObject
	 */
	private $settingsManager;

	/**
	 * Build the collaborators every test shares.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		$this->userManager = $this->createMock(IUserManager::class);
		$this->groupManager = $this->createMock(IGroupManager::class);
		$this->subAdmin = $this->createMock(ISubAdmin::class);
		$this->settingsManager = $this->createMock(ISettingsManager::class);
		$this->settingsManager->method('getAllAllowedAdminSettings')->willReturn([]);

	}//end setUp()

	/**
	 * The service under test.
	 *
	 * @param array<int,string> $managedGroups The groups the configured directory
	 *                                         connections declare they manage. An
	 *                                         empty array stands for an instance
	 *                                         with no connection configured at all.
	 * @param LoggerInterface|null $logger    The provisioning logger, or a silent double.
	 *
	 * @return ScimProvisioningService The service.
	 */
	private function service(array $managedGroups = ['vergunningen'], ?LoggerInterface $logger = null): ScimProvisioningService {
		$random = $this->createMock(ISecureRandom::class);
		$random->method('generate')->willReturn('a-throwaway-password');

		return new ScimProvisioningService(
			userManager: $this->userManager,
			groupManager: $this->groupManager,
			secureRandom: $random,
			openWorkReporter: new OpenWorkReporter(
				eventDispatcher: $this->createMock(IEventDispatcher::class),
				logger: $this->createMock(LoggerInterface::class)
			),
			logger: ($logger ?? $this->createMock(LoggerInterface::class)),
			directorySource: $this->directorySource(managedGroups: $managedGroups),
			mappingResolver: $this->mappingResolver(managedGroups: $managedGroups),
			accountGuard: new PrivilegedAccountGuard(
				groupManager: $this->groupManager,
				subAdmin: $this->subAdmin,
				settingsManager: $this->settingsManager,
				logger: $this->createMock(LoggerInterface::class)
			)
		);
	}//end service()

	/**
	 * A DirectorySource answering with one connection, or with none.
	 *
	 * @param array<int,string> $managedGroups Empty means no connection exists.
	 *
	 * @return DirectorySource|\PHPUnit\Framework\MockObject\MockObject The double.
	 */
	private function directorySource(array $managedGroups) {
		$connection = $this->createMock(ObjectEntity::class);
		$connection->method('getObject')->willReturn(['configuration' => []]);

		$source = $this->createMock(DirectorySource::class);
		$connections = [$connection];
		if ($managedGroups === []) {
			$connections = [];
		}

		$source->method('findConnectionsForPolicy')->willReturn($connections);

		return $source;

	}//end directorySource()

	/**
	 * A GroupMappingResolver declaring the given managed groups.
	 *
	 * @param array<int,string> $managedGroups What the connection declares.
	 *
	 * @return GroupMappingResolver|\PHPUnit\Framework\MockObject\MockObject The double.
	 */
	private function mappingResolver(array $managedGroups) {
		$resolver = $this->createMock(GroupMappingResolver::class);
		$resolver->method('managedGroups')->willReturn($managedGroups);

		return $resolver;

	}//end mappingResolver()

	/**
	 * A deactivation disables the account, leaves it present, and deletes
	 * nothing.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/directory-sync/spec.md#scenario-a-leaver-is-deactivated-the-same-day
	 */
	public function testADeactivationDisablesAndNeverDeletes(): void {
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('dana');
		$user->expects($this->once())->method('setEnabled')->with(false);
		$user->expects($this->never())->method('delete');

		$this->userManager->method('get')->willReturn($user);
		$this->groupManager->method('isInGroup')->willReturn(false);

		$report = $this->service()->deactivateUser(userId: 'dana', consumerLabel: 'consumer-1', expectedConsumers: ['dossiq']);

		$this->assertSame(OpenWorkReporter::UNKNOWN, $report['dossiq']);

	}//end testADeactivationDisablesAndNeverDeletes()

	/**
	 * A leaver's deactivation is recorded: the account stays present and the act is logged by account id.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/directory-sync/spec.md#scenario-a-leaver-is-deactivated-the-same-day
	 *
	 * @spec openspec/specs/directory-sync/spec.md#scenario-a-leaver-is-deactivated-the-same-day
	 */
	public function testADeactivationIsRecorded(): void {
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('dana');
		$user->expects($this->once())->method('setEnabled')->with(false);
		$user->expects($this->never())->method('delete');

		$this->userManager->method('get')->willReturn($user);
		$this->groupManager->method('isInGroup')->willReturn(false);

		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects($this->once())->method('info')->with('[Scim] account dana set to inactive');

		$this->service(logger: $logger)->deactivateUser(userId: 'dana', consumerLabel: 'consumer-1');

	}//end testADeactivationIsRecorded()

	/**
	 * An upsert that carries `active: false` disables rather than deletes.
	 *
	 * @return void
	 */
	public function testAnUpsertWithActiveFalseDisables(): void {
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('dana');
		$user->method('isEnabled')->willReturn(false);
		$user->expects($this->once())->method('setEnabled')->with(false);
		$user->expects($this->never())->method('delete');

		$this->userManager->method('get')->willReturn($user);
		$this->userManager->expects($this->never())->method('createUser');
		$this->groupManager->method('getUserGroups')->willReturn([]);
		$this->groupManager->method('isInGroup')->willReturn(false);

		$resource = $this->service()->upsertUser(resource: ['userName' => 'dana', 'active' => false], consumerLabel: 'consumer-1');

		$this->assertSame('dana', $resource['userName']);
		$this->assertFalse($resource['active']);

	}//end testAnUpsertWithActiveFalseDisables()

	/**
	 * An unknown account is created, and the throwaway password is not returned.
	 *
	 * @return void
	 */
	public function testAnUnknownAccountIsCreatedWithoutSurfacingAPassword(): void {
		$created = $this->createMock(IUser::class);
		$created->method('getUID')->willReturn('eva');
		$created->method('isEnabled')->willReturn(true);

		$this->userManager->method('get')->willReturn(null);
		$this->userManager->expects($this->once())->method('createUser')->willReturn($created);
		$this->groupManager->method('getUserGroups')->willReturn([]);
		$this->groupManager->method('isInGroup')->willReturn(false);

		$resource = $this->service()->upsertUser(resource: ['userName' => 'eva'], consumerLabel: 'consumer-1');

		$this->assertSame('eva', $resource['userName']);
		$this->assertStringNotContainsString('a-throwaway-password', (string)json_encode($resource));

	}//end testAnUnknownAccountIsCreatedWithoutSurfacingAPassword()

	/**
	 * A synchronised user is a Nextcloud account: the generated password goes to the account manager and nowhere else,
	 * and neither the upsert nor a later read carries a credential field.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/directory-sync/spec.md#scenario-no-second-account-store
	 */
	public function testASynchronisedUserIsANextcloudAccountWithNoCredentialKept(): void {
		$created = $this->createMock(IUser::class);
		$created->method('getUID')->willReturn('eva');
		$created->method('isEnabled')->willReturn(true);

		$exists = false;
		$this->userManager->method('get')->willReturnCallback(static function () use (&$exists, $created) {
			return ($exists === true ? $created : null);
		});
		$this->userManager->expects($this->once())->method('createUser')->with('eva', 'a-throwaway-password')->willReturnCallback(
			static function () use (&$exists, $created) {
				$exists = true;
				return $created;
			}
		);
		$this->groupManager->method('getUserGroups')->willReturn([]);
		$this->groupManager->method('isInGroup')->willReturn(false);

		$service  = $this->service();
		$upserted = $service->upsertUser(resource: ['userName' => 'eva', 'password' => 'from-the-directory'], consumerLabel: 'consumer-1');
		$read     = $service->getUser(userId: 'eva');

		foreach ([$upserted, $read] as $record) {
			$this->assertSame('eva', $record['userName']);
			$this->assertSame([], preg_grep('/password|secret|credential|hash/i', array_keys($record)), 'The user record names no credential field.');
			$this->assertStringNotContainsString('a-throwaway-password', (string)json_encode($record));
			$this->assertStringNotContainsString('from-the-directory', (string)json_encode($record));
		}
	}//end testASynchronisedUserIsANextcloudAccountWithNoCredentialKept()

	/**
	 * The admin group is refused for every caller, before anything is read,
	 * and the refusal is logged naming the consumer and the group.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/directory-sync/spec.md#scenario-a-consumer-cannot-make-itself-an-administrator
	 *
	 * @spec openspec/specs/directory-sync/spec.md#requirement-scim-must-not-write-the-administrator-group-req-ds-008
	 */
	public function testAConsumerCannotMakeItselfAnAdministrator(): void {
		// The refusal must precede the lookup, so the group is never even resolved
		// and nobody can be added to it.
		$this->groupManager->expects($this->never())->method('get');

		$lines  = [];
		$logger = $this->createMock(LoggerInterface::class);
		$logger->method('warning')->willReturnCallback(
			function (string|\Stringable $message) use (&$lines): void {
				$lines[] = (string)$message;
			}
		);

		try {
			$this->service(logger: $logger)->setGroupMembers(
				groupId: 'admin',
				members: [['value' => 'mallory']],
				consumerLabel: 'consumer-1'
			);
			$this->fail('A write to the admin group must be refused.');
		} catch (DirectorySyncRefusalException $refusal) {
			$this->assertSame('admin', $refusal->getContext()['group']);
		}

		$this->assertCount(1, $lines);
		$this->assertStringContainsString('consumer consumer-1', $lines[0]);
		$this->assertStringContainsString('the group admin', $lines[0]);

	}//end testAConsumerCannotMakeItselfAnAdministrator()

	/**
	 * A reconciling write with an empty member list cannot empty the admin group.
	 *
	 * This is the regression that matters most: setGroupMembers() REMOVES anyone
	 * absent from the incoming list, so a refusal placed after the removal loop
	 * would pass a test that only checked the add path.
	 *
	 * @spec openspec/specs/directory-sync/spec.md#scenario-a-consumer-cannot-empty-the-administrator-group
	 *
	 * @return void
	 *
	 * @spec openspec/specs/directory-sync/spec.md#requirement-scim-must-not-write-the-administrator-group-req-ds-008
	 */
	public function testAConsumerCannotEmptyTheAdministratorGroup(): void {
		$this->groupManager->expects($this->never())->method('get');

		$this->expectException(DirectorySyncRefusalException::class);

		$this->service()->setGroupMembers(groupId: 'admin', members: [], consumerLabel: 'consumer-1');

	}//end testAConsumerCannotEmptyTheAdministratorGroup()

	/**
	 * A group sub-admin is as privileged as `admin`: rewriting their e-mail
	 * address would hand over their password reset, so SCIM refuses it.
	 *
	 * @return void
	 */
	public function testASubAdminAccountIsNotWritable(): void {
		$account = $this->createMock(IUser::class);
		$account->method('getUID')->willReturn('beheerder');
		$this->userManager->method('get')->willReturn($account);
		$this->subAdmin->method('isSubAdmin')->willReturn(true);
		$account->expects($this->never())->method('setEMailAddress');
		$account->expects($this->never())->method('setEnabled');

		$calls = [
			'upsert' => fn () => $this->service()->upsertUser(['userName' => 'beheerder', 'emails' => [['value' => 'x@evil.example']]], 'consumer-1'),
			'deactivate' => fn () => $this->service()->deactivateUser('beheerder', 'consumer-1'),
		];
		foreach ($calls as $label => $call) {
			try {
				$call();
				$this->fail($label . ' must be refused');
			} catch (DirectorySyncRefusalException $refusal) {
				$this->assertSame('beheerder', $refusal->getContext()['user']);
			}
		}

	}//end testASubAdminAccountIsNotWritable()

	/**
	 * The admin refusal outranks the allow-list: declaring it managed changes
	 * nothing.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/directory-sync/spec.md#requirement-scim-must-not-write-the-administrator-group-req-ds-008
	 */
	public function testAdminIsRefusedEvenWhenDeclaredManaged(): void {
		$this->groupManager->expects($this->never())->method('get');

		$this->expectException(DirectorySyncRefusalException::class);

		$this->service(managedGroups: ['admin'])->setGroupMembers(
			groupId: 'admin',
			members: [['value' => 'mallory']],
			consumerLabel: 'consumer-1'
		);

	}//end testAdminIsRefusedEvenWhenDeclaredManaged()

	/**
	 * A consumer cannot disable an administrator through the user route.
	 *
	 * `assertWritableGroup()` guarded the GROUP routes, and the review found the
	 * user routes reach the same privilege by a different door: the resolved
	 * consumer was written to a log line and never consulted, so a valid
	 * consumer key could deactivate `admin` (integriq#2104 review 5264751700,
	 * blocker 3). Asserting `setEnabled` is never reached rather than only that
	 * the exception is thrown, so the guard's ORDERING is under test.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/directory-sync/spec.md#requirement-a-scim-call-is-answered-as-a-named-consumer-req-ds-007
	 */
	public function testAConsumerCannotDeactivateAnAdministrator(): void {
		$user = $this->createMock(IUser::class);
		$user->expects($this->never())->method('setEnabled');
		$user->expects($this->never())->method('delete');

		$this->userManager->method('get')->willReturn($user);
		$this->groupManager->method('isInGroup')->willReturn(true);

		$this->expectException(DirectorySyncRefusalException::class);

		$this->service()->deactivateUser(userId: 'root', consumerLabel: 'consumer-1');

	}//end testAConsumerCannotDeactivateAnAdministrator()

	/**
	 * A consumer cannot rewrite an administrator's e-mail address.
	 *
	 * The e-mail address is the password-reset destination, so an unguarded
	 * `upsertUser()` was an account-takeover path and not merely a data edit.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/directory-sync/spec.md#requirement-a-scim-call-is-answered-as-a-named-consumer-req-ds-007
	 */
	public function testAConsumerCannotRewriteAnAdministratorsEmail(): void {
		$user = $this->createMock(IUser::class);
		$user->expects($this->never())->method('setEMailAddress');
		$user->expects($this->never())->method('setDisplayName');

		$this->userManager->method('get')->willReturn($user);
		$this->groupManager->method('isInGroup')->willReturn(true);

		$this->expectException(DirectorySyncRefusalException::class);

		$this->service()->upsertUser(
			resource: ['userName' => 'root', 'emails' => [['value' => 'mallory@example.org']]],
			consumerLabel: 'consumer-1'
		);

	}//end testAConsumerCannotRewriteAnAdministratorsEmail()

	/**
	 * A caller cannot walk the whole account estate with one `count`.
	 *
	 * SCIM lets the caller name a page size and it was passed to
	 * `IUserManager::search()` unbounded, so one request could return every
	 * display name and e-mail address on the instance.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/directory-sync/spec.md#requirement-scim-provisioning-creates-changes-and-deactivates-accounts-req-ds-003
	 */
	public function testAnUnboundedCountIsCapped(): void {
		$this->userManager->expects($this->once())
			->method('search')
			->with('', 200)
			->willReturn([]);

		$this->service()->listUsers(limit: 100000);

	}//end testAnUnboundedCountIsCapped()

	/**
	 * A page size below the cap is still honoured.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/directory-sync/spec.md#requirement-scim-provisioning-creates-changes-and-deactivates-accounts-req-ds-003
	 *
	 * @spec openspec/specs/directory-sync/spec.md#scenario-a-scim-client-pages-past-the-first-page-2116
	 */
	public function testASmallerPageSizeIsHonoured(): void {
		$this->userManager->expects($this->once())
			->method('search')
			->with('', 25)
			->willReturn([]);

		$this->service()->listUsers(limit: 25);

	}//end testASmallerPageSizeIsHonoured()

	/**
	 * A NEGATIVE count cannot bypass the cap.
	 *
	 * `min($limit, MAX_PAGE_SIZE)` capped the ceiling, which was never the risk —
	 * a caller asking for more than the cap was always going to get the cap. The
	 * direction that works is down: Nextcloud's `Database::fixLimit()` returns
	 * `$limit` only when `is_int($limit) && $limit >= 0` and `null` otherwise,
	 * and `null` means UNBOUNDED, so `?count=-1` restored the whole-estate dump
	 * (integriq#2104 review 5266971176, blocker 1).
	 *
	 * RFC 7644 §3.4.2.4: count is a non-negative integer, a negative value SHALL
	 * be interpreted as 0, and 0 means no resources are returned. So the search
	 * must not be reached at all.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/directory-sync/spec.md#requirement-scim-provisioning-creates-changes-and-deactivates-accounts-req-ds-003
	 *
	 * @spec openspec/specs/directory-sync/spec.md#scenario-a-scim-client-pages-past-the-first-page-2116
	 */
	public function testANegativeCountCannotBypassTheCap(): void {
		$this->userManager->expects($this->never())->method('search');

		$this->assertSame([], $this->service()->listUsers(limit: -1));

	}//end testANegativeCountCannotBypassTheCap()

	/**
	 * The clamp runs ABOVE the exact-filter branch, so both routes agree.
	 *
	 * Every other `listUsers()` case here is unfiltered, so moving the clamp back
	 * below the filter branch left the whole suite green — the assertion that the
	 * two routes now agree lived in a comment and nowhere else (integriq#2104
	 * review 5276350047).
	 *
	 * Asserting the lookup is never reached rather than only the return value, so
	 * the ORDERING is what is under test.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/directory-sync/spec.md#requirement-scim-provisioning-creates-changes-and-deactivates-accounts-req-ds-003
	 */
	public function testAFilteredLookupIsAlsoClamped(): void {
		$this->userManager->expects($this->never())->method('get');

		$this->assertSame([], $this->service()->listUsers(filterUserName: 'alice', limit: -1));

	}//end testAFilteredLookupIsAlsoClamped()

	/**
	 * `listGroups()` caps an unbounded count too.
	 *
	 * The cap shipped on `listUsers()` only, and the sibling route answers with
	 * every group AND its complete membership — the same uid and display-name
	 * estate, plus the group topology (integriq#2104 review 5266971176,
	 * blocker 2).
	 *
	 * @return void
	 *
	 * @spec openspec/specs/directory-sync/spec.md#requirement-scim-provisioning-creates-changes-and-deactivates-accounts-req-ds-003
	 */
	public function testListGroupsCapsAnUnboundedCount(): void {
		$this->groupManager->expects($this->once())
			->method('search')
			->with('', 200)
			->willReturn([]);

		$this->service()->listGroups(limit: 999999);

	}//end testListGroupsCapsAnUnboundedCount()

	/**
	 * A negative count cannot bypass `listGroups()`' cap either.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/directory-sync/spec.md#requirement-scim-provisioning-creates-changes-and-deactivates-accounts-req-ds-003
	 */
	public function testListGroupsRefusesANegativeCount(): void {
		$this->groupManager->expects($this->never())->method('search');

		$this->assertSame([], $this->service()->listGroups(limit: -1));

	}//end testListGroupsRefusesANegativeCount()

	/**
	 * A smaller page size is honoured on the group route as well.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/directory-sync/spec.md#requirement-scim-provisioning-creates-changes-and-deactivates-accounts-req-ds-003
	 */
	public function testListGroupsHonoursASmallerPageSize(): void {
		$this->groupManager->expects($this->once())
			->method('search')
			->with('', 25)
			->willReturn([]);

		$this->service()->listGroups(limit: 25);

	}//end testListGroupsHonoursASmallerPageSize()

	/**
	 * A group answers its COMPLETE membership, deliberately and unbounded.
	 *
	 * This pins a decision rather than guarding an invariant, so it is written to
	 * fail loudly if someone bounds the list without revisiting the reasoning.
	 *
	 * `pageSize()` caps how many groups answer, not how much data, so
	 * `?count=1` returns one group with every member — which on a large group is
	 * the account estate (integriq#2104 review, Wilco). It is not closed by
	 * trimming here: RFC 7643 §4.1.2 makes `Group` the AUTHORITATIVE membership
	 * resource ("group membership changes MUST be applied via the `Group`
	 * Resource") and `User.groups` a derived projection, and `Group.members`
	 * carries `returned: "default"` (§8.7.1, the schema representation). We accept the write side already, so
	 * refusing the read side would leave us conformant in neither direction. The
	 * RFC has pagination for resources and attribute selection, but none for a
	 * multi-valued attribute, so it offers no bound for one large group either.
	 *
	 * The bound is therefore an authorization question — which consumer key may
	 * read this — tracked as ConductionNL/integriq#2112.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/directory-sync/spec.md#requirement-scim-provisioning-creates-changes-and-deactivates-accounts-req-ds-003
	 */
	public function testAGroupsFullMembershipIsReturned(): void {
		$members = [];
		for ($i = 0; $i < 250; $i++) {
			$user = $this->createMock(IUser::class);
			$user->method('getUID')->willReturn('user-' . $i);
			$user->method('getDisplayName')->willReturn('User ' . $i);
			$members[] = $user;
		}

		$group = $this->createMock(IGroup::class);
		$group->method('getGID')->willReturn('everyone');
		$group->method('getDisplayName')->willReturn('Everyone');
		$group->method('getUsers')->willReturn($members);

		// Constrained, not open: `willReturn([$group])` answers any argument, so an
		// assertion on the result count would hold whatever pageSize() did.
		$this->groupManager->expects($this->once())
			->method('search')
			->with('', 1)
			->willReturn([$group]);

		$resources = $this->service()->listGroups(limit: 1);

		$this->assertCount(1, $resources);
		$this->assertCount(
			250,
			$resources[0]['members'],
			'Membership is deliberately unbounded — see the note at the call site and integriq#2112. '
			. 'If you are bounding it, update that reasoning and this test together, do not just relax the count.'
		);

	}//end testAGroupsFullMembershipIsReturned()

	/**
	 * A group no connection declares is refused, and the refusal names it so an
	 * operator can extend the mapping.
	 *
	 * @spec openspec/specs/directory-sync/spec.md#scenario-an-unmanaged-group-is-refused-and-names-itself
	 *
	 * @return void
	 *
	 * @spec openspec/specs/directory-sync/spec.md#requirement-scim-writes-only-the-groups-a-connection-declares-it-manages-req-ds-009
	 */
	public function testAnUnmanagedGroupIsRefusedAndNamed(): void {
		$this->groupManager->expects($this->never())->method('get');

		try {
			$this->service(managedGroups: ['vergunningen'])->setGroupMembers(
				groupId: 'finance',
				members: [['value' => 'dana']],
				consumerLabel: 'consumer-1'
			);
			$this->fail('An unmanaged group must be refused.');
		} catch (DirectorySyncRefusalException $refusal) {
			$context = $refusal->getContext();
			$this->assertSame('finance', $context['group']);
			$this->assertSame('consumer-1', $context['consumer']);
			$this->assertStringContainsString('finance', (string)$context['detail']);
		}

	}//end testAnUnmanagedGroupIsRefusedAndNamed()

	/**
	 * An instance with no directory connection refuses every write rather than
	 * treating an empty union as "no rules".
	 *
	 * @return void
	 *
	 * @spec openspec/specs/directory-sync/spec.md#requirement-scim-writes-only-the-groups-a-connection-declares-it-manages-req-ds-009
	 *
	 * @spec openspec/specs/directory-sync/spec.md#scenario-no-configured-connection-means-no-writable-group
	 */
	public function testNoConfiguredConnectionRefusesEveryWrite(): void {
		$this->groupManager->expects($this->never())->method('get');

		$this->expectException(DirectorySyncRefusalException::class);

		$this->service(managedGroups: [])->setGroupMembers(
			groupId: 'vergunningen',
			members: [['value' => 'dana']],
			consumerLabel: 'consumer-1'
		);

	}//end testNoConfiguredConnectionRefusesEveryWrite()

	/**
	 * A declared managed group still reconciles exactly as it did before.
	 *
	 * @spec openspec/specs/directory-sync/spec.md#scenario-a-managed-group-is-written-normally
	 *
	 * @return void
	 *
	 * @spec openspec/specs/directory-sync/spec.md#requirement-scim-writes-only-the-groups-a-connection-declares-it-manages-req-ds-009
	 */
	public function testAManagedGroupIsWrittenNormally(): void {
		$dana = $this->createMock(IUser::class);
		$dana->method('getUID')->willReturn('dana');

		$group = $this->createMock(IGroup::class);
		$group->method('getUsers')->willReturn([]);
		$group->expects($this->once())->method('addUser')->with($dana);
		$group->expects($this->never())->method('removeUser');

		$this->groupManager->method('get')->with('vergunningen')->willReturn($group);
		$this->userManager->method('get')->willReturn($dana);

		$written = $this->service(managedGroups: ['vergunningen'])->setGroupMembers(
			groupId: 'vergunningen',
			members: [['value' => 'dana']],
			consumerLabel: 'consumer-1'
		);

		$this->assertTrue($written);

	}//end testAManagedGroupIsWrittenNormally()

	/**
	 * A stub account with the given state.
	 *
	 * @param string      $uid         The uid.
	 * @param bool        $enabled     Whether it is enabled.
	 * @param string|null $email       Its email address.
	 * @param string      $displayName Its display name.
	 *
	 * @return IUser&\PHPUnit\Framework\MockObject\MockObject
	 */
	private function account(string $uid, bool $enabled = true, ?string $email = null, string $displayName = ''): IUser {
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn($uid);
		$user->method('isEnabled')->willReturn($enabled);
		$user->method('getEMailAddress')->willReturn($email);
		$user->method('getDisplayName')->willReturn($displayName);

		return $user;
	}//end account()

	/**
	 * A group stub with an id and display name.
	 *
	 * @param string $gid     The group id.
	 * @param string $display The display name.
	 *
	 * @return IGroup&\PHPUnit\Framework\MockObject\MockObject
	 */
	private function namedGroup(string $gid, string $display = ''): IGroup {
		$group = $this->createMock(IGroup::class);
		$group->method('getGID')->willReturn($gid);
		$group->method('getDisplayName')->willReturn($display);

		return $group;
	}//end namedGroup()

	/**
	 * An upsert writes the display name, the first email and an activation,
	 * and answers the account as a SCIM resource with its groups.
	 *
	 * @return void
	 */
	public function testAnUpsertWritesTheProfileAndAnswersTheResource(): void {
		$user = $this->account(uid: 'dana', enabled: true, email: 'dana@gemeente.nl', displayName: 'Dana de Vries');
		$user->expects($this->once())->method('setDisplayName')->with('Dana de Vries');
		$user->expects($this->once())->method('setEMailAddress')->with('dana@gemeente.nl');
		$user->expects($this->once())->method('setEnabled')->with(true);
		$this->userManager->method('get')->willReturn($user);
		$this->groupManager->method('isInGroup')->willReturn(false);
		$this->groupManager->method('getUserGroups')->with($user)->willReturn([$this->namedGroup('vergunningen', 'Vergunningen')]);

		$resource = $this->service()->upsertUser(
			resource: ['userName' => 'dana', 'displayName' => 'Dana de Vries', 'emails' => [['value' => 'dana@gemeente.nl'], ['value' => 'other@x.nl']], 'active' => 1],
			consumerLabel: 'consumer-1'
		);

		$this->assertSame(
			[
				'schemas' => ['urn:ietf:params:scim:schemas:core:2.0:User'],
				'id' => 'dana',
				'userName' => 'dana',
				'displayName' => 'Dana de Vries',
				'active' => true,
				'emails' => [['value' => 'dana@gemeente.nl', 'primary' => true]],
				'groups' => [['value' => 'vergunningen', 'display' => 'Vergunningen']],
			],
			$resource
		);
	}//end testAnUpsertWritesTheProfileAndAnswersTheResource()

	/**
	 * An upsert without profile fields or active leaves the account as it is.
	 *
	 * @return void
	 */
	public function testAnUpsertWithoutFieldsChangesNothing(): void {
		$user = $this->account(uid: 'dana', email: '');
		$user->expects($this->never())->method('setDisplayName');
		$user->expects($this->never())->method('setEMailAddress');
		$user->expects($this->never())->method('setEnabled');
		$this->userManager->method('get')->willReturn($user);
		$this->groupManager->method('isInGroup')->willReturn(false);
		$this->groupManager->method('getUserGroups')->willReturn([]);

		$resource = $this->service()->upsertUser(resource: ['userName' => 'dana'], consumerLabel: 'consumer-1');

		$this->assertSame([], $resource['emails']);
	}//end testAnUpsertWithoutFieldsChangesNothing()

	/**
	 * An account the backend will not create answers an inactive placeholder resource.
	 *
	 * @return void
	 */
	public function testAnAccountTheBackendWillNotCreateAnswersInactive(): void {
		$this->userManager->method('get')->willReturn(null);
		$this->userManager->expects($this->once())->method('createUser')->with('eva', 'a-throwaway-password')->willReturn(false);

		$resource = $this->service()->upsertUser(resource: ['userName' => 'eva', 'displayName' => 'Eva'], consumerLabel: 'consumer-1');

		$this->assertSame(['schemas' => ['urn:ietf:params:scim:schemas:core:2.0:User'], 'id' => 'eva', 'userName' => 'eva', 'active' => false], $resource);
	}//end testAnAccountTheBackendWillNotCreateAnswersInactive()

	/**
	 * Deactivating an unknown account reports nothing.
	 *
	 * @return void
	 */
	public function testDeactivatingAnUnknownAccountReportsNothing(): void {
		$this->userManager->method('get')->willReturn(null);

		$this->assertSame([], $this->service()->deactivateUser(userId: 'ghost', consumerLabel: 'consumer-1', expectedConsumers: ['dossiq']));
	}//end testDeactivatingAnUnknownAccountReportsNothing()

	/**
	 * A user is read by id; an unknown one is null, and a filtered list holds it or nothing.
	 *
	 * @return void
	 */
	public function testGetUserAndAFilteredList(): void {
		$dana = $this->account(uid: 'dana', enabled: false, displayName: 'Dana');
		$this->userManager->method('get')->willReturnMap([['dana', $dana], ['ghost', null]]);
		$this->groupManager->method('getUserGroups')->willReturn([]);
		$this->userManager->expects($this->never())->method('search');

		$this->assertNull($this->service()->getUser('ghost'));
		$this->assertSame(['dana', false], [$this->service()->getUser('dana')['userName'], $this->service()->getUser('dana')['active']]);
		$this->assertSame(['dana'], array_column($this->service()->listUsers(filterUserName: 'dana'), 'userName'));
		$this->assertSame([], $this->service()->listUsers(filterUserName: 'ghost'));
	}//end testGetUserAndAFilteredList()

	/**
	 * A filtered group list keeps only the exact group id the search found.
	 *
	 * @return void
	 */
	public function testAFilteredGroupListKeepsOnlyTheExactGroup(): void {
		$exact = $this->namedGroup('vergunningen', 'Vergunningen');
		$exact->method('getUsers')->willReturn([]);
		$near = $this->namedGroup('vergunningen-archief', 'Archief');
		$near->method('getUsers')->willReturn([]);
		$this->groupManager->method('search')->with('vergunningen')->willReturn([$near, $exact]);

		$groups = $this->service()->listGroups(filterDisplayName: 'vergunningen');

		$this->assertSame(['vergunningen'], array_column($groups, 'id'));
	}//end testAFilteredGroupListKeepsOnlyTheExactGroup()

	/**
	 * Setting the members of a missing group writes nothing and answers false.
	 *
	 * @return void
	 */
	public function testSettingMembersOfAMissingGroupWritesNothing(): void {
		$this->groupManager->method('get')->willReturn(null);
		$this->userManager->expects($this->never())->method('get');

		$this->assertFalse($this->service()->setGroupMembers(groupId: 'vergunningen', members: [['value' => 'dana']], consumerLabel: 'consumer-1'));
	}//end testSettingMembersOfAMissingGroupWritesNothing()

	/**
	 * Setting the members removes those absent, keeps those present, and adds
	 * only known new accounts; empty member values are ignored.
	 *
	 * @return void
	 */
	public function testSettingMembersReconcilesTheGroup(): void {
		$stays = $this->account(uid: 'anja');
		$leaves = $this->account(uid: 'bram');
		$joins = $this->account(uid: 'cees');
		$group = $this->createMock(IGroup::class);
		$group->method('getUsers')->willReturn([$stays, $leaves]);
		$group->expects($this->once())->method('removeUser')->with($leaves);
		$group->expects($this->once())->method('addUser')->with($joins);
		$this->groupManager->method('get')->with('vergunningen')->willReturn($group);
		$this->userManager->method('get')->willReturnMap([['cees', $joins], ['ghost', null]]);

		$written = $this->service()->setGroupMembers(
			groupId: 'vergunningen',
			members: [['value' => 'anja'], ['value' => 'cees'], ['value' => 'ghost'], ['value' => ''], ['display' => 'no value']],
			consumerLabel: 'consumer-1'
		);

		$this->assertTrue($written);
	}//end testSettingMembersReconcilesTheGroup()
}//end class
