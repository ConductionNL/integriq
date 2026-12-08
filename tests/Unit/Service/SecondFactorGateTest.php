<?php

/**
 * Unit tests for SecondFactorGate.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @spec openspec/specs/user-management-and-login/spec.md
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service;

use OCA\Integriq\Service\SecondFactorGate;
use OCP\Authentication\TwoFactorAuth\IRegistry;
use OCP\IConfig;
use OCP\IGroupManager;
use OCP\IUser;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;

/**
 * Which accounts the API login refuses because they have, or must have, a second factor.
 */
class SecondFactorGateTest extends TestCase {

	/**
	 * The cases: provider states (or 'throws'), system settings, the account's groups, expected answer.
	 *
	 * @return array<string, array{0: array<string,bool>|string, 1: array<string,mixed>, 2: list<string>, 3: bool}>
	 */
	public static function cases(): array {
		$on = ['twofactor_enforced' => 'true'];

		return [
			'no provider, no enforcement' => [[], [], [], false],
			'enabled provider' => [['totp' => true], [], [], true],
			'backup codes only' => [['backup_codes' => true, 'totp' => false], [], [], true],
			'disabled provider' => [['totp' => false], [], [], false],
			'registry unreadable fails closed' => ['throws', [], [], true],
			'enforced for everyone' => [[], $on, [], true],
			'enforced as boolean' => [[], ['twofactor_enforced' => true], [], true],
			'enforced, in an enforced group' => [[], $on + ['twofactor_enforced_groups' => ['beheer']], ['beheer'], true],
			'enforced, not in the enforced groups' => [[], $on + ['twofactor_enforced_groups' => ['beheer']], [], false],
			'enforced, in an excluded group' => [[], $on + ['twofactor_enforced_excluded_groups' => ['vrij']], ['vrij'], false],
			'enforced group wins over excluded' => [
				[],
				$on + ['twofactor_enforced_groups' => ['beheer'], 'twofactor_enforced_excluded_groups' => ['vrij']],
				['beheer', 'vrij'],
				true,
			],
		];
	}//end cases()

	/**
	 * Each case gets the expected answer.
	 *
	 * @param array<string,bool>|string $states   The provider states, or 'throws'.
	 * @param array<string,mixed>       $system   The system settings.
	 * @param list<string>              $groups   The account's groups.
	 * @param bool                      $expected Whether the login must be refused.
	 *
	 * @return void
	 */
	#[DataProvider('cases')]
	public function testRequiresSecondFactor(array|string $states, array $system, array $groups, bool $expected): void {
		$registry = $this->createMock(IRegistry::class);
		if ($states === 'throws') {
			$registry->method('getProviderStates')->willThrowException(new RuntimeException('registry down'));
		} else {
			$registry->method('getProviderStates')->willReturn($states);
		}

		$config = $this->createMock(IConfig::class);
		$config->method('getSystemValue')->willReturnCallback(fn (string $key, $default = '') => ($system[$key] ?? $default));

		$groupManager = $this->createMock(IGroupManager::class);
		$groupManager->method('isInGroup')->willReturnCallback(fn (string $uid, string $group) => in_array($group, $groups, true));

		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('jan');

		$gate = new SecondFactorGate($registry, $config, $groupManager, $this->createMock(LoggerInterface::class));

		$this->assertSame($expected, $gate->requiresSecondFactor($user));
	}//end testRequiresSecondFactor()
}//end class
