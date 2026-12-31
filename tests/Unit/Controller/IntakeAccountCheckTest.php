<?php

/**
 * Unit tests for IntakeAccountCheck: the account checks before an intake connection is saved.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Controller
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Controller;

use OCA\Integriq\Controller\IntakeAccountCheck;
use OCA\Integriq\Service\Intake\IntakeGroupsInterface;
use OCA\Integriq\Service\Portal\PortalConnectionInterface;
use OCA\OpenRegister\Db\ObjectEntity;
use OCP\AppFramework\Http;
use OCP\IGroupManager;
use OCP\IL10N;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/**
 * Field refusal, rights probe with temporary enrolment, admin warning and the previous account's withdrawal.
 */
class IntakeAccountCheckTest extends TestCase {

	private PortalConnectionInterface&MockObject $connection;

	private IntakeGroupsInterface&MockObject $groups;

	private IGroupManager&MockObject $groupManager;

	protected function setUp(): void {
		$this->connection = $this->createMock(PortalConnectionInterface::class);
		$this->groups = $this->createMock(IntakeGroupsInterface::class);
		$this->groupManager = $this->createMock(IGroupManager::class);

	}//end setUp()

	/**
	 * The check under test.
	 *
	 * @return IntakeAccountCheck The check.
	 */
	private function check(): IntakeAccountCheck {
		$l = $this->createMock(IL10N::class);
		$l->method('t')->willReturnCallback(static fn (string $text, array $params=[]): string => vsprintf($text, $params));
		return new IntakeAccountCheck(
			connection: $this->connection,
			groups: $this->groups,
			groupManager: $this->groupManager,
			l: $l,
			intakeGroup: 'intake',
		);

	}//end check()

	public function testNoFieldErrorIsNoRefusal(): void {
		$this->assertNull($this->check()->refusal(null));

	}//end testNoFieldErrorIsNoRefusal()

	public function testAFieldErrorIsABadRequestOnUserId(): void {
		$response = $this->check()->refusal('Unknown account');
		$this->assertSame(Http::STATUS_BAD_REQUEST, $response->getStatus());
		$this->assertSame(['errors' => ['Unknown account'], 'fieldErrors' => ['userId' => 'Unknown account']], $response->getData());

	}//end testAFieldErrorIsABadRequestOnUserId()

	public function testANewAccountMissingRightsIsWithdrawnAgain(): void {
		$this->groups->method('isMember')->willReturn(false);
		$this->groups->expects($this->once())->method('enrol')->with('intake', 'bob');
		$this->connection->method('missingRights')->with('bob')->willReturn(['schema:case']);
		$this->groups->expects($this->once())->method('withdraw')->with('intake', 'bob');
		$this->assertSame(['schema:case'], $this->check()->missingRights('bob'));

	}//end testANewAccountMissingRightsIsWithdrawnAgain()

	public function testAnExistingMemberStaysEnrolledEvenWhenRightsAreMissing(): void {
		$this->groups->method('isMember')->willReturn(true);
		$this->connection->method('missingRights')->willReturn(['schema:case']);
		$this->groups->expects($this->never())->method('withdraw');
		$this->assertSame(['schema:case'], $this->check()->missingRights('bob'));

	}//end testAnExistingMemberStaysEnrolledEvenWhenRightsAreMissing()

	public function testANewAccountWithAllRightsStaysEnrolled(): void {
		$this->groups->method('isMember')->willReturn(false);
		$this->groups->expects($this->once())->method('enrol');
		$this->groups->expects($this->never())->method('withdraw');
		$this->connection->method('missingRights')->willReturn([]);
		$this->assertSame([], $this->check()->missingRights('bob'));

	}//end testANewAccountWithAllRightsStaysEnrolled()

	public function testAnAdministratorAccountIsWarnedAbout(): void {
		$this->groupManager->method('isAdmin')->willReturnMap([['admin', true], ['bob', false]]);
		$warnings = ['earlier'];
		$this->check()->warnAdministrator('bob', $warnings);
		$this->assertSame(['earlier'], $warnings);
		$this->check()->warnAdministrator('admin', $warnings);
		$this->assertCount(2, $warnings);
		$this->assertStringContainsString('Account admin is an administrator', $warnings[1]);

	}//end testAnAdministratorAccountIsWarnedAbout()

	public function testThePreviousAccountIsWithdrawnWhenItChanges(): void {
		$consumer = new ObjectEntity();
		$consumer->setObject(['userId' => 'old']);
		$this->groups->expects($this->once())->method('withdraw')->with('intake', 'old');
		$this->check()->withdrawPrevious($consumer, 'new');

	}//end testThePreviousAccountIsWithdrawnWhenItChanges()

	public function testTheSameOrNoPreviousAccountIsLeftAlone(): void {
		$consumer = new ObjectEntity();
		$consumer->setObject(['userId' => 'same']);
		$this->groups->expects($this->never())->method('withdraw');
		$this->check()->withdrawPrevious($consumer, 'same');
		$this->check()->withdrawPrevious(null, 'same');
		$this->check()->withdrawPrevious(new ObjectEntity(), 'same');

	}//end testTheSameOrNoPreviousAccountIsLeftAlone()
}//end class
