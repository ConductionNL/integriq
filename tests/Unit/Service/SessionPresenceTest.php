<?php

/**
 * Tests for SessionPresence.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git-id>
 *
 * @link https://conduction.nl
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service;

use OCA\Integriq\Service\SessionPresence;
use OCP\IUser;
use OCP\IUserSession;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use RuntimeException;

/**
 * Only a readable session without a user counts as a background call.
 */
final class SessionPresenceTest extends TestCase {
	/**
	 * A session without a user is no session; one with a user is.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/github-app-manifest-flow/specs/github-app-connection/spec.md#requirement-background-jobs-and-the-webhook-use-the-app-credential-without-a-session-req-gha-008
	 */
	public function testAUserMakesTheSessionPresent(): void {
		$presence = new SessionPresence();

		$this->assertFalse(condition: $presence->presentIn(container: $this->container(user: null)));
		$this->assertTrue(condition: $presence->presentIn(container: $this->container(user: $this->createMock(originalClassName: IUser::class))));
	}//end testAUserMakesTheSessionPresent()

	/**
	 * No container, or one that cannot serve the session, counts as a session.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/github-app-manifest-flow/specs/github-app-connection/spec.md#requirement-background-jobs-and-the-webhook-use-the-app-credential-without-a-session-req-gha-008
	 */
	public function testAnUnreadableSessionCountsAsPresent(): void {
		$broken = $this->createMock(originalClassName: ContainerInterface::class);
		$broken->method('get')->willThrowException(new RuntimeException('none'));

		$this->assertTrue(condition: (new SessionPresence())->presentIn(container: null));
		$this->assertTrue(condition: (new SessionPresence())->presentIn(container: $broken));
	}//end testAnUnreadableSessionCountsAsPresent()

	/**
	 * A container whose user session has the given user.
	 *
	 * @param IUser|null $user The signed-in user, or null.
	 *
	 * @return ContainerInterface
	 */
	private function container(?IUser $user): ContainerInterface {
		$session = $this->createMock(originalClassName: IUserSession::class);
		$session->method('getUser')->willReturn($user);
		$container = $this->createMock(originalClassName: ContainerInterface::class);
		$container->method('get')->willReturn($session);

		return $container;
	}//end container()
}//end class
