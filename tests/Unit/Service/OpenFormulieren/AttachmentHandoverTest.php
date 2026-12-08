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

use OCA\Integriq\Service\OpenFormulieren\AttachmentHandover;
use OCA\Integriq\Service\OpenFormulieren\FetchOpenFormulierenAttachmentsJob;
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
		$account = $this->createMock(originalClassName: IUser::class);
		$account->method('getUID')->willReturn('of-account');

		return $account;
	}//end account()

	/**
	 * Only array refs are queued, for the first written object.
	 *
	 * @return void
	 */
	public function testTheJobCarriesTheTargetTheAccountAndTheRefs(): void {
		$jobList = $this->createMock(originalClassName: IJobList::class);
		$jobList->expects($this->once())->method('add')->with(
			FetchOpenFormulierenAttachmentsJob::class,
			['objectId' => 'case-1', 'register' => 'dossiq', 'schema' => 'case', 'actingUserId' => 'of-account', 'attachments' => [['url' => 'https://a']]]
		);
		$handover = new AttachmentHandover(jobList: $jobList, logger: new NullLogger());

		$queued = $handover->queue(
			answer: ['id' => 'case-1', 'objects' => [['id' => 'case-1', 'register' => 'dossiq', 'schema' => 'case'], ['id' => 'other']]],
			refs: ['junk', ['url' => 'https://a']],
			account: $this->account()
		);

		$this->assertTrue(condition: $queued);
	}//end testTheJobCarriesTheTargetTheAccountAndTheRefs()

	/**
	 * No refs, no object, or no account: nothing is queued.
	 *
	 * @return void
	 */
	public function testNothingIsQueuedWithoutRefsObjectOrAccount(): void {
		$jobList = $this->createMock(originalClassName: IJobList::class);
		$jobList->expects($this->never())->method('add');
		$handover = new AttachmentHandover(jobList: $jobList, logger: new NullLogger());
		$answer = ['objects' => [['id' => 'case-1', 'register' => 'dossiq', 'schema' => 'case']]];
		$refs = [['url' => 'https://a']];

		$this->assertFalse(condition: $handover->queue(answer: $answer, refs: [], account: $this->account()));
		$this->assertFalse(condition: $handover->queue(answer: ['id' => 'case-1'], refs: $refs, account: $this->account()));
		$this->assertFalse(condition: $handover->queue(answer: $answer, refs: $refs, account: null));
	}//end testNothingIsQueuedWithoutRefsObjectOrAccount()

	/**
	 * A job list that throws is logged and swallowed: the case exists.
	 *
	 * @spec openspec/changes/open-formulieren-attachments-onto-the-case/specs/open-formulieren-intake/spec.md#scenario-the-attachments-are-stored-on-the-created-case-after-the-answer
	 *
	 * @return void
	 */
	public function testAQueueFailureNeverFailsTheSubmit(): void {
		$jobList = $this->createMock(originalClassName: IJobList::class);
		$jobList->method('add')->willThrowException(new RuntimeException(message: 'database gone'));
		$handover = new AttachmentHandover(jobList: $jobList, logger: new NullLogger());

		$queued = $handover->queue(
			answer: ['objects' => [['id' => 'case-1', 'register' => 'dossiq', 'schema' => 'case']]],
			refs: [['url' => 'https://a']],
			account: $this->account()
		);

		$this->assertFalse(condition: $queued);
	}//end testAQueueFailureNeverFailsTheSubmit()
}//end class
