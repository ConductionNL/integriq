<?php

/**
 * Tests for SourcePaginateCursor, which proposes the incremental cursor a source-paginate read reached.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Flow
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * @link https://www.integriq.nl
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Flow;

use OCA\Integriq\Flow\FlowNodeException;
use OCA\Integriq\Flow\FlowNodeSupport;
use OCA\Integriq\Flow\SourcePaginateCursor;
use OCA\Integriq\Flow\SourcePaginateRead;
use OCA\Integriq\Service\Synchronization\CursorRead;
use OCA\Integriq\Service\Synchronization\IncrementalCursorLedger;
use OCA\Integriq\Service\Synchronization\SourceReadScope;
use OCA\Integriq\Service\SynchronizationServiceInterface;
use OCA\OpenRegister\Db\ObjectEntity;
use OCP\IL10N;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * A read proposes its highest cursor value only for an incremental synchronization in a real
 * run; a page read that merely continues is not a failure, and a record without the cursor
 * field holds the cursor and fails the step.
 *
 * @spec openspec/specs/flow-sync-steps/spec.md#requirement-a-flow-advances-the-incremental-cursor-only-after-a-successful-run-req-fng-001
 */
final class SourcePaginateCursorTest extends TestCase {
	/**
	 * The synchronization lookup.
	 *
	 * @var SynchronizationServiceInterface&MockObject
	 */
	private SynchronizationServiceInterface&MockObject $service;

	/**
	 * The pending cursors.
	 *
	 * @var IncrementalCursorLedger&MockObject
	 */
	private IncrementalCursorLedger&MockObject $ledger;

	/**
	 * The proposer under test.
	 *
	 * @var SourcePaginateCursor
	 */
	private SourcePaginateCursor $cursor;

	/**
	 * Build the proposer over mocked collaborators.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		$this->service = $this->createMock(SynchronizationServiceInterface::class);
		$this->ledger  = $this->createMock(IncrementalCursorLedger::class);
		$l10n          = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnCallback(
			static fn (string $text, array $parameters=[]): string => vsprintf(str_replace(['%1$s', '%2$s'], ['%s', '%s'], $text), $parameters)
		);

		$this->cursor = new SourcePaginateCursor(service: $this->service, ledger: $this->ledger, l10n: $l10n);
	}//end setUp()

	/**
	 * A read of the synchronization `sync-1` in the given context.
	 *
	 * @param array                $context The run context.
	 * @param SourceReadScope|null $scope   The read's scope.
	 *
	 * @return SourcePaginateRead
	 */
	private static function read(array $context, ?SourceReadScope $scope=null): SourcePaginateRead {
		return new SourcePaginateRead(
			reference: 'sync-1',
			pageSize: 50,
			maxPages: 10,
			outputKey: 'records',
			stepId: 'step-1',
			context: $context,
			cursor: null,
			scope: $scope
		);
	}//end read()

	/**
	 * The context of a real flow run.
	 *
	 * @return array<string, string>
	 */
	private static function runContext(): array {
		return [FlowNodeSupport::RUN_CONTEXT_KEY => 'run-42'];
	}//end runContext()

	/**
	 * An incremental synchronization reading `modified` as its cursor field.
	 *
	 * @return array<string, mixed>
	 */
	private static function incremental(): array {
		return ['syncMode' => 'incremental', 'sourceConfig' => ['cursorField' => 'modified']];
	}//end incremental()

	/**
	 * A synchronization entity with the given data.
	 *
	 * @param array<string, mixed> $data The synchronization.
	 *
	 * @return ObjectEntity
	 */
	private static function entity(array $data): ObjectEntity {
		$entity = new ObjectEntity();
		$entity->setObject($data);

		return $entity;
	}//end entity()

	/**
	 * A read of two pages, the given fetch info.
	 *
	 * @param array<string, mixed> $fetchInfo The read's fetch info.
	 *
	 * @return array{pages: array, fetchInfo: array}
	 */
	private static function sourced(array $fetchInfo): array {
		return [
			'pages'     => [
				['objects' => [['modified' => '2026-12-01'], ['modified' => '2026-12-03']]],
				['objects' => [['modified' => '2026-12-02']]],
			],
			'fetchInfo' => $fetchInfo,
		];
	}//end sourced()

	/**
	 * Capture the CursorRead the ledger is asked to propose, answering $answer.
	 *
	 * @param ObjectEntity $synchronization The synchronization the ledger should get.
	 * @param array        $answer          The ledger's pending entry.
	 *
	 * @return \ArrayObject<int, CursorRead> The captured reads.
	 */
	private function expectProposal(ObjectEntity $synchronization, array $answer=['pending' => true]): \ArrayObject {
		$captured = new \ArrayObject();
		$this->ledger->expects(self::once())
			->method('propose')
			->willReturnCallback(
				static function (ObjectEntity $sync, string $runUuid, CursorRead $read) use ($synchronization, $captured, $answer): array {
					self::assertSame($synchronization, $sync);
					self::assertSame('run-42', $runUuid);
					$captured->append($read);

					return $answer;
				}
			);

		return $captured;
	}//end expectProposal()

	/**
	 * A full synchronization never proposes a cursor.
	 *
	 * @return void
	 */
	public function testAFullSynchronizationProposesNothing(): void {
		$this->ledger->expects(self::never())->method('propose');

		$result = $this->cursor->proposeRead(
			read: self::read(context: self::runContext()),
			synchronization: ['syncMode' => 'full', 'sourceConfig' => ['cursorField' => 'modified']],
			sourced: self::sourced(fetchInfo: ['complete' => true])
		);

		self::assertNull($result);
	}//end testAFullSynchronizationProposesNothing()

	/**
	 * A dry run and a read outside a flow run propose nothing.
	 *
	 * @return void
	 */
	public function testADryRunOrAReadOutsideARunProposesNothing(): void {
		$this->ledger->expects(self::never())->method('propose');

		$dryRun = self::runContext() + ['mode' => 'dry-run'];
		self::assertNull(
			$this->cursor->proposeRead(read: self::read(context: $dryRun), synchronization: self::incremental(), sourced: self::sourced(fetchInfo: []))
		);
		self::assertNull(
			$this->cursor->proposeRead(read: self::read(context: []), synchronization: self::incremental(), sourced: self::sourced(fetchInfo: []))
		);
	}//end testADryRunOrAReadOutsideARunProposesNothing()

	/**
	 * A whole incremental read proposes the highest value over every page, for the
	 * synchronization's own cursor, and answers the ledger's pending entry.
	 *
	 * @return void
	 */
	public function testAWholeReadProposesTheHighestValueOverAllPages(): void {
		$synchronization = self::entity(data: self::incremental());
		$this->service->method('getSynchronization')->with('sync-1')->willReturn($synchronization);
		$captured = $this->expectProposal(synchronization: $synchronization, answer: ['watermark' => '2026-12-03']);

		$result = $this->cursor->proposeRead(
			read: self::read(context: self::runContext()),
			synchronization: self::incremental(),
			sourced: self::sourced(fetchInfo: ['complete' => true])
		);

		self::assertSame(['watermark' => '2026-12-03'], $result);
		$read = $captured[0];
		self::assertSame(['', '2026-12-03', true, false], [$read->key, $read->watermark, $read->complete, $read->failed]);
	}//end testAWholeReadProposesTheHighestValueOverAllPages()

	/**
	 * A page read that continues is not a failure, and a scoped read proposes under its own key.
	 *
	 * @return void
	 */
	public function testAContinuingReadIsNotAFailureAndKeepsItsScopeKey(): void {
		$synchronization = self::entity(data: self::incremental());
		$this->service->method('getSynchronization')->willReturn($synchronization);
		$captured = $this->expectProposal(synchronization: $synchronization);

		$this->cursor->proposeRead(
			read: self::read(context: self::runContext(), scope: new SourceReadScope(cursorKey: 'zaken')),
			synchronization: self::incremental(),
			sourced: self::sourced(fetchInfo: ['complete' => false, 'failureReason' => 'read_continues'])
		);

		$read = $captured[0];
		self::assertSame(['zaken', false, false], [$read->key, $read->complete, $read->failed]);
	}//end testAContinuingReadIsNotAFailureAndKeepsItsScopeKey()

	/**
	 * Any other failure reason marks the read failed.
	 *
	 * @return void
	 */
	public function testAnotherFailureReasonMarksTheReadFailed(): void {
		$synchronization = self::entity(data: self::incremental());
		$this->service->method('getSynchronization')->willReturn($synchronization);
		$captured = $this->expectProposal(synchronization: $synchronization);

		$this->cursor->proposeRead(
			read: self::read(context: self::runContext()),
			synchronization: self::incremental(),
			sourced: self::sourced(fetchInfo: ['complete' => false, 'failureReason' => 'http_error'])
		);

		self::assertTrue($captured[0]->failed);
		self::assertSame('2026-12-03', $captured[0]->watermark);
	}//end testAnotherFailureReasonMarksTheReadFailed()

	/**
	 * A record without the cursor field holds the cursor (a failed read with no watermark)
	 * and fails the step with a cursor error that names the synchronization.
	 *
	 * @return void
	 */
	public function testARecordWithoutTheCursorFieldHoldsTheCursorAndFails(): void {
		$synchronization = self::entity(data: self::incremental());
		$this->service->method('getSynchronization')->willReturn($synchronization);
		$captured = $this->expectProposal(synchronization: $synchronization);

		$sourced = ['pages' => [['objects' => [['modified' => '2026-12-01'], ['title' => 'no cursor']]]], 'fetchInfo' => ['complete' => true]];

		try {
			$this->cursor->proposeRead(read: self::read(context: self::runContext()), synchronization: self::incremental(), sourced: $sourced);
			self::fail('A record without the cursor field must fail the step.');
		} catch (FlowNodeException $exception) {
			self::assertSame(['kind' => 'cursor', 'synchronization' => 'sync-1'], $exception->getDetails());
			self::assertStringContainsString('sync-1', $exception->getMessage());
		}

		$read = $captured[0];
		self::assertSame(['', null, false, true], [$read->key, $read->watermark, $read->complete, $read->failed]);
	}//end testARecordWithoutTheCursorFieldHoldsTheCursorAndFails()

	/**
	 * Holding proposes nothing when the synchronization cannot be read or is not incremental.
	 *
	 * @return void
	 */
	public function testHoldProposesNothingForAnUnreadableOrFullSynchronization(): void {
		$this->ledger->expects(self::never())->method('propose');

		$this->service->method('getSynchronization')->willReturnOnConsecutiveCalls(
			self::throwException(new RuntimeException('gone')),
			self::entity(data: ['syncMode' => 'full'])
		);

		$this->cursor->hold(read: self::read(context: self::runContext()));
		$this->cursor->hold(read: self::read(context: self::runContext()));
	}//end testHoldProposesNothingForAnUnreadableOrFullSynchronization()
}//end class
