<?php

/**
 * Unit tests for DeveloperPortalAccess: the developer group comes from app
 * config (trimmed, blank falls back to the default), membership is checked
 * against that group, and the member count is reported only when the group
 * exists and counts as an integer.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service;

use OCA\Integriq\Service\DeveloperPortalAccess;
use OCP\IAppConfig;
use OCP\IGroup;
use OCP\IGroupManager;
use OCP\IUser;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * Developer-portal group membership.
 */
#[CoversClass(DeveloperPortalAccess::class)]
final class DeveloperPortalAccessTest extends TestCase {

	/**
	 * App config answering `$value` for the developer-group key.
	 *
	 * @param string $value The configured group.
	 *
	 * @return IAppConfig
	 */
	private function config(string $value): IAppConfig {
		$config = $this->createMock(IAppConfig::class);
		$config->method('getValueString')
			->with('integriq', DeveloperPortalAccess::CONFIG_KEY, DeveloperPortalAccess::DEFAULT_GROUP)
			->willReturn($value);

		return $config;
	}//end config()

	/**
	 * The configured group is trimmed; a blank one falls back to the default.
	 *
	 * @return void
	 */
	public function testGroupIsTrimmedAndBlankFallsBack(): void {
		$groups = $this->createMock(IGroupManager::class);

		$this->assertSame('devs', (new DeveloperPortalAccess($this->config('  devs '), $groups))->group());
		$this->assertSame('integriq-developers', (new DeveloperPortalAccess($this->config('   '), $groups))->group());
	}//end testGroupIsTrimmedAndBlankFallsBack()

	/**
	 * Membership is checked for the user's uid against the configured group.
	 *
	 * @return void
	 */
	public function testIsDeveloperChecksConfiguredGroup(): void {
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('alice');
		$groups = $this->createMock(IGroupManager::class);
		$groups->expects($this->exactly(2))
			->method('isInGroup')
			->with('alice', 'devs')
			->willReturnOnConsecutiveCalls(true, false);

		$access = new DeveloperPortalAccess($this->config('devs'), $groups);
		$this->assertTrue($access->isDeveloper($user));
		$this->assertFalse($access->isDeveloper($user));
	}//end testIsDeveloperChecksConfiguredGroup()

	/**
	 * A missing group has no count; an existing one reports its member count.
	 *
	 * @return void
	 */
	public function testMemberCount(): void {
		$group = $this->createMock(IGroup::class);
		$group->method('count')->willReturn(7);
		$groups = $this->createMock(IGroupManager::class);
		$groups->method('get')->willReturnCallback(static fn (string $gid): ?IGroup => $gid === 'devs' ? $group : null);

		$this->assertSame(7, (new DeveloperPortalAccess($this->config('devs'), $groups))->memberCount());
		$this->assertNull((new DeveloperPortalAccess($this->config('other'), $groups))->memberCount());
	}//end testMemberCount()

	/**
	 * A backend that cannot count (count() answers false) reports no count.
	 *
	 * @return void
	 */
	public function testMemberCountUnavailableIsNull(): void {
		$group = $this->createMock(IGroup::class);
		$group->method('count')->willReturn(false);
		$groups = $this->createMock(IGroupManager::class);
		$groups->method('get')->willReturn($group);

		$this->assertNull((new DeveloperPortalAccess($this->config('devs'), $groups))->memberCount());
	}//end testMemberCountUnavailableIsNull()
}//end class
