<?php

/**
 * The OpenRegister adapters of the Jira and Tempo sync.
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

use OCA\Integriq\Service\CallServiceInterface;
use OCA\Integriq\Service\ConnectionStoreInterface;
use OCA\Integriq\Service\JiraTempoSync\CallServiceSourceReader;
use OCA\Integriq\Service\JiraTempoSync\OpenRegisterCaseIndex;
use OCA\Integriq\Service\JiraTempoSync\OpenRegisterNoteSink;
use OCA\Integriq\Service\JiraTempoSync\OpenRegisterObjectUpserter;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Kernel\Contracts\Core\LifecycleStatesKeeperInterface;
use OCA\OpenRegister\Kernel\Contracts\Processes\LifecycleOffEdgeMoveInterface;
use OCA\OpenRegister\Kernel\Contracts\Notes\NoteReaderInterface;
use OCA\OpenRegister\Kernel\Contracts\Notes\NoteWriterInterface;
use OCA\OpenRegister\Kernel\Contracts\Value\NoteAuthor;
use OCA\OpenRegister\Kernel\Contracts\Value\NoteDraft;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectNotesQuery;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectSaveOptions;
use OCA\OpenRegister\Service\ObjectService;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * REQ-JTS-004: the upserter skips unchanged objects and keeps fields the sync does not own.
 *
 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-the-sync-is-incremental-read-only-and-idempotent-req-jts-004
 */
class OpenRegisterAdaptersTest extends TestCase {
	/**
	 * A new object is saved under its id; an unchanged one is not saved again.
	 *
	 * @return void
	 */
	public function testTheUpserterWritesOnlyWhatChanged(): void {
		$objects = $this->createMock(originalClassName: ObjectService::class);
		$objects->method('find')->willReturnOnConsecutiveCalls(
			$this->throwException(exception: new RuntimeException('not found')),
			self::entity(fields: ['title' => 'Same', 'kept' => 'by dossiq'])
		);
		$objects->expects($this->once())->method('saveObject')->with(
			$this->identicalTo(value: ['title' => 'Same']),
			$this->callback(callback: static fn (ObjectSaveOptions $options): bool => $options->uuid === 'uuid-1' && $options->target->schema === 'case')
		)->willReturn(new ObjectEntity());

		$upserter = new OpenRegisterObjectUpserter(objectService: $objects);
		$payload  = ['@self' => ['id' => 'uuid-1'], 'title' => 'Same'];

		self::assertSame(expected: 'created', actual: $upserter->upsert(target: ['register' => 'dossiq', 'schema' => 'case', 'dryRun' => false], payload: $payload));
		self::assertSame(expected: 'unchanged', actual: $upserter->upsert(target: ['register' => 'dossiq', 'schema' => 'case', 'dryRun' => false], payload: $payload));
	}//end testTheUpserterWritesOnlyWhatChanged()

	/**
	 * An update keeps the stored fields the sync does not write; a dry run saves nothing.
	 *
	 * @return void
	 */
	public function testAnUpdateKeepsOtherFieldsAndADryRunSavesNothing(): void {
		$objects = $this->createMock(originalClassName: ObjectService::class);
		$objects->method('find')->willReturn(self::entity(fields: ['title' => 'Old', 'kept' => 'by dossiq']));
		$objects->expects($this->once())->method('saveObject')
			->with($this->identicalTo(value: ['title' => 'New', 'kept' => 'by dossiq']))
			->willReturn(new ObjectEntity());

		$upserter = new OpenRegisterObjectUpserter(objectService: $objects);
		$payload  = ['@self' => ['id' => 'uuid-1'], 'title' => 'New'];

		self::assertSame(expected: 'updated', actual: $upserter->upsert(target: ['register' => 'dossiq', 'schema' => 'case', 'dryRun' => true], payload: $payload));
		self::assertSame(expected: 'updated', actual: $upserter->upsert(target: ['register' => 'dossiq', 'schema' => 'case', 'dryRun' => false], payload: $payload));
	}//end testAnUpdateKeepsOtherFieldsAndADryRunSavesNothing()

	/**
	 * A create runs inside the keeper's scope, so it keeps the state it carries; an update does not.
	 *
	 * Live run, 20 Dec 2026: dossiq refused every closed or in-progress issue and humaniq every approved
	 * leave, because a create outside that scope must start in the lifecycle's initial state.
	 *
	 * @return void
	 */
	public function testACreateKeepsTheStateItCarries(): void {
		$inScope = false;
		$scoped  = [];
		$keeper  = $this->createMock(originalClassName: LifecycleStatesKeeperInterface::class);
		$keeper->expects($this->once())->method('keepingStates')->willReturnCallback(
			static function (callable $operation) use (&$inScope): mixed {
				$inScope = true;
				try {
					return $operation();
				} finally {
					$inScope = false;
				}
			}
		);
		$objects = $this->createMock(originalClassName: ObjectService::class);
		$objects->method('find')->willReturnOnConsecutiveCalls(
			$this->throwException(exception: new RuntimeException('not found')),
			self::entity(fields: ['status' => 'old'])
		);
		$objects->expects($this->exactly(count: 2))->method('saveObject')->willReturnCallback(
			static function (array $object) use (&$inScope, &$scoped): ObjectEntity {
				$scoped[] = [$object['status'], $inScope];
				return new ObjectEntity();
			}
		);

		$upserter = new OpenRegisterObjectUpserter(objectService: $objects, keeper: $keeper);
		$target   = ['register' => 'dossiq', 'schema' => 'case', 'dryRun' => false];

		self::assertSame(expected: 'created', actual: $upserter->upsert(target: $target, payload: ['@self' => ['id' => 'uuid-1'], 'status' => 'closed']));
		self::assertSame(expected: 'updated', actual: $upserter->upsert(target: $target, payload: ['@self' => ['id' => 'uuid-1'], 'status' => 'closed']));
		self::assertSame(expected: [['closed', true], ['closed', false]], actual: $scoped);
	}//end testACreateKeepsTheStateItCarries()

	/**
	 * A status the lifecycle refuses on update (moved back in Jira) is moved off the edges, then the rest is saved.
	 *
	 * @return void
	 */
	public function testAStatusMovedBackIsMovedOffTheEdges(): void {
		$objects = $this->createMock(originalClassName: ObjectService::class);
		$objects->method('find')->willReturnOnConsecutiveCalls(
			self::entity(fields: ['status' => 'in-progress', 'statusRole' => 'in-progress', 'title' => 'Old']),
			self::entity(fields: ['status' => 'new', 'statusRole' => 'intake', 'title' => 'Old'])
		);
		$saved = [];
		$objects->expects($this->exactly(count: 2))->method('saveObject')->willReturnCallback(
			static function (array $object) use (&$saved): ObjectEntity {
				$saved[] = $object;
				if (count($saved) === 1) {
					throw new RuntimeException('transition refused');
				}

				return new ObjectEntity();
			}
		);
		$offEdge = $this->createMock(originalClassName: LifecycleOffEdgeMoveInterface::class);
		$offEdge->expects($this->once())->method('moveOffTheEdges')->with('uuid-3', 'new', 'integriq', $this->isType('string'))->willReturn(new ObjectEntity());

		$upserter = new OpenRegisterObjectUpserter(objectService: $objects, offEdge: $offEdge);
		$target   = ['register' => 'dossiq', 'schema' => 'case', 'dryRun' => false];

		self::assertSame(expected: 'updated', actual: $upserter->upsert(target: $target, payload: ['@self' => ['id' => 'uuid-3'], 'status' => 'new', 'title' => 'New']));
		// The retry merges onto the object as the move left it, so a derived readOnly field is not sent back stale.
		self::assertSame(expected: ['status' => 'new', 'statusRole' => 'intake', 'title' => 'New'], actual: $saved[1]);
	}//end testAStatusMovedBackIsMovedOffTheEdges()

	/**
	 * A refusal on an update that keeps its status is not a state move: it stands.
	 *
	 * @return void
	 */
	public function testARefusalWithoutAStatusChangeStands(): void {
		$objects = $this->createMock(originalClassName: ObjectService::class);
		$objects->method('find')->willReturn(self::entity(fields: ['status' => 'new', 'title' => 'Old']));
		$objects->expects($this->once())->method('saveObject')->willThrowException(exception: new RuntimeException('invalid'));
		$offEdge = $this->createMock(originalClassName: LifecycleOffEdgeMoveInterface::class);
		$offEdge->expects($this->never())->method('moveOffTheEdges');

		$upserter = new OpenRegisterObjectUpserter(objectService: $objects, offEdge: $offEdge);

		$this->expectException(exception: RuntimeException::class);
		$upserter->upsert(target: ['register' => 'dossiq', 'schema' => 'case', 'dryRun' => false], payload: ['@self' => ['id' => 'uuid-4'], 'status' => 'new', 'title' => 'New']);
	}//end testARefusalWithoutAStatusChangeStands()

	/**
	 * Without the keeper (an older OpenRegister) a create is saved as before.
	 *
	 * @return void
	 */
	public function testWithoutAKeeperACreateIsSavedAsBefore(): void {
		$objects = $this->createMock(originalClassName: ObjectService::class);
		$objects->method('find')->willThrowException(exception: new RuntimeException('not found'));
		$objects->expects($this->once())->method('saveObject')->willReturn(new ObjectEntity());

		$upserter = new OpenRegisterObjectUpserter(objectService: $objects);

		$target   = ['register' => 'humaniq', 'schema' => 'leaveRequest', 'dryRun' => false];

		self::assertSame(expected: 'created', actual: $upserter->upsert(target: $target, payload: ['@self' => ['id' => 'uuid-2'], 'status' => 'approved']));
	}//end testWithoutAKeeperACreateIsSavedAsBefore()

	/**
	 * A note goes under the mapped user, or as the acting account without one.
	 *
	 * @return void
	 */
	public function testTheNoteSinkPostsUnderTheUser(): void {
		$notes = $this->createMock(originalClassName: NoteWriterInterface::class);
		$notes->expects($this->once())->method('postNote')->with(
			$this->callback(callback: static fn (NoteDraft $draft): bool => $draft->objectUuid === 'case-1' && $draft->message === 'Hello'),
			$this->callback(callback: static fn (NoteAuthor $author): bool => $author->id === 'alice')
		)->willReturn([]);
		$notes->expects($this->once())->method('createNote')->willReturn([]);

		$sink = new OpenRegisterNoteSink(notes: $notes, reader: $this->createMock(originalClassName: NoteReaderInterface::class));
		$sink->post(caseUuid: 'case-1', note: ['message' => 'Hello', 'author' => 'alice']);
		$sink->post(caseUuid: 'case-1', note: ['message' => 'Hello', 'author' => null]);
	}//end testTheNoteSinkPostsUnderTheUser()

	/**
	 * The note sink reads every page of the case's notes, and answers null when a page fails.
	 *
	 * @return void
	 */
	public function testTheNoteSinkReadsEveryPageOfMessages(): void {
		$full   = array_fill(0, 100, ['message' => 'a']);
		$reader = $this->createMock(originalClassName: NoteReaderInterface::class);
		$reader->expects($this->exactly(count: 2))->method('listNotes')->willReturnCallback(
			static fn (ObjectNotesQuery $query): array => match ($query->page->offset) {
				0 => $full,
				default => [['message' => 'b']],
			}
		);

		$sink = new OpenRegisterNoteSink(notes: $this->createMock(originalClassName: NoteWriterInterface::class), reader: $reader);
		$messages = $sink->messages(caseUuid: 'case-1');
		self::assertCount(expectedCount: 101, haystack: (array)$messages);
		self::assertSame(expected: 'b', actual: $messages[100]);

		$failing = $this->createMock(originalClassName: NoteReaderInterface::class);
		$failing->method('listNotes')->willThrowException(new RuntimeException('unreadable'));
		self::assertNull(actual: (new OpenRegisterNoteSink(notes: $this->createMock(originalClassName: NoteWriterInterface::class), reader: $failing))->messages(caseUuid: 'case-1'));
	}//end testTheNoteSinkReadsEveryPageOfMessages()

	/**
	 * The case index pages until a short page and returns each case with its id.
	 *
	 * @return void
	 */
	public function testTheCaseIndexPagesThroughEveryCase(): void {
		$full    = array_fill(0, OpenRegisterCaseIndex::PAGE_SIZE, ['@self' => ['id' => 'a'], 'title' => 'x']);
		$objects = $this->createMock(originalClassName: ObjectService::class);
		$objects->expects($this->exactly(count: 2))->method('findAll')->willReturnOnConsecutiveCalls(
			['results' => $full],
			[self::entity(fields: ['title' => 'last'])]
		);

		$cases = (new OpenRegisterCaseIndex(objectService: $objects))->cases(target: ['register' => 'dossiq', 'schema' => 'case'], caseType: 'type-1');

		self::assertCount(expectedCount: (OpenRegisterCaseIndex::PAGE_SIZE + 1), haystack: $cases);
		self::assertSame(expected: 'a', actual: $cases[0]['id']);
		self::assertSame(expected: ['title' => 'last', 'id' => 'uuid-last'], actual: $cases[OpenRegisterCaseIndex::PAGE_SIZE]);
	}//end testTheCaseIndexPagesThroughEveryCase()

	/**
	 * A missing source or a failed call is an answer with an error, never an exception.
	 *
	 * @return void
	 */
	public function testTheSourceReaderAnswersFailuresAsErrors(): void {
		$store = $this->createMock(originalClassName: ConnectionStoreInterface::class);
		$store->method('findSourceBySlug')->willReturnOnConsecutiveCalls(null, new ObjectEntity(), new ObjectEntity());
		$calls = $this->createMock(originalClassName: CallServiceInterface::class);
		$log   = new ObjectEntity();
		$log->setObject(['statusCode' => 200, 'response' => ['body' => ['accountId' => 'acc-1'], 'headers' => []]]);
		$calls->method('call')->willReturnOnConsecutiveCalls($this->throwException(exception: new RuntimeException('down')), $log);

		$reader = new CallServiceSourceReader(connectionStore: $store, callService: $calls);

		self::assertStringContainsString(needle: 'jira-cloud', haystack: $reader->get(slug: 'jira-cloud', request: ['endpoint' => '/x'])['error']);
		self::assertSame(expected: 'down', actual: $reader->get(slug: 'jira-cloud', request: ['endpoint' => '/x'])['error']);
		self::assertSame(expected: ['accountId' => 'acc-1'], actual: $reader->get(slug: 'jira-cloud', request: ['endpoint' => '/x'])['body']);
	}//end testTheSourceReaderAnswersFailuresAsErrors()

	/**
	 * A read sends its query as GET; a send carries its body as JSON, or no config without one.
	 *
	 * @return void
	 */
	public function testTheSourceReaderShapesEachCall(): void {
		$source = new ObjectEntity();
		$store  = $this->createMock(originalClassName: ConnectionStoreInterface::class);
		$store->method('findSourceBySlug')->willReturn($source);
		$log = new ObjectEntity();
		$log->setObject(['statusCode' => 201, 'response' => ['body' => '{"id":7}', 'headers' => ['Retry-After' => ['3']]]]);
		$seen  = [];
		$calls = $this->createMock(originalClassName: CallServiceInterface::class);
		$calls->method('call')->willReturnCallback(
			static function (...$args) use (&$seen, $log): ObjectEntity {
				$seen[] = [$args[0], $args[1], $args[2], $args[3], $args[12]];
				return $log;
			}
		);

		$reader = new CallServiceSourceReader(connectionStore: $store, callService: $calls);
		$answer = $reader->get(slug: 'jira-cloud', request: ['endpoint' => '/rest/api/3/myself', 'query' => ['a' => 1]]);
		$reader->send(slug: 'jira-cloud', request: ['endpoint' => '/rest/webhooks/1.0/webhook', 'method' => 'POST', 'body' => ['name' => 'n']]);
		$reader->send(slug: 'jira-cloud', request: ['endpoint' => '/rest/webhooks/1.0/webhook/9', 'method' => 'DELETE']);

		self::assertSame(expected: ['status' => 201, 'body' => ['id' => 7], 'retryAfter' => 3, 'error' => ''], actual: $answer);
		self::assertSame(expected: [$source, '/rest/api/3/myself', 'GET', ['query' => ['a' => 1]], true], actual: $seen[0]);
		self::assertSame(expected: [$source, '/rest/webhooks/1.0/webhook', 'POST', ['json' => ['name' => 'n']], true], actual: $seen[1]);
		self::assertSame(expected: [$source, '/rest/webhooks/1.0/webhook/9', 'DELETE', [], true], actual: $seen[2]);
	}//end testTheSourceReaderShapesEachCall()

	/**
	 * A stored object.
	 *
	 * @param array<string, mixed> $fields Its fields.
	 *
	 * @return ObjectEntity The entity.
	 */
	private static function entity(array $fields): ObjectEntity {
		$entity = new ObjectEntity();
		$entity->setObject($fields);
		$entity->setUuid('uuid-last');

		return $entity;
	}//end entity()
}//end class
