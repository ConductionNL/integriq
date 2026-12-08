<?php

/**
 * Tests for FetchOpenFormulierenAttachmentsJob.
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

use OCA\Integriq\Exception\DsoConnectionUnavailableException;
use OCA\Integriq\Service\OpenFormulieren\FetchOpenFormulierenAttachmentsJob;
use OCA\Integriq\Service\OpenFormulieren\OpenFormulierenConnection;
use OCA\Integriq\Service\OpenFormulieren\SubmissionAttachmentFetcher;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IUser;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use ReflectionMethod;
use RuntimeException;

/**
 * The job acts as the queued account, and never as no user.
 */
#[CoversClass(FetchOpenFormulierenAttachmentsJob::class)]
class FetchOpenFormulierenAttachmentsJobTest extends TestCase {

	/**
	 * Who the fetcher ran as, per call.
	 *
	 * @var list<string>
	 */
	private array $ranAs = [];

	/**
	 * Run the job's protected run() with this argument.
	 *
	 * @param FetchOpenFormulierenAttachmentsJob $job      The job.
	 * @param mixed                              $argument The queued argument.
	 *
	 * @return void
	 */
	private function runJob(FetchOpenFormulierenAttachmentsJob $job, mixed $argument): void {
		(new ReflectionMethod(objectOrMethod: $job, method: 'run'))->invokeArgs(object: $job, args: [$argument]);
	}//end runJob()

	/**
	 * The job over this fetcher and a connection that knows only `of-account`.
	 *
	 * @param SubmissionAttachmentFetcher $fetcher The fetcher.
	 *
	 * @return FetchOpenFormulierenAttachmentsJob
	 */
	private function job(SubmissionAttachmentFetcher $fetcher): FetchOpenFormulierenAttachmentsJob {
		$account = $this->createMock(originalClassName: IUser::class);
		$account->method('getUID')->willReturn('of-account');
		$connection = $this->getMockBuilder(className: OpenFormulierenConnection::class)->disableOriginalConstructor()->getMock();
		$connection->method('resolveAccount')->willReturnCallback(
			static function (string $userId) use ($account): IUser {
				if ($userId !== 'of-account') {
					throw new DsoConnectionUnavailableException(reason: 'account_unknown', message: 'gone');
				}

				return $account;
			}
		);
		$connection->method('runAs')->willReturnCallback(
			function (IUser $as, callable $operation): mixed {
				$this->ranAs[] = $as->getUID();
				return $operation();
			}
		);

		return new FetchOpenFormulierenAttachmentsJob(
			time: $this->createMock(originalClassName: ITimeFactory::class),
			fetcher: $fetcher,
			connection: $connection,
			logger: new NullLogger()
		);
	}//end job()

	/**
	 * A fetcher mock.
	 *
	 * @return SubmissionAttachmentFetcher&\PHPUnit\Framework\MockObject\MockObject
	 */
	private function fetcher(): SubmissionAttachmentFetcher {
		return $this->getMockBuilder(className: SubmissionAttachmentFetcher::class)->disableOriginalConstructor()->getMock();
	}//end fetcher()

	/**
	 * The attachments are stored onto the queued object, as the queued account.
	 *
	 * @spec openspec/changes/open-formulieren-attachments-onto-the-case/specs/open-formulieren-intake/spec.md#scenario-the-attachments-are-stored-on-the-created-case-after-the-answer
	 *
	 * @return void
	 */
	public function testTheAttachmentsAreStoredAsTheQueuedAccount(): void {
		$refs = [['key' => 'foto', 'url' => 'https://of.example.nl/1', 'filename' => 'foto.jpg']];
		$fetcher = $this->fetcher();
		$fetcher->expects($this->once())->method('storeOnto')->with('case-1', 'dossiq', 'case', $refs)->willReturn([]);

		$this->runJob(
			job: $this->job(fetcher: $fetcher),
			argument: ['objectId' => 'case-1', 'register' => 'dossiq', 'schema' => 'case', 'actingUserId' => 'of-account', 'attachments' => $refs]
		);

		$this->assertSame(expected: ['of-account'], actual: $this->ranAs);
	}//end testTheAttachmentsAreStoredAsTheQueuedAccount()

	/**
	 * Without a usable account, or without an object or refs, nothing runs.
	 *
	 * @return void
	 */
	public function testNothingRunsWithoutAccountObjectOrRefs(): void {
		$fetcher = $this->fetcher();
		$fetcher->expects($this->never())->method('storeOnto');
		$job = $this->job(fetcher: $fetcher);
		$refs = [['url' => 'https://of.example.nl/1']];

		$this->runJob(job: $job, argument: ['objectId' => 'case-1', 'actingUserId' => 'someone-else', 'attachments' => $refs]);
		$this->runJob(job: $job, argument: ['objectId' => 'case-1', 'actingUserId' => '', 'attachments' => $refs]);
		$this->runJob(job: $job, argument: ['objectId' => '', 'actingUserId' => 'of-account', 'attachments' => $refs]);
		$this->runJob(job: $job, argument: ['objectId' => 'case-1', 'actingUserId' => 'of-account', 'attachments' => []]);
		$this->runJob(job: $job, argument: 'not-an-array');

		$this->assertSame(expected: [], actual: $this->ranAs);
	}//end testNothingRunsWithoutAccountObjectOrRefs()

	/**
	 * A fetcher that throws is logged; the job itself does not throw.
	 *
	 * @return void
	 */
	public function testAThrowingFetchDoesNotThrowOutOfTheJob(): void {
		$fetcher = $this->fetcher();
		$fetcher->method('storeOnto')->willThrowException(new RuntimeException(message: 'disk full'));

		$this->runJob(
			job: $this->job(fetcher: $fetcher),
			argument: [
				'objectId' => 'case-1',
				'register' => 'dossiq',
				'schema' => 'case',
				'actingUserId' => 'of-account',
				'attachments' => [['url' => 'https://a']],
			]
		);

		$this->assertSame(expected: ['of-account'], actual: $this->ranAs);
	}//end testAThrowingFetchDoesNotThrowOutOfTheJob()
}//end class
