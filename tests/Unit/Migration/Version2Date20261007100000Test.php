<?php

/**
 * Unit tests for the migration that re-keys opt-outs by purpose.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Migration
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Migration;

use OCA\Integriq\Db\OptOut;
use OCA\Integriq\Db\OptOutMapper;
use OCA\Integriq\Migration\Version2Date20261007100000;
use OCA\Integriq\Outbound\Identity\OptOutRowBuilder;
use OCP\DB\ISchemaWrapper;
use OCP\Migration\IOutput;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * Re-keying opt-outs: unchanged rows are skipped, failing saves are reported.
 */
#[CoversClass(\OCA\Integriq\Migration\Version2Date20261007100000::class)]
class Version2Date20261007100000Test extends TestCase {

	/**
	 * Only rows the builder re-keyed are saved; a failing save is a warning, not a count.
	 *
	 * @return void
	 */
	public function testRekeysRowsAndReportsFailingSaves(): void {
		$unchanged = new OptOut();
		$unchanged->setId(1);
		$saved = new OptOut();
		$saved->setId(2);
		$failing = new OptOut();
		$failing->setId(3);

		$mapper = $this->createMock(OptOutMapper::class);
		$mapper->method('findWithPurpose')->willReturn([$unchanged, $saved, $failing]);
		$mapper->expects($this->exactly(2))->method('update')->willReturnCallback(
			function (OptOut $row) use ($failing): OptOut {
				if ($row === $failing) {
					throw new RuntimeException('duplicate key');
				}

				return $row;
			}
		);

		$rows = $this->createMock(OptOutRowBuilder::class);
		$rows->method('rekey')->willReturnCallback(fn (OptOut $row): bool => $row !== $unchanged);

		$output = $this->createMock(IOutput::class);
		$output->expects($this->once())->method('warning')->with('Opt-out 3 kept its old key: duplicate key');
		$output->expects($this->once())->method('info')->with('Opt-outs re-keyed by purpose: 1');

		$migration = new Version2Date20261007100000($mapper, $rows);
		$migration->postSchemaChange($output, fn () => $this->createMock(ISchemaWrapper::class), []);
	}//end testRekeysRowsAndReportsFailingSaves()
}//end class
