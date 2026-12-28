<?php

/**
 * MockAccess — lets a static test helper build a mock through the test case.
 *
 * PHPUnit 13 made TestCase::getMockBuilder() protected, so a helper that is handed the
 * running test can no longer call it directly.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Helpers
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2024 Conduction B.V.
 * @license   EUPL-1.2
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Helpers;

use PHPUnit\Framework\MockObject\MockBuilder;
use PHPUnit\Framework\TestCase;

/**
 * Reaches the protected mock factory of a test case for the helpers in tests/.
 */
final class MockAccess
{
	/**
	 * Start a mock builder for a class on behalf of the given test case.
	 *
	 * @param TestCase $test      The running test.
	 * @param string   $className The class or interface to mock.
	 *
	 * @return MockBuilder The builder, as the test case would have returned it.
	 */
	public static function builder(TestCase $test, string $className): MockBuilder
	{
		$open = \Closure::bind(
			static fn (TestCase $case, string $name): MockBuilder => $case->getMockBuilder($name),
			null,
			TestCase::class
		);

		return $open($test, $className);
	}//end builder()
}//end class
