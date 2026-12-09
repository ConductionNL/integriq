<?php

/**
 * Unit tests for ScimProvisioningService::listUsers() without a filter: every
 * account the user search answers becomes a full SCIM user resource.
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
 * @spec openspec/changes/archive/2026-10-07-directory-and-group-sync/specs/directory-sync/spec.md#requirement-scim-provisioning-creates-changes-and-deactivates-accounts-req-ds-003
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Directory;

use OCA\Integriq\Directory\DirectorySource;
use OCA\Integriq\Directory\GroupMappingResolver;
use OCA\Integriq\Directory\OpenWorkReporter;
use OCA\Integriq\Directory\PrivilegedAccountGuard;
use OCA\Integriq\Directory\ScimProvisioningService;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\IGroup;
use OCP\IGroupManager;
use OCP\IUser;
use OCP\IUserManager;
use OCP\Security\ISecureRandom;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * Tests for the unfiltered SCIM user list.
 */
#[CoversClass(ScimProvisioningService::class)]
#[UsesClass(OpenWorkReporter::class)]
class ScimProvisioningServiceListTest extends TestCase {

	private IUserManager&MockObject $userManager;

	private IGroupManager&MockObject $groupManager;

	/**
	 * Build the collaborators every test shares.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		$this->userManager = $this->createMock(IUserManager::class);
		$this->groupManager = $this->createMock(IGroupManager::class);
	}//end setUp()

	/**
	 * The service under test.
	 *
	 * @return ScimProvisioningService The service.
	 */
	private function service(): ScimProvisioningService {
		return new ScimProvisioningService(
			userManager: $this->userManager,
			groupManager: $this->groupManager,
			secureRandom: $this->createMock(ISecureRandom::class),
			openWorkReporter: new OpenWorkReporter(
				eventDispatcher: $this->createMock(IEventDispatcher::class),
				logger: $this->createMock(LoggerInterface::class)
			),
			logger: $this->createMock(LoggerInterface::class),
			directorySource: $this->createMock(DirectorySource::class),
			mappingResolver: $this->createMock(GroupMappingResolver::class),
			accountGuard: $this->createMock(PrivilegedAccountGuard::class)
		);
	}//end service()

	/**
	 * A stub account.
	 *
	 * @param string      $uid         The uid.
	 * @param bool        $enabled     Whether it is enabled.
	 * @param string|null $email       Its email address.
	 * @param string      $displayName Its display name.
	 *
	 * @return IUser&MockObject The account.
	 */
	private function account(string $uid, bool $enabled, ?string $email, string $displayName): IUser&MockObject {
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn($uid);
		$user->method('isEnabled')->willReturn($enabled);
		$user->method('getEMailAddress')->willReturn($email);
		$user->method('getDisplayName')->willReturn($displayName);

		return $user;
	}//end account()

	/**
	 * Every account the search answers is listed as a resource, with its email and groups.
	 *
	 * @return void
	 */
	public function testEveryAccountTheSearchAnswersIsListedAsAResource(): void {
		$anja = $this->account(uid: 'anja', enabled: true, email: 'anja@example.org', displayName: 'Anja');
		$bram = $this->account(uid: 'bram', enabled: false, email: '', displayName: 'Bram');
		$group = $this->createMock(IGroup::class);
		$group->method('getGID')->willReturn('vergunningen');
		$group->method('getDisplayName')->willReturn('Vergunningen');

		$this->userManager->expects($this->once())->method('search')->with('', 50)->willReturn([$anja, $bram]);
		$this->userManager->expects($this->never())->method('get');
		$this->groupManager->method('getUserGroups')->willReturnCallback(
			static fn (IUser $user): array => ($user->getUID() === 'anja' ? [$group] : [])
		);

		$this->assertSame(
			[
				[
					'schemas' => [ScimProvisioningService::USER_SCHEMA],
					'id' => 'anja',
					'userName' => 'anja',
					'displayName' => 'Anja',
					'active' => true,
					'emails' => [['value' => 'anja@example.org', 'primary' => true]],
					'groups' => [['value' => 'vergunningen', 'display' => 'Vergunningen']],
				],
				[
					'schemas' => [ScimProvisioningService::USER_SCHEMA],
					'id' => 'bram',
					'userName' => 'bram',
					'displayName' => 'Bram',
					'active' => false,
					'emails' => [],
					'groups' => [],
				],
			],
			$this->service()->listUsers(limit: 50)
		);
	}//end testEveryAccountTheSearchAnswersIsListedAsAResource()

	/**
	 * A search that finds nobody lists nothing.
	 *
	 * @return void
	 */
	public function testASearchThatFindsNobodyListsNothing(): void {
		$this->userManager->expects($this->once())->method('search')->with('', 100)->willReturn([]);

		$this->assertSame([], $this->service()->listUsers());
	}//end testASearchThatFindsNobodyListsNothing()
	/**
	 * #2116: a later page asks the account search from its offset.
	 *
	 * @return void
	 */
	public function testALaterPageSearchesFromItsOffset(): void {
		$this->userManager->expects($this->once())->method('search')->with('', 2, 4)->willReturn([]);

		$this->assertSame([], $this->service()->listUsers(limit: 2, offset: 4));
	}//end testALaterPageSearchesFromItsOffset()

	/**
	 * #2116: the account count is every account, or the exact filter's one match.
	 *
	 * @return void
	 */
	public function testTheAccountCountIsEveryMatchNotThePage(): void {
		$this->userManager->method('countUsers')->willReturn(['Database' => 230, 'LDAP' => 12]);
		$this->groupManager->method('getUserGroups')->willReturn([]);
		$this->userManager->method('get')->willReturnCallback(
			fn (string $uid): ?IUser => ($uid === 'anja' ? $this->account(uid: 'anja', enabled: true, email: null, displayName: 'Anja') : null)
		);

		$this->assertSame(242, $this->service()->countUsers());
		$this->assertSame(1, $this->service()->countUsers(filterUserName: 'anja'));
		$this->assertSame(0, $this->service()->countUsers(filterUserName: 'nobody'));
		$this->assertSame([], $this->service()->listUsers(filterUserName: 'anja', offset: 1));
	}//end testTheAccountCountIsEveryMatchNotThePage()

	/**
	 * #2116: groups page from their offset, and an exact filter counts only the exact id.
	 *
	 * @return void
	 */
	public function testGroupsPageAndCountTheExactMatch(): void {
		$make = function (string $gid): IGroup {
			$group = $this->createMock(IGroup::class);
			$group->method('getGID')->willReturn($gid);
			$group->method('getDisplayName')->willReturn($gid);
			$group->method('getUsers')->willReturn([]);
			return $group;
		};
		$this->groupManager->method('search')->willReturnCallback(
			function (string $search, ?int $limit = null, ?int $offset = 0) use ($make): array {
				$all = [$make('admin'), $make('vergunningen'), $make('vergunningen-oud'), $make('zaken')];
				if ($search !== '') {
					$all = array_values(array_filter($all, static fn (IGroup $g): bool => str_contains($g->getGID(), $search)));
				}

				return array_slice($all, (int)$offset, $limit);
			}
		);

		$page = $this->service()->listGroups(limit: 2, offset: 2);
		$this->assertSame(['vergunningen-oud', 'zaken'], array_column($page, 'id'));
		$this->assertSame(4, $this->service()->countGroups());
		$this->assertSame(1, $this->service()->countGroups(filterDisplayName: 'vergunningen'));
		$this->assertSame(['vergunningen'], array_column($this->service()->listGroups(filterDisplayName: 'vergunningen'), 'id'));
		$this->assertSame([], $this->service()->listGroups(filterDisplayName: 'vergunningen', offset: 1));
	}//end testGroupsPageAndCountTheExactMatch()
}//end class
