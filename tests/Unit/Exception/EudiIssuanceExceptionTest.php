<?php

/**
 * Integriq — EudiIssuanceException tests.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Exception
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

namespace OCA\Integriq\Tests\Unit\Exception;

use OCA\Integriq\Exception\EudiIssuanceException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * EudiIssuanceException.
 */
#[CoversClass(\OCA\Integriq\Exception\EudiIssuanceException::class)]
class EudiIssuanceExceptionTest extends TestCase {
	/**
	 * The exception carries its status, code and details.
	 *
	 * @return void
	 */
	public function testItCarriesStatusCodeAndDetails(): void {
		$e = new EudiIssuanceException(message: 'bad grant', httpStatus: 401, errorCode: 'invalid_grant', details: ['field' => 'code']);

		$this->assertSame('bad grant', $e->getMessage());
		$this->assertSame(401, $e->getHttpStatus());
		$this->assertSame('invalid_grant', $e->getErrorCode());
		$this->assertSame(['field' => 'code'], $e->getDetails());
		$this->assertSame([], (new EudiIssuanceException(message: 'x'))->getDetails());
	}//end testItCarriesStatusCodeAndDetails()
}//end class
