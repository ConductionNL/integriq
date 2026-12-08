<?php

/**
 * Tests for AttachmentHandover.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service\OpenFormulieren
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @spec openspec/changes/open-formulieren-attachments-onto-the-case/tasks.md
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\OpenFormulieren;

use OCA\Integriq\BackgroundJob\FetchOpenFormulierenAttachmentsJob;
use OCA\Integriq\Service\OpenFormulieren\AttachmentHandover;
use OCP\BackgroundJob\IJobList;
use OCP\IUser;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use RuntimeException;

/**
 * One job per submission with attachments; a queue failure never fails the submit.
 */
#[CoversClass(AttachmentHandover::class)]
class AttachmentHandoverTest extends TestCase {

	/**
	 * The account the submit ran as.
	 *
	 * @return IUser
	 */
	private function account(): IUser {
		$account = $this->createMock(IUser::class);
		$account->method('getUID')->willReturn('of-account');

		return $account;
	}//end account()

	/**
	 * Only array refs are queued, for the first written object.
	 *
	 * @return void
	 */
	public function testTheJobCarriesTheTargetTheAccountAndTheRefs(): void {
		$jobList = $this->createMock(IJobList::class);
		$jobList->expects($this->once())->method('add')->with(
			FetchOpenFormulierenAttachmentsJob::class,
			['objectId' => 'case-1', 'register' => 'dossiq', 'schema' => 'case', 'actingUserId' => 'of-account', 'attachments' => [['url' => 'https://a']]]
		);

		$queued = (new AttachmentHandover($jobList, new NullLogger()))->queue(
			['id' => 'case-1', 'objects' => [['id' => 'case-1', 'register' => 'dossiq', 'schema' => 'case'], ['id' => 'other']]],
			['junk', ['url' => 'https://a']],
			$this->account()
		);

		$this->assertTrue($queued);
	}//end testTheJobCarriesTheTargetTheAccountAndTheRefs()

	/**
	 * No refs, no object, or no account: nothing is queued.
	 *
	 * @return void
	 */
	public function testNothingIsQueuedWithoutRefsObjectOrAccount(): void {
		$jobList = $this->createMock(IJobList::class);
		$jobList->expects($this->never())->method('add');
		$handover = new AttachmentHandover($jobList, new NullLogger());
		$answer = ['objects' => [['id' => 'case-1', 'register' => 'dossiq', 'schema' => 'case']]];

		$this->assertFalse($handover->queue($answer, [], $this->account()));
		$this->assertFalse($handover->queue(['id' => 'case-1'], [['url' => 'https://a']], $this->account()));
		$this->assertFalse($handover->queue($answer, [['url' => 'https://a']], null));
	}//end testNothingIsQueuedWithoutRefsObjectOrAccount()

	/**
	 * A job list that throws is logged and swallowed: the case exists.
	 *
	 * @spec openspec/changes/open-formulieren-attachments-onto-the-case/specs/open-formulieren-intake/spec.md#scenario-the-attachments-are-stored-on-the-created-case-after-the-answer
	 *
	 * @return void
	 */
	public function testAQueueFailureNeverFailsTheSubmit(): void {
		$jobList = $this->createMock(IJobList::class);
		$jobList->method('add')->willThrowException(new RuntimeException('database gone'));

		$queued = (new AttachmentHandover($jobList, new NullLogger()))->queue(
			['objects' => [['id' => 'case-1', 'register' => 'dossiq', 'schema' => 'case']]],
			[['url' => 'https://a']],
			$this->account()
		);

		$this->assertFalse($queued);
	}//end testAQueueFailureNeverFailsTheSubmit()
}//end class
