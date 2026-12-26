<?php

/**
 * JobClassMigrationRun: the counters a job-class migration run keeps.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Repair
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @link https://www.Integriq.nl
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Repair;

use OCA\Integriq\Repair\JobClassMigrationRun;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * A migrated row counts as migrated, a failed row as failed, and an untouched row as neither.
 */
#[CoversClass(JobClassMigrationRun::class)]
class JobClassMigrationRunTest extends TestCase {

	/**
	 * A fresh run has counted nothing and starts at offset zero.
	 *
	 * @return void
	 */
	public function testAFreshRunHasCountedNothing(): void {
		$run = new JobClassMigrationRun();

		$this->assertSame(0, $run->offset);
		$this->assertSame(0, $run->migrated);
		$this->assertSame(0, $run->failed);
	}//end testAFreshRunHasCountedNothing()

	/**
	 * True counts as migrated, false as failed, and null (nothing to migrate) as neither.
	 *
	 * @return void
	 */
	public function testEachOutcomeGoesToItsOwnCounter(): void {
		$run = new JobClassMigrationRun();

		$run->count(true);
		$run->count(true);
		$run->count(false);
		$run->count(null);

		$this->assertSame(2, $run->migrated);
		$this->assertSame(1, $run->failed);
	}//end testEachOutcomeGoesToItsOwnCounter()
}//end class
