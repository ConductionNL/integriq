<?php

/**
 * NamedUserScope resolves a uid and runs work through OpenRegister's runAs().
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Command\Integration
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://www.Integriq.nl
 *
 * @spec openspec/changes/archive/2026-11-30-platform-integrations-as-code/specs/integrations-as-code/spec.md#requirement-a-directory-imports-with-a-preview-and-only-when-confirmed-req-iac-003
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Command\Integration;

use OCA\Integriq\Command\Integration\NamedUserScope;
use OCA\OpenRegister\Service\ObjectService as OrObjectService;
use OCP\IUser;
use OCP\IUserManager;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 *
 * @spec openspec/changes/archive/2026-11-30-platform-integrations-as-code/specs/integrations-as-code/spec.md#requirement-a-directory-imports-with-a-preview-and-only-when-confirmed-req-iac-003
 */
#[CoversClass(\OCA\Integriq\Command\Integration\NamedUserScope::class)]
class NamedUserScopeTest extends TestCase {

	/**
	 * A blank uid resolves to nobody without asking the user manager; a uid is trimmed.
	 *
	 * @return void
	 */
	public function testResolveTrimsAndRefusesABlankUid(): void {
		$user        = $this->createMock(originalClassName: IUser::class);
		$userManager = $this->createMock(originalClassName: IUserManager::class);
		$userManager->expects($this->exactly(count: 2))->method('get')->willReturnMap([['admin', $user], ['nobody', null]]);
		$scope = new NamedUserScope(
			userManager: $userManager,
			objectService: $this->createMock(originalClassName: OrObjectService::class)
		);

		$this->assertNull(actual: $scope->resolve(uid: ''));
		$this->assertNull(actual: $scope->resolve(uid: '   '));
		$this->assertSame(expected: $user, actual: $scope->resolve(uid: ' admin '));
		$this->assertNull(actual: $scope->resolve(uid: 'nobody'));

	}//end testResolveTrimsAndRefusesABlankUid()

	/**
	 * The work runs through runAs() for that user and its result comes back.
	 *
	 * @return void
	 */
	public function testRunGoesThroughOpenRegistersRunAs(): void {
		$user          = $this->createMock(originalClassName: IUser::class);
		$objectService = $this->createMock(originalClassName: OrObjectService::class);
		$objectService->expects($this->once())->method('runAs')
			->with($user, $this->isType(type: 'callable'))
			->willReturnCallback(static fn (IUser $user, callable $operation): mixed => $operation());
		$scope = new NamedUserScope(
			userManager: $this->createMock(originalClassName: IUserManager::class),
			objectService: $objectService
		);

		$this->assertSame(expected: 7, actual: $scope->run(user: $user, operation: static fn (): int => 7));

	}//end testRunGoesThroughOpenRegistersRunAs()

}//end class
