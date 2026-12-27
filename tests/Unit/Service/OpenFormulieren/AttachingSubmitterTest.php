<?php

/**
 * Tests for AttachingSubmitter.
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
 * @spec openspec/changes/archive/2026-12-08-open-formulieren-attachments-onto-the-case/tasks.md
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\OpenFormulieren;

use OCA\Integriq\Service\OpenFormulieren\AttachingSubmitter;
use OCA\Integriq\Service\OpenFormulieren\AttachmentHandover;
use OCA\Integriq\Service\OpenFormulieren\DestinationSubmitterInterface;
use OCA\Integriq\Service\OpenFormulieren\FetchOpenFormulierenAttachmentsJob;
use OCA\OpenRegister\Exception\FormSubmitRefusedException;
use OCP\BackgroundJob\IJobList;
use OCP\IUser;
use OCP\IUserSession;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * The submit first, then the attachments for the case it created.
 */
#[CoversClass(AttachingSubmitter::class)]
#[UsesClass(AttachmentHandover::class)]
class AttachingSubmitterTest extends TestCase {

	/**
	 * The jobs queued: class and argument.
	 *
	 * @var list<array{0: string, 1: mixed}>
	 */
	private array $queued = [];

	/**
	 * The submitter in front of this destination submitter.
	 *
	 * @param DestinationSubmitterInterface $inner The destination submitter.
	 *
	 * @return AttachingSubmitter
	 */
	private function submitter(DestinationSubmitterInterface $inner): AttachingSubmitter {
		$jobList = $this->createMock(originalClassName: IJobList::class);
		$jobList->method('add')->willReturnCallback(
			function (string $job, mixed $argument): void {
				$this->queued[] = [$job, $argument];
			}
		);
		$account = $this->createMock(originalClassName: IUser::class);
		$account->method('getUID')->willReturn('of-account');
		$session = $this->createMock(originalClassName: IUserSession::class);
		$session->method('getUser')->willReturn($account);

		return new AttachingSubmitter(
			submitter: $inner,
			attachments: new AttachmentHandover(jobList: $jobList, logger: new NullLogger()),
			userSession: $session
		);
	}//end submitter()

	/**
	 * The body is read for the submit, the answer stays OpenRegister's, and
	 * the attachments are queued for the created case as the submit's account.
	 *
	 * @spec openspec/specs/open-formulieren-intake/spec.md#scenario-the-attachments-are-stored-on-the-created-case-after-the-answer
	 * @spec openspec/specs/open-formulieren-intake/spec.md#scenario-an-attachment-that-cannot-be-fetched-does-not-fail-the-submission
	 *
	 * @return void
	 */
	public function testTheCaseIsCreatedThenItsAttachmentsQueued(): void {
		$answer = [
			'reference' => '2026-0042',
			'id' => 'case-1',
			'objects' => [['as' => 'case', 'id' => 'case-1', 'reference' => '2026-0042', 'register' => 'dossiq', 'schema' => 'case']],
		];
		$inner = $this->createMock(originalClassName: DestinationSubmitterInterface::class);
		$inner->expects($this->once())->method('submit')->with('melding', 'of-1', ['onderwerp' => 'x'], 'abc')->willReturn($answer);
		$refs = [['key' => 'bijlage', 'url' => 'https://of.example.nl/files/1', 'filename' => 'foto.jpg']];

		$result = $this->submitter(inner: $inner)->submit(
			body: ['form' => ['slug' => 'melding'], 'submission' => ['uuid' => 'of-1'], 'values' => ['onderwerp' => 'x'], 'attachments' => $refs],
			payloadHash: 'abc'
		);

		$this->assertSame(expected: $answer, actual: $result);
		$this->assertSame(
			expected: [
				[
					FetchOpenFormulierenAttachmentsJob::class,
					['objectId' => 'case-1', 'register' => 'dossiq', 'schema' => 'case', 'actingUserId' => 'of-account', 'attachments' => $refs],
				],
			],
			actual: $this->queued
		);
	}//end testTheCaseIsCreatedThenItsAttachmentsQueued()

	/**
	 * A refused submit queues nothing; a body without attachments neither; a
	 * non-array form or submission reads as empty.
	 *
	 * @return void
	 */
	public function testNothingIsQueuedForARefusalOrWithoutAttachments(): void {
		$refused = $this->createMock(originalClassName: DestinationSubmitterInterface::class);
		$refused->method('submit')->willThrowException(new FormSubmitRefusedException(message: 'no', status: 422, findings: []));
		$body = ['form' => ['slug' => 'melding'], 'attachments' => [['url' => 'https://of.example.nl/1']]];
		try {
			$this->submitter(inner: $refused)->submit(body: $body, payloadHash: 'abc');
			$this->fail(message: 'expected a refusal');
		} catch (FormSubmitRefusedException) {
			// Expected: the refusal passes through.
		}

		$created = $this->createMock(originalClassName: DestinationSubmitterInterface::class);
		$created->expects($this->once())->method('submit')->with('', '', ['z'], 'abc')
			->willReturn(['id' => 'case-1', 'objects' => [['id' => 'case-1', 'register' => 'dossiq', 'schema' => 'case']]]);
		$this->submitter(inner: $created)->submit(body: ['form' => 'x', 'submission' => 'y', 'values' => 'z'], payloadHash: 'abc');

		$this->assertSame(expected: [], actual: $this->queued);
	}//end testNothingIsQueuedForARefusalOrWithoutAttachments()
}//end class
