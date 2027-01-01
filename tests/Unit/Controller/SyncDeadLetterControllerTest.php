<?php

/**
 * Unit tests for SyncDeadLetterController.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Controller
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2
 *
 * @spec openspec/specs/dead-letter-replay/spec.md#requirement-bulk-replay-and-discard-for-sync-item-dead-letters-req-dlr-011
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Controller;

use OCA\Integriq\Controller\SyncDeadLetterController;
use OCA\Integriq\Exception\InvalidMessageStateException;
use OCA\Integriq\Service\SyncItemDeadLetterService;
use OCA\Integriq\Tests\Helpers\ObjectServiceMockBuilder;
use OCA\OpenRegister\Service\ObjectService as OrObjectService;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\IL10N;
use OCP\IRequest;
use OCP\IUser;
use OCP\IUserSession;
use PHPUnit\Framework\TestCase;

/**
 * Tests for the sync-item dead-letter REST surface.
 *
 * @spec openspec/specs/dead-letter-replay/spec.md#requirement-sync-item-dead-letter-listing-with-filters-and-pagination-req-dlr-007
 */
class SyncDeadLetterControllerTest extends TestCase {

	/**
	 * @var IRequest|\PHPUnit\Framework\MockObject\MockObject
	 */
	private $request;

	/**
	 * @var OrObjectService|\PHPUnit\Framework\MockObject\MockObject
	 */
	private $orObjectService;

	/**
	 * @var SyncItemDeadLetterService|\PHPUnit\Framework\MockObject\MockObject
	 */
	private $syncItemDeadLetterService;

	/**
	 * @var SyncDeadLetterController
	 */
	private SyncDeadLetterController $controller;

	/**
	 * Set up test fixtures.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();

		$this->request = $this->createMock(IRequest::class);
		$this->orObjectService = $this->createMock(OrObjectService::class);
		$this->syncItemDeadLetterService = $this->createMock(SyncItemDeadLetterService::class);

		$l = $this->createMock(IL10N::class);
		$l->method('t')->willReturnArgument(0);

		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('alice');
		$userSession = $this->createMock(IUserSession::class);
		$userSession->method('getUser')->willReturn($user);

		$this->controller = new SyncDeadLetterController(
			'integriq',
			$this->request,
			$this->orObjectService,
			$this->syncItemDeadLetterService,
			$l,
			$userSession
		);
	}//end setUp()

	/**
	 * REQ-DLR-007 — the default listing returns only `failed` rows.
	 *
	 * @spec openspec/specs/dead-letter-replay/spec.md#scenario-default-listing-returns-failed-items-only
	 *
	 * @return void
	 */
	public function testIndexDefaultsToFailedOnly(): void {
		$entries = [
			ObjectServiceMockBuilder::objectEntity($this, ['status' => 'failed'], 'e1'),
			ObjectServiceMockBuilder::objectEntity($this, ['status' => 'replayed'], 'e2'),
			ObjectServiceMockBuilder::objectEntity($this, ['status' => 'discarded'], 'e3'),
		];

		$this->request->method('getParam')->willReturnCallback(
			static function (string $key, $default = null) {
				return $default;
			}
		);
		$this->orObjectService->method('findAll')->willReturn(['results' => $entries, 'total' => 3]);

		$response = $this->controller->index();
		$data = $response->getData();

		$this->assertCount(1, $data['results']);
		$this->assertSame('failed', $data['results'][0]['status']);
	}//end testIndexDefaultsToFailedOnly()

	/**
	 * REQ-DLR-007 - a row names its synchronization and the listing carries the full total.
	 *
	 * @return void
	 */
	public function testIndexNamesTheSynchronizationAndReportsTheFullTotal(): void {
		$entries = [ObjectServiceMockBuilder::objectEntity($this, ['status' => 'failed', 'synchronization' => 'sync-1'], 'e1')];
		$sync = ObjectServiceMockBuilder::objectEntity($this, ['name' => 'Ubuntu cycles'], 'sync-1');

		$this->request->method('getParam')->willReturnCallback(
			static function (string $key, $default = null) {
				return $default;
			}
		);
		$this->orObjectService->method('findAll')->willReturn(['results' => $entries, 'total' => 63210]);
		$this->orObjectService->method('find')->willReturn($sync);

		$data = $this->controller->index()->getData();

		$this->assertSame('Ubuntu cycles', $data['results'][0]['synchronizationName']);
		$this->assertSame(63210, $data['total']);
	}//end testIndexNamesTheSynchronizationAndReportsTheFullTotal()

	/**
	 * Asking for one synchronization puts it in the register filters, so only its entries are listed.
	 *
	 * @spec openspec/specs/dead-letter-replay/spec.md#scenario-filtering-by-synchronization-narrows-the-list
	 *
	 * @return void
	 */
	public function testIndexFiltersBySynchronization(): void {
		$this->request->method('getParam')->willReturnCallback(
			static function (string $key, $default = null) {
				return ($key === 'synchronizationId' ? 'S1' : $default);
			}
		);
		$captured = [];
		$this->orObjectService->method('findAll')->willReturnCallback(
			function (...$args) use (&$captured) {
				$captured = ($args['config'] ?? $args[0]);
				return ['results' => [], 'total' => 0];
			}
		);

		$this->controller->index();

		$this->assertSame(expected: 'S1', actual: $captured['filters']['synchronization']);
		$this->assertSame(expected: ['failed'], actual: $captured['filters']['status']);
		$this->assertSame(expected: 'sync_item_dead_letter', actual: $captured['filters']['schema']);
	}//end testIndexFiltersBySynchronization()

	/**
	 * The detail of an entry carries its payload, error and phase, and names the synchronization with its source and target.
	 *
	 * @spec openspec/specs/dead-letter-replay/spec.md#scenario-the-detail-view-explains-why-an-item-died
	 *
	 * @return void
	 */
	public function testShowExplainsWhyTheItemDied(): void {
		$entry = ObjectServiceMockBuilder::objectEntity(
			$this,
			['status' => 'failed', 'synchronization' => 'sync-1', 'payload' => ['id' => 7], 'error' => 'mapping failed: no such field', 'phase' => 'mapping'],
			'e1'
		);
		$sync = ObjectServiceMockBuilder::objectEntity($this, ['name' => 'Ubuntu cycles', 'sourceId' => 'src-1', 'targetId' => 'tgt-1'], 'sync-1');
		$this->orObjectService->method('find')->willReturnCallback(
			static function (...$args) use ($entry, $sync) {
				return (($args['id'] ?? $args[0]) === 'e1' ? $entry : $sync);
			}
		);

		$response = $this->controller->show('e1');
		$data = $response->getData();

		$this->assertSame(expected: ['id' => 7], actual: $data['entry']['payload']);
		$this->assertSame(expected: 'mapping failed: no such field', actual: $data['entry']['error']);
		$this->assertSame(expected: 'mapping', actual: $data['entry']['phase']);
		$this->assertSame(expected: ['name' => 'Ubuntu cycles', 'sourceId' => 'src-1', 'targetId' => 'tgt-1'], actual: $data['synchronization']);
	}//end testShowExplainsWhyTheItemDied()

	/**
	 * A discarded entry is left out of the default listing and its detail says who discarded it and when.
	 *
	 * @spec openspec/specs/dead-letter-replay/spec.md#scenario-a-discarded-item-is-excluded-from-the-default-listing
	 *
	 * @return void
	 */
	public function testADiscardedEntryIsNotListedButItsDetailNamesWhoDiscardedIt(): void {
		$discarded = ObjectServiceMockBuilder::objectEntity(
			$this,
			['status' => 'discarded', 'discardedBy' => 'alice', 'discardedAt' => '2026-12-30T10:00:00Z'],
			'e9'
		);
		$this->request->method('getParam')->willReturnCallback(
			static function (string $key, $default = null) {
				return $default;
			}
		);
		$this->orObjectService->method('findAll')->willReturn(['results' => [$discarded], 'total' => 1]);
		$this->orObjectService->method('find')->willReturn($discarded);

		$this->assertSame(expected: [], actual: $this->controller->index()->getData()['results']);

		$detail = $this->controller->show('e9')->getData()['entry'];
		$this->assertSame(expected: 'alice', actual: $detail['discardedBy']);
		$this->assertSame(expected: '2026-12-30T10:00:00Z', actual: $detail['discardedAt']);
	}//end testADiscardedEntryIsNotListedButItsDetailNamesWhoDiscardedIt()

	/**
	 * REQ-DLR-009 — replay maps an invalid-state exception to HTTP 409.
	 *
	 * @return void
	 */
	public function testReplayReturns409OnInvalidState(): void {
		$this->syncItemDeadLetterService->method('replayMessage')
			->willThrowException(new InvalidMessageStateException('Cannot replay a sync item dead letter in state "replayed"'));

		$response = $this->controller->replay('dl-1');

		$this->assertSame(409, $response->getStatus());
	}//end testReplayReturns409OnInvalidState()

	/**
	 * REQ-DLR-009 — replay maps an unknown id to HTTP 404.
	 *
	 * @return void
	 */
	public function testReplayReturns404OnUnknownEntry(): void {
		$this->syncItemDeadLetterService->method('replayMessage')
			->willThrowException(new DoesNotExistException('not found'));

		$response = $this->controller->replay('missing');

		$this->assertSame(404, $response->getStatus());
	}//end testReplayReturns404OnUnknownEntry()

	/**
	 * REQ-DLR-011 — bulk replay rejects more than 100 ids with 400.
	 *
	 * @return void
	 */
	public function testBulkReplayRejectsOverCap(): void {
		$ids = array_map(static fn ($i) => 'id-' . $i, range(1, 101));
		$this->request->method('getParam')->with('ids')->willReturn($ids);

		$response = $this->controller->bulkReplay();

		$this->assertSame(400, $response->getStatus());
	}//end testBulkReplayRejectsOverCap()

	/**
	 * REQ-DLR-011 — bulk replay reports mixed per-id outcomes; a partial
	 * failure never aborts the batch.
	 *
	 * @return void
	 */
	public function testBulkReplayReportsMixedOutcomes(): void {
		$this->request->method('getParam')->with('ids')->willReturn(['A', 'B', 'C']);

		$this->syncItemDeadLetterService->method('replayMessage')->willReturnCallback(
			function (string $id, string $actorUid) {
				if ($id === 'A') {
					return ObjectServiceMockBuilder::objectEntity($this, ['status' => 'replayed'], 'A');
				}

				if ($id === 'B') {
					throw new InvalidMessageStateException('already discarded');
				}

				throw new DoesNotExistException('not found');
			}
		);

		$response = $this->controller->bulkReplay();
		$results = $response->getData()['results'];

		$this->assertSame('ok', $results['A']);
		$this->assertSame('invalid-state', $results['B']);
		$this->assertSame('not-found', $results['C']);
	}//end testBulkReplayReportsMixedOutcomes()

}//end class
