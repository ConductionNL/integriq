<?php

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Middleware;

use OCA\Integriq\Middleware\ParameterRangeMiddleware;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\JSONResponse;
use OCP\AppFramework\Http\ParameterOutOfRangeException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * An out-of-range parameter is a 400; every other exception passes through.
 *
 * @spec openspec/specs/api-contract/spec.md#requirement-an-out-of-range-parameter-is-a-client-error
 */
#[CoversClass(\OCA\Integriq\Middleware\ParameterRangeMiddleware::class)]
class ParameterRangeMiddlewareTest extends TestCase {

	/**
	 * The dispatcher's range exception becomes a 400 naming the range.
	 *
	 * @return void
	 */
	public function testAnOutOfRangeParameterIsA400NamingTheRange(): void {
		$response = (new ParameterRangeMiddleware())->afterException(
			controller: $this->createMock(originalClassName: Controller::class),
			methodName: 'optOuts',
			exception: new ParameterOutOfRangeException(parameterName: 'limit', actualValue: 1000, minValue: 1, maxValue: 500)
		);

		$this->assertInstanceOf(expected: JSONResponse::class, actual: $response);
		$this->assertSame(expected: Http::STATUS_BAD_REQUEST, actual: $response->getStatus());
		$this->assertSame(
			expected: ['error' => 'parameter_out_of_range', 'parameter' => 'limit', 'value' => 1000, 'min' => 1, 'max' => 500],
			actual: $response->getData()
		);
	}//end testAnOutOfRangeParameterIsA400NamingTheRange()

	/**
	 * Any other exception is rethrown unchanged.
	 *
	 * @return void
	 */
	public function testEveryOtherExceptionIsLeftAlone(): void {
		$this->expectException(exception: RuntimeException::class);
		$this->expectExceptionMessage(message: 'boom');

		(new ParameterRangeMiddleware())->afterException(
			controller: $this->createMock(originalClassName: Controller::class),
			methodName: 'optOuts',
			exception: new RuntimeException(message: 'boom')
		);
	}//end testEveryOtherExceptionIsLeftAlone()
}//end class
