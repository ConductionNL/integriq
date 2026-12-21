<?php

/**
 * Integriq ParameterRangeMiddleware.
 *
 * Nextcloud's dispatcher range-checks every int controller parameter named
 * `limit` (1 to 500, and any `int<min, max>` docblock range) before the
 * controller runs and throws ParameterOutOfRangeException. Unhandled, that is
 * a bare HTML 500 page for `?limit=0`, `?limit=1000` or `?limit=abc`. This
 * middleware answers it as the client error it is: 400 with the parameter,
 * the value it became and the allowed range. Ported from OpenRegister.
 *
 * @category Middleware
 * @package  OCA\Integriq\Middleware
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * @link https://www.integriq.nl
 *
 * @spec openspec/specs/api-contract/spec.md#requirement-an-out-of-range-parameter-is-a-client-error
 */

declare(strict_types=1);

namespace OCA\Integriq\Middleware;

use OCP\AppFramework\Http;
use OCP\AppFramework\Http\JSONResponse;
use OCP\AppFramework\Http\ParameterOutOfRangeException;
use OCP\AppFramework\Http\Response;
use OCP\AppFramework\Middleware;
use Throwable;

/**
 * Turns the dispatcher's out-of-range parameter into a 400 JSON answer.
 *
 * @spec openspec/specs/api-contract/spec.md#requirement-an-out-of-range-parameter-is-a-client-error
 */
class ParameterRangeMiddleware extends Middleware {
	/**
	 * Answer an out-of-range parameter with 400; let every other exception through.
	 *
	 * @param mixed     $controller The controller.
	 * @param string    $methodName The method.
	 * @param Throwable $exception  What was thrown (Throwable accepts both OCP's Exception and newer Throwable signatures).
	 *
	 * @return Response The 400 answer.
	 *
	 * @throws Throwable Anything that is not an out-of-range parameter.
	 *
	 * @SuppressWarnings(PHPMD.UnusedFormalParameter) The signature is fixed by OCP's Middleware; only the exception decides the answer.
	 *
	 * @spec openspec/specs/api-contract/spec.md#requirement-an-out-of-range-parameter-is-a-client-error
	 */
	public function afterException($controller, $methodName, Throwable $exception): Response {
		if ($exception instanceof ParameterOutOfRangeException === false) {
			throw $exception;
		}

		return new JSONResponse(data: $this->outOfRange(exception: $exception), statusCode: Http::STATUS_BAD_REQUEST);
	}//end afterException()

	/**
	 * The 400 body naming the parameter, its value and the allowed range.
	 *
	 * @param ParameterOutOfRangeException $exception The refusal.
	 *
	 * @return array<string, mixed> The body.
	 */
	private function outOfRange(ParameterOutOfRangeException $exception): array {
		return [
			'error'     => 'parameter_out_of_range',
			'parameter' => $exception->getParameterName(),
			'value'     => $exception->getActualValue(),
			'min'       => $exception->getMinValue(),
			'max'       => $exception->getMaxValue(),
		];
	}//end outOfRange()
}//end class
