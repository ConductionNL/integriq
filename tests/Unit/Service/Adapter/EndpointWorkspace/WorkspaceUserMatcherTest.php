<?php

/**
 * How WorkspaceUserMatcher maps a remote workspace user onto a Nextcloud user.
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\Adapter\EndpointWorkspace;

use OCA\Integriq\Service\Adapter\EndpointWorkspace\WorkspaceUserMatcher;
use OCP\IUser;
use OCP\IUserManager;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * Match on the remote e-mail, and never on a value the transforms emptied.
 */
#[CoversClass(WorkspaceUserMatcher::class)]
final class WorkspaceUserMatcherTest extends TestCase {

	/**
	 * The remote e-mail, lowercased, finds the one user with that address.
	 *
	 * @return void
	 */
	public function testTheRemoteEmailFindsTheUser(): void {
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('jan');
		$user->method('getDisplayName')->willReturn('Jan Jansen');
		$users = $this->createMock(IUserManager::class);
		$users->expects($this->once())->method('getByEmail')->with('jan@gemeente.nl')->willReturn([$user]);

		$match = (new WorkspaceUserMatcher(userManager: $users))->match(
			entry: ['email' => ' Jan@Gemeente.nl ', 'remoteUser' => 'GEMEENTE\\jan'],
			mapping: ['remoteUserAttribute' => 'email', 'transformChain' => ['lowercase']]
		);

		$this->assertSame(['uid' => 'jan', 'displayName' => 'Jan Jansen'], $match);
	}//end testTheRemoteEmailFindsTheUser()

	/**
	 * A value the transforms reduce to nothing matches nobody, and nobody is looked up.
	 *
	 * @return void
	 */
	public function testAValueEmptiedByTheTransformsMatchesNobody(): void {
		$users = $this->createMock(IUserManager::class);
		$users->expects($this->never())->method('get');
		$users->expects($this->never())->method('getByEmail');

		$this->assertNull(
			(new WorkspaceUserMatcher(userManager: $users))->match(
				entry: ['email' => '@gemeente.nl'],
				mapping: ['remoteUserAttribute' => 'email', 'transformChain' => ['strip-domain']]
			)
		);
	}//end testAValueEmptiedByTheTransformsMatchesNobody()

	/**
	 * A session for an account no user matches, or that several users share, is
	 * matched to nobody: the matcher never guesses a user.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/endpoint-workspace-connectors/spec.md#scenario-a-citrix-session-without-a-matching-user-says-so
	 */
	public function testASessionForAnUnknownOrSharedAccountMatchesNobody(): void {
		$first = $this->createMock(IUser::class);
		$second = $this->createMock(IUser::class);
		$users = $this->createMock(IUserManager::class);
		$users->method('get')->with('stranger')->willReturn(null);
		$users->method('getByEmail')->with('shared@gemeente.nl')->willReturn([$first, $second]);
		$matcher = new WorkspaceUserMatcher(userManager: $users);

		$this->assertNull($matcher->match(entry: ['remoteUser' => 'stranger'], mapping: ['remoteUserAttribute' => 'username']));
		$this->assertNull($matcher->match(entry: ['email' => 'shared@gemeente.nl'], mapping: ['remoteUserAttribute' => 'email']));
	}//end testASessionForAnUnknownOrSharedAccountMatchesNobody()
}//end class
