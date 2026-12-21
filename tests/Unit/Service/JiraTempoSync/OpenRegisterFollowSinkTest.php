<?php

/**
 * The follow sink over OpenRegister's follows port.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service\JiraTempoSync
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git_id>
 *
 * @link https://www.Integriq.nl
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

namespace OCA\Integriq\Tests\Unit\Service\JiraTempoSync;

use OCA\Integriq\Service\JiraTempoSync\OpenRegisterFollowSink;
use OCA\OpenRegister\Kernel\Contracts\Notifications\ObjectFollowsInterface;
use OCP\IUserManager;
use PHPUnit\Framework\TestCase;

/**
 * REQ-JTS-015: a follow is stored once, on the case's register and schema, never for an unknown user.
 *
 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-jira-watchers-follow-the-case-req-jts-015
 */
class OpenRegisterFollowSinkTest extends TestCase {
	/**
	 * The case every test follows.
	 */
	private const CASE = ['register' => 'dossiq', 'schema' => 'case', 'id' => 'case-uuid'];

	/**
	 * A new follow is stored with the default notify switch.
	 *
	 * @return void
	 */
	public function testANewFollowIsStored(): void {
		$follows = $this->createMock(originalClassName: ObjectFollowsInterface::class);
		$follows->method('isFollowing')->willReturn(false);
		$follows->expects($this->once())->method('restoreFollow')->with(
			'alice',
			['objectUuid' => 'case-uuid', 'register' => 'dossiq', 'schema' => 'case', 'notify' => null]
		);

		self::assertSame(expected: 'followed', actual: $this->sink(follows: $follows, exists: true)->follow(case: self::CASE, userId: 'alice'));
	}//end testANewFollowIsStored()

	/**
	 * An existing follow is left as it is, so a quiet follow stays quiet.
	 *
	 * @return void
	 */
	public function testAnExistingFollowIsLeftAlone(): void {
		$follows = $this->createMock(originalClassName: ObjectFollowsInterface::class);
		$follows->method('isFollowing')->with('alice', 'case-uuid')->willReturn(true);
		$follows->expects($this->never())->method('restoreFollow');

		$sink = $this->sink(follows: $follows, exists: true);

		self::assertSame(expected: 'present', actual: $sink->follow(case: self::CASE, userId: 'alice'));
		self::assertTrue($sink->follows(caseUuid: 'case-uuid', userId: 'alice'));
	}//end testAnExistingFollowIsLeftAlone()

	/**
	 * A user Nextcloud does not know follows nothing.
	 *
	 * @return void
	 */
	public function testAnUnknownUserIsRefused(): void {
		$follows = $this->createMock(originalClassName: ObjectFollowsInterface::class);
		$follows->expects($this->never())->method('restoreFollow');

		self::assertSame(expected: 'refused', actual: $this->sink(follows: $follows, exists: false)->follow(case: self::CASE, userId: 'ghost'));
	}//end testAnUnknownUserIsRefused()

	/**
	 * The sink under test.
	 *
	 * @param ObjectFollowsInterface $follows The follows port.
	 * @param bool                   $exists  Whether the user exists.
	 *
	 * @return OpenRegisterFollowSink The sink.
	 */
	private function sink(ObjectFollowsInterface $follows, bool $exists): OpenRegisterFollowSink {
		$users = $this->createMock(originalClassName: IUserManager::class);
		$users->method('userExists')->willReturn($exists);

		return new OpenRegisterFollowSink(follows: $follows, users: $users);
	}//end sink()
}//end class
