<?php

/**
 * Unit tests for NoteIdsMigration: existing synced notes hand their comment ids to contracts.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Command\ContractIds
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Command\ContractIds;

use OCA\Integriq\Command\ContractIds\NoteIdsMigration;
use OCA\Integriq\Service\SynchronizationContractService;
use OCA\Integriq\Service\SynchronizationContractServiceInterface;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Kernel\Contracts\Notes\NoteReaderInterface;
use OCA\OpenRegister\Kernel\Contracts\Notes\NoteWriterInterface;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectNotesQuery;
use OCA\OpenRegister\Service\ObjectService as OrObjectService;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * A dry run only counts; an apply claims each comment's contract and unlinks the note; other notes stay.
 *
 * @spec openspec/changes/notes-by-contract/specs/integrations/spec.md#scenario-existing-notes-are-moved
 */
final class NoteIdsMigrationTest extends TestCase {

	private const CASE_UUID = '11111111-1111-4111-8111-111111111111';

	/**
	 * @var OrObjectService&MockObject
	 */
	private OrObjectService $objects;

	/**
	 * @var NoteReaderInterface&MockObject
	 */
	private NoteReaderInterface $reader;

	/**
	 * @var NoteWriterInterface&MockObject
	 */
	private NoteWriterInterface $writer;

	/**
	 * @var SynchronizationContractServiceInterface&MockObject
	 */
	private SynchronizationContractServiceInterface $contracts;

	/**
	 * Mocks with one case on dossiq and nothing on pipelinq.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		$case = $this->createMock(ObjectEntity::class);
		$case->method('getUuid')->willReturn(self::CASE_UUID);
		$this->objects = $this->createMock(OrObjectService::class);
		$this->objects->method('findAll')->willReturnCallback(
			static function (array $config) use ($case): array {
				if ($config['filters']['register'] === 'dossiq' && $config['offset'] === 0) {
					return ['results' => [$case]];
				}

				return ['results' => []];
			}
		);
		$this->reader = $this->createMock(NoteReaderInterface::class);
		$this->writer = $this->createMock(NoteWriterInterface::class);
		$this->contracts = $this->createMock(SynchronizationContractServiceInterface::class);
	}//end setUp()

	/**
	 * The migration under test.
	 *
	 * @return NoteIdsMigration
	 */
	private function migration(): NoteIdsMigration {
		return new NoteIdsMigration(
			objects: $this->objects,
			noteReader: $this->reader,
			noteWriter: $this->writer,
			contracts: $this->contracts,
			logger: new NullLogger()
		);
	}//end migration()

	/**
	 * The case's notes: a Jira comment part, a GitHub comment, a note written here, and one with an id of no known source.
	 *
	 * @return list<array<string, mixed>>
	 */
	private static function notes(): array {
		return [
			[
				'id'         => 41,
				'message'    => 'From Jira',
				'externalId' => '10001#2',
				'sourceLink' => [
					'system'     => 'jira',
					'externalId' => '10001#2',
					'metadata'   => ['originalAuthor' => 'A. Person', 'originalAuthorId' => 'acc-1'],
				],
			],
			[
				'id'         => 42,
				'message'    => 'From GitHub',
				'externalId' => '987',
				'sourceLink' => [
					'system'   => 'github',
					'url'      => 'https://github.com/o/r/issues/7#issuecomment-987',
					'metadata' => ['githubLogin' => 'octo'],
				],
			],
			['id' => 43, 'message' => 'Written here'],
			['id' => 44, 'message' => 'Elsewhere', 'externalId' => 'x-1', 'sourceLink' => ['system' => 'mail']],
		];
	}//end notes()

	/**
	 * The reader answers the case's notes on the first page only.
	 *
	 * @return void
	 */
	private function caseHasNotes(): void {
		$this->reader->method('listNotes')->willReturnCallback(
			static function (ObjectNotesQuery $query): array {
				if ($query->objectUuid === self::CASE_UUID && $query->page->offset === 0) {
					return self::notes();
				}

				return [];
			}
		);
	}//end caseHasNotes()

	/**
	 * A Jira note gets a jira-comments contract keyed on the comment part, with the author's account id.
	 *
	 * @return void
	 */
	public function testAJiraNoteGetsAJiraCommentsContract(): void {
		$contract = $this->migration()->contractOf(note: self::notes()[0]);

		$this->assertSame(
			expected: [
				'uuid' => SynchronizationContractService::deriveContractUuid(synchronizationId: 'jira-comments', originId: '10001#2'),
				'synchronizationId' => 'jira-comments',
				'originId' => '10001#2',
				'targetId' => '41',
				'originKey' => 'acc-1',
			],
			actual: $contract
		);
	}//end testAJiraNoteGetsAJiraCommentsContract()

	/**
	 * A GitHub note gets a github-comments contract with the login and the comment address.
	 *
	 * @return void
	 */
	public function testAGitHubNoteGetsAGitHubCommentsContract(): void {
		$contract = $this->migration()->contractOf(note: self::notes()[1]);

		$this->assertSame(expected: 'github-comments', actual: $contract['synchronizationId']);
		$this->assertSame(expected: '987', actual: $contract['originId']);
		$this->assertSame(expected: '42', actual: $contract['targetId']);
		$this->assertSame(expected: 'octo', actual: $contract['originKey']);
		$this->assertSame(expected: 'https://github.com/o/r/issues/7#issuecomment-987', actual: $contract['originUrl']);
	}//end testAGitHubNoteGetsAGitHubCommentsContract()

	/**
	 * A note written here, or one from another source, gets no contract.
	 *
	 * @return void
	 */
	public function testOtherNotesGetNoContract(): void {
		$this->assertNull(actual: $this->migration()->contractOf(note: self::notes()[2]));
		$this->assertNull(actual: $this->migration()->contractOf(note: self::notes()[3]));
	}//end testOtherNotesGetNoContract()

	/**
	 * A dry run counts the synced notes and writes nothing.
	 *
	 * @return void
	 */
	public function testADryRunOnlyCounts(): void {
		$this->caseHasNotes();
		$this->contracts->method('findBySyncAndOrigin')->willReturn(null);
		$this->contracts->expects($this->never())->method('claim');
		$this->writer->expects($this->never())->method('unlinkNote');

		$counts = $this->migration()->run(apply: false);

		$this->assertSame(
			expected: [
				'objects'          => 1,
				'notes'            => 4,
				'syncedNotes'      => 2,
				'contractsCreated' => 2,
				'contractsFound'   => 0,
				'contractsFilled'  => 0,
				'notesCleared'     => 2,
				'otherIds'         => 1,
				'failed'           => 0,
			],
			actual: $counts
		);
	}//end testADryRunOnlyCounts()

	/**
	 * An apply claims each comment's contract and unlinks each synced note, and nothing else.
	 *
	 * @return void
	 */
	public function testAnApplyClaimsTheContractsAndUnlinksTheNotes(): void {
		$this->caseHasNotes();
		$this->contracts->method('findBySyncAndOrigin')->willReturn(null);
		$claimed = [];
		$this->contracts->method('claim')->willReturnCallback(
			static function (array $contract) use (&$claimed): array {
				$claimed[] = $contract['synchronizationId'] . ':' . $contract['originId'] . '>' . $contract['targetId'];
				return $contract;
			}
		);
		$unlinked = [];
		$this->writer->method('unlinkNote')->willReturnCallback(
			static function (int $noteId) use (&$unlinked): array {
				$unlinked[] = $noteId;
				return ['id' => $noteId];
			}
		);

		$counts = $this->migration()->run(apply: true);

		$this->assertSame(expected: ['jira-comments:10001#2>41', 'github-comments:987>42'], actual: $claimed);
		$this->assertSame(expected: [41, 42], actual: $unlinked);
		$this->assertSame(expected: 2, actual: $counts['notesCleared']);
		$this->assertSame(expected: 0, actual: $counts['failed']);
	}//end testAnApplyClaimsTheContractsAndUnlinksTheNotes()

	/**
	 * A contract that already names the note is kept, and the note is still unlinked.
	 *
	 * @return void
	 */
	public function testAContractThatNamesTheNoteIsKept(): void {
		$this->caseHasNotes();
		$this->contracts->method('findBySyncAndOrigin')->willReturnCallback(
			static function (string $synchronizationId, string $originId): ?array {
				if ($originId === '10001#2') {
					return ['targetId' => '41'];
				}

				return null;
			}
		);
		$this->contracts->expects($this->once())->method('claim')->willReturnArgument(0);
		$this->writer->expects($this->exactly(2))->method('unlinkNote');

		$counts = $this->migration()->run(apply: true);

		$this->assertSame(expected: 1, actual: $counts['contractsFound']);
		$this->assertSame(expected: 1, actual: $counts['contractsCreated']);
	}//end testAContractThatNamesTheNoteIsKept()

	/**
	 * A comment whose contract names no note yet gets this note on it, and no second contract.
	 *
	 * @return void
	 */
	public function testAContractWithoutATargetIsFilledIn(): void {
		$this->caseHasNotes();
		$this->contracts->method('findBySyncAndOrigin')->willReturnCallback(
			static function (string $synchronizationId, string $originId): ?array {
				if ($originId === '10001#2') {
					return ['uuid' => 'c-1', 'originId' => '10001#2', 'targetId' => ''];
				}

				return null;
			}
		);
		$this->contracts->expects($this->once())->method('claim')->willReturnArgument(0);
		$this->contracts->expects($this->once())->method('updateFromArray')->with(
			'c-1',
			$this->callback(
				static fn (array $object): bool => $object['targetId'] === '41' && $object['uuid'] === 'c-1'
			)
		)->willReturnArgument(1);
		$this->writer->expects($this->exactly(2))->method('unlinkNote');

		$counts = $this->migration()->run(apply: true);

		$this->assertSame(expected: 1, actual: $counts['contractsFilled']);
		$this->assertSame(expected: 1, actual: $counts['contractsCreated']);
		$this->assertSame(expected: 0, actual: $counts['failed']);
	}//end testAContractWithoutATargetIsFilledIn()

	/**
	 * A dry run counts a contract without a target but does not update it.
	 *
	 * @return void
	 */
	public function testADryRunDoesNotFillInAContract(): void {
		$this->caseHasNotes();
		$this->contracts->method('findBySyncAndOrigin')->willReturn(['uuid' => 'c-1', 'targetId' => '']);
		$this->contracts->expects($this->never())->method('updateFromArray');
		$this->contracts->expects($this->never())->method('claim');

		$counts = $this->migration()->run(apply: false);

		$this->assertSame(expected: 2, actual: $counts['contractsFilled']);
		$this->assertSame(expected: 2, actual: $counts['notesCleared']);
	}//end testADryRunDoesNotFillInAContract()

	/**
	 * A comment whose contract names another note fails, and that note keeps its ids.
	 *
	 * @return void
	 */
	public function testAContractForAnotherNoteFailsAndKeepsTheIds(): void {
		$this->caseHasNotes();
		$this->contracts->method('findBySyncAndOrigin')->willReturnCallback(
			static function (string $synchronizationId, string $originId): ?array {
				if ($originId === '987') {
					return ['targetId' => '99'];
				}

				return null;
			}
		);
		$this->contracts->method('claim')->willReturnArgument(0);
		$unlinked = [];
		$this->writer->method('unlinkNote')->willReturnCallback(
			static function (int $noteId) use (&$unlinked): array {
				$unlinked[] = $noteId;
				return [];
			}
		);

		$counts = $this->migration()->run(apply: true);

		$this->assertSame(expected: [41], actual: $unlinked);
		$this->assertSame(expected: 1, actual: $counts['failed']);
		$this->assertSame(expected: 1, actual: $counts['notesCleared']);
	}//end testAContractForAnotherNoteFailsAndKeepsTheIds()

	/**
	 * A claim lost to another note during the run fails, and the note keeps its ids.
	 *
	 * @return void
	 */
	public function testALostClaimFails(): void {
		$this->caseHasNotes();
		$this->contracts->method('findBySyncAndOrigin')->willReturn(null);
		$this->contracts->method('claim')->willReturn(null);
		$this->writer->expects($this->never())->method('unlinkNote');

		$counts = $this->migration()->run(apply: true);

		$this->assertSame(expected: 2, actual: $counts['failed']);
		$this->assertSame(expected: 0, actual: $counts['notesCleared']);
	}//end testALostClaimFails()
}//end class
