<?php

/**
 * Tests for PeerClassGuard.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Kernel
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://www.Integriq.nl
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Kernel;

use OCA\Integriq\Kernel\PeerClassGuard;
use OCP\AppFramework\QueryException;
use PHPUnit\Framework\TestCase;

/**
 * Without OpenRegister the admin settings form and section must fail with the
 * QueryException Nextcloud's settings manager skips, never with a fatal Error
 * that turns every admin settings page into a 500.
 */
class PeerClassGuardTest extends TestCase {
	/**
	 * A loadable class passes the guard.
	 *
	 * @return void
	 */
	public function testLoadableClassPasses(): void {
		(new PeerClassGuard())->requireLoadable(className: TestCase::class, service: 'test service');
		$this->addToAssertionCount(count: 1);
	}//end testLoadableClassPasses()

	/**
	 * A class of an absent app throws a QueryException naming service and class.
	 *
	 * @return void
	 */
	public function testAbsentClassThrowsQueryException(): void {
		$this->expectException(exception: QueryException::class);
		$this->expectExceptionMessage(message: 'Integriq admin settings is not available: OCA\\AbsentPeer\\Settings\\Nothing cannot be loaded');

		(new PeerClassGuard())->requireLoadable(className: 'OCA\\AbsentPeer\\Settings\\Nothing', service: 'Integriq admin settings');
	}//end testAbsentClassThrowsQueryException()

	/**
	 * The guard is not a fatal Error: callers catching QueryException catch it.
	 *
	 * @return void
	 */
	public function testAbsentClassIsCatchableAsQueryException(): void {
		$caught = null;
		try {
			(new PeerClassGuard())->requireLoadable(className: 'OCA\\AbsentPeer\\Settings\\Nothing', service: 'Integriq admin section');
		} catch (QueryException $e) {
			$caught = $e;
		}

		$this->assertInstanceOf(expected: QueryException::class, actual: $caught);
	}//end testAbsentClassIsCatchableAsQueryException()
}//end class
