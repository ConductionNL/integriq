<?php

/**
 * LockPath keeps every lock key within Nextcloud's lock table.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service\Lock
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

namespace OCA\Integriq\Tests\Unit\Service\Lock;

use OCA\Integriq\Service\Lock\LockPath;
use PHPUnit\Framework\TestCase;

/**
 * Tests for LockPath.
 */
class LockPathTest extends TestCase {
	/**
	 * A synchronization's uuid made the run lock 65 characters, which
	 * PostgreSQL refused, so every full run failed with "value too long".
	 *
	 * @return void
	 */
	public function testASynchronizationRunLockFitsTheLockTable(): void {
		$path = (new LockPath())->forId(prefix: 'integriq/synchronization-run/', id: '5a61953a-4ab5-446a-9a17-b0fb7c471a3e');

		self::assertLessThanOrEqual(LockPath::MAX_LENGTH, strlen($path));
		self::assertStringStartsWith('integriq/synchronization-run/', $path);
	}//end testASynchronizationRunLockFitsTheLockTable()

	/**
	 * A key that fits is left as it is, so the lock table stays readable.
	 *
	 * @return void
	 */
	public function testAShortKeyIsKeptAsItIs(): void {
		self::assertSame('integriq/registry-subscription/brp', (new LockPath())->forId(prefix: 'integriq/registry-subscription/', id: 'brp'));
	}//end testAShortKeyIsKeptAsItIs()

	/**
	 * Two long ids never share a lock.
	 *
	 * @return void
	 */
	public function testTwoLongIdsGetTwoLocks(): void {
		$prefix = 'integriq/synchronization-run/';
		$first  = (new LockPath())->forId(prefix: $prefix, id: '5a61953a-4ab5-446a-9a17-b0fb7c471a3e');
		$second = (new LockPath())->forId(prefix: $prefix, id: '5a61953a-4ab5-446a-9a17-b0fb7c471a3f');

		self::assertNotSame($first, $second);
		self::assertSame($first, (new LockPath())->forId(prefix: $prefix, id: '5a61953a-4ab5-446a-9a17-b0fb7c471a3e'));
	}//end testTwoLongIdsGetTwoLocks()

	/**
	 * Even a prefix that leaves no room for the hash is cut to the limit.
	 *
	 * @return void
	 */
	public function testAnOverlongPrefixIsCutToTheLimit(): void {
		self::assertSame(LockPath::MAX_LENGTH, strlen((new LockPath())->forId(prefix: str_repeat('p', 70), id: 'x')));
	}//end testAnOverlongPrefixIsCutToTheLimit()
}//end class
