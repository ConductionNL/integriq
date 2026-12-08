<?php

/**
 * Unit tests for StandardProtocolPaths.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Middleware\Support
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Middleware\Support;

use OCA\Integriq\Middleware\Support\StandardProtocolPaths;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * App-relative path resolution.
 */
#[CoversClass(StandardProtocolPaths::class)]
final class StandardProtocolPathsTest extends TestCase {

	/**
	 * A request path under the app root is cut to the app-relative part; others get a leading slash.
	 *
	 * @return void
	 */
	public function testAppRelative(): void {
		$this->assertSame('/api/x', StandardProtocolPaths::appRelative(path: '/index.php/apps/integriq/api/x'));
		$this->assertSame('/api/x', StandardProtocolPaths::appRelative(path: 'api/x'));
	}//end testAppRelative()
}//end class
