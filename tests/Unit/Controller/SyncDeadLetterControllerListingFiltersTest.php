<?php

/**
 * Unit tests for the sync-item dead-letter listing filters.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Controller
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2
 *
 * @spec openspec/specs/dead-letter-replay/spec.md#requirement-sync-item-dead-letter-listing-with-filters-and-pagination-req-dlr-007
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Controller;

use OCA\Integriq\Controller\SyncDeadLetterController;
use OCA\Integriq\Service\SyncItemDeadLetterService;
use OCA\Integriq\Tests\Helpers\ObjectServiceMockBuilder;
use OCA\OpenRegister\Service\ObjectService as OrObjectService;
use OCP\IL10N;
use OCP\IRequest;
use OCP\IUserSession;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/**
 * Tests the filters of GET /api/sync-dead-letter.
 */
class SyncDeadLetterControllerListingFiltersTest extends TestCase {

	/**
	 * @var IRequest|MockObject
	 */
	private $request;

	/**
	 * @var OrObjectService|MockObject
	 */
	private $orObjectService;

	/**
	 * @var SyncDeadLetterController
	 */
	private SyncDeadLetterController $controller;

	/**
	 * Build the controller with a request that answers the given parameters.
	 *
	 * @param array<string,mixed> $params The request parameters.
	 *
	 * @return void
	 */
	private function withParams(array $params): void {
		$this->request = $this->createMock(IRequest::class);
		$this->request->method('getParam')->willReturnCallback(
			static function (string $key, $default = null) use ($params) {
				return ($params[$key] ?? $default);
			}
		);
		$this->orObjectService = $this->createMock(OrObjectService::class);

		$l = $this->createMock(IL10N::class);
		$l->method('t')->willReturnArgument(0);

		$this->controller = new SyncDeadLetterController(
			'integriq',
			$this->request,
			$this->orObjectService,
			$this->createMock(SyncItemDeadLetterService::class),
			$l,
			$this->createMock(IUserSession::class)
		);
	}//end withParams()

	/**
	 * Filtering by synchronization passes the id to the object query.
	 *
	 * @return void
	 */
	public function testSynchronizationIdNarrowsTheQuery(): void {
		$this->withParams(['synchronizationId' => 'S1']);
		$entry = ObjectServiceMockBuilder::objectEntity($this, ['status' => 'failed', 'synchronization' => 'S1'], 'e1');
		$captured = null;
		$this->orObjectService->method('findAll')->willReturnCallback(
			function (...$args) use (&$captured, $entry) {
				$captured = $args['config'] ?? $args[0];
				return ['results' => [$entry]];
			}
		);

		$data = $this->controller->index()->getData();

		$this->assertSame('S1', $captured['filters']['synchronization']);
		$this->assertSame(['failed'], $captured['filters']['status']);
		$this->assertSame('sync_item_dead_letter', $captured['filters']['schema']);
		$this->assertSame(1, $data['total']);
	}//end testSynchronizationIdNarrowsTheQuery()

	/**
	 * Without a synchronization id the query carries no synchronization filter.
	 *
	 * @return void
	 */
	public function testNoSynchronizationFilterByDefault(): void {
		$this->withParams([]);
		$captured = null;
		$this->orObjectService->method('findAll')->willReturnCallback(
			function (...$args) use (&$captured) {
				$captured = $args['config'] ?? $args[0];
				return ['results' => []];
			}
		);

		$this->controller->index();

		$this->assertArrayNotHasKey('synchronization', $captured['filters']);
		$this->assertSame(50, $captured['limit']);
		$this->assertSame(0, $captured['offset']);
	}//end testNoSynchronizationFilterByDefault()

	/**
	 * An explicit status list replaces the failed-only default.
	 *
	 * @return void
	 */
	public function testExplicitStatusListReplacesTheDefault(): void {
		$this->withParams(['status' => 'replayed, discarded']);
		$this->orObjectService->method('findAll')->willReturn(
			[
				'results' => [
					ObjectServiceMockBuilder::objectEntity($this, ['status' => 'failed'], 'e1'),
					ObjectServiceMockBuilder::objectEntity($this, ['status' => 'replayed'], 'e2'),
					ObjectServiceMockBuilder::objectEntity($this, ['status' => 'discarded'], 'e3'),
				],
			]
		);

		$data = $this->controller->index()->getData();

		$this->assertSame(
			['replayed', 'discarded'],
			array_column($data['results'], 'status')
		);
	}//end testExplicitStatusListReplacesTheDefault()

	/**
	 * A long error is previewed at 200 characters plus an ellipsis.
	 *
	 * @return void
	 */
	public function testLongErrorIsTruncatedInThePreview(): void {
		$this->withParams([]);
		$this->orObjectService->method('findAll')->willReturn(
			[
				'results' => [
					ObjectServiceMockBuilder::objectEntity($this, ['status' => 'failed', 'error' => str_repeat('x', 250)], 'e1'),
					ObjectServiceMockBuilder::objectEntity($this, ['status' => 'failed', 'error' => 'short'], 'e2'),
				],
			]
		);

		$rows = $this->controller->index()->getData()['results'];

		$this->assertSame(str_repeat('x', 200) . '…', $rows[0]['errorPreview']);
		$this->assertSame('short', $rows[1]['errorPreview']);
	}//end testLongErrorIsTruncatedInThePreview()
}//end class
