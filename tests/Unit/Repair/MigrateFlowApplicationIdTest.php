<?php

/**
 * Tests for the flow application-id migration.
 *
 * @category  Test
 * @package   OCA\Integriq\Tests\Unit\Repair
 * @author    Conduction B.V. <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 * @link      https://www.conduction.nl
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Repair;

use OCA\Integriq\Repair\MigrateFlowApplicationId;
use OCP\DB\IResult;
use OCP\IDBConnection;
use OCP\Migration\IOutput;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;

/**
 * phpcs:disable CustomSniffs.Functions.NamedParameters
 *
 * @spec exclude No canonical spec covers the flow application-id migration; integriq#5955.
 */
#[CoversClass(MigrateFlowApplicationId::class)]
final class MigrateFlowApplicationIdTest extends TestCase {

	/**
	 * A connection whose two SELECTs return the flows under the new id, then the old id.
	 *
	 * @param array<int, array<string, mixed>> $underNew Rows already on `integriq`.
	 * @param array<int, array<string, mixed>> $underOld Rows still on `openconnector`.
	 * @param array<int, array<int, mixed>>    $written  Captured UPDATE params.
	 * @param bool                             $exists   Whether the flow table exists.
	 * @param int                              $reads    Counts the SELECTs run.
	 *
	 * @return IDBConnection&\PHPUnit\Framework\MockObject\Stub
	 */
	private function db(array $underNew, array $underOld, array &$written=[], bool $exists=true, int &$reads=0) {
		$results = [];
		foreach ([$underNew, $underOld] as $rows) {
			$r = $this->createStub(IResult::class);
			$r->method('fetchAll')->willReturn($rows);
			$results[] = $r;
		}

		$db = $this->createStub(IDBConnection::class);
		$db->method('tableExists')->willReturn($exists);
		$db->method('executeQuery')->willReturnCallback(
			function () use (&$reads, $results): IResult {
				return $results[$reads++];
			}
		);
		$db->method('executeStatement')->willReturnCallback(
			function (string $sql, array $params) use (&$written): int {
				$written[] = $params;
				return 1;
			}
		);

		return $db;
	}//end db()

	/**
	 * A flow stored under the old id moves to `integriq`.
	 *
	 * @return void
	 */
	public function testMovesAFlowStoredUnderTheOldId(): void {
		$written = [];
		$db = $this->db([], [['id' => 7, 'slug' => 'jira-issues-poll', 'organisation' => 'org-1']], $written);

		$output = $this->createMock(IOutput::class);
		$output->expects(self::once())->method('info')->with(self::stringContains('1 flow(s) moved to integriq, 0 refused'));

		(new MigrateFlowApplicationId($db, $this->createStub(LoggerInterface::class)))->run($output);

		self::assertSame([['integriq', 7, 'openconnector']], $written);
	}//end testMovesAFlowStoredUnderTheOldId()

	/**
	 * A slug already taken under `integriq` in the same organisation is left alone.
	 *
	 * @return void
	 */
	public function testRefusesASlugTakenInTheSameOrganisation(): void {
		$written = [];
		$db = $this->db(
			[['id' => 1, 'slug' => 'Tempo-Worklogs-Poll', 'organisation' => 'org-1']],
			[
				['id' => 2, 'slug' => 'tempo-worklogs-poll', 'organisation' => 'org-1'],
				['id' => 3, 'slug' => 'tempo-worklogs-poll', 'organisation' => 'org-2'],
				['id' => 4, 'slug' => null, 'organisation' => 'org-1'],
			],
			$written
		);

		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects(self::once())->method('warning')->with(self::stringContains('already exists'));

		$output = $this->createMock(IOutput::class);
		$output->expects(self::once())->method('info')->with(self::stringContains('2 flow(s) moved to integriq, 1 refused'));

		(new MigrateFlowApplicationId($db, $logger))->run($output);

		self::assertSame([['integriq', 3, 'openconnector'], ['integriq', 4, 'openconnector']], $written);
	}//end testRefusesASlugTakenInTheSameOrganisation()

	/**
	 * Two old flows with the same slug and organisation: only the first moves.
	 *
	 * @return void
	 */
	public function testMovesOnlyOneOfTwoOldFlowsWithTheSameSlug(): void {
		$written = [];
		$db = $this->db(
			[],
			[
				['id' => 5, 'slug' => 'same-slug', 'organisation' => 'org-1'],
				['id' => 6, 'slug' => 'Same-Slug', 'organisation' => 'org-1'],
			],
			$written
		);

		$output = $this->createMock(IOutput::class);
		$output->expects(self::once())->method('info')->with(self::stringContains('1 flow(s) moved to integriq, 1 refused'));

		(new MigrateFlowApplicationId($db, $this->createStub(LoggerInterface::class)))->run($output);

		self::assertSame([['integriq', 5, 'openconnector']], $written);
	}//end testMovesOnlyOneOfTwoOldFlowsWithTheSameSlug()

	/**
	 * Without OpenRegister's flow table the step does nothing.
	 *
	 * @return void
	 */
	public function testDoesNothingWithoutTheFlowTable(): void {
		$written = [];
		$reads = 0;
		$db = $this->db([], [['id' => 7, 'slug' => 'x', 'organisation' => null]], $written, false, $reads);

		(new MigrateFlowApplicationId($db, $this->createStub(LoggerInterface::class)))->run($this->createStub(IOutput::class));

		self::assertSame([], $written);
		self::assertSame(0, $reads);
	}//end testDoesNothingWithoutTheFlowTable()

	/**
	 * A database error is logged and never escapes the step.
	 *
	 * @return void
	 */
	public function testADatabaseErrorNeverEscapes(): void {
		$db = $this->createStub(IDBConnection::class);
		$db->method('tableExists')->willReturn(true);
		$db->method('executeQuery')->willThrowException(new RuntimeException('down'));

		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects(self::once())->method('warning');

		$output = $this->createMock(IOutput::class);
		$output->expects(self::once())->method('info')->with(self::stringContains('nothing done'));

		(new MigrateFlowApplicationId($db, $logger))->run($output);
	}//end testADatabaseErrorNeverEscapes()
}//end class
