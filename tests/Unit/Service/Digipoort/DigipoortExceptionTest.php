<?php

/**
 * Integriq — DigipoortException tests.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service\Digipoort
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

namespace OCA\Integriq\Tests\Unit\Service\Digipoort;

use OCA\Integriq\Service\Digipoort\DigipoortException;
use PHPUnit\Framework\Attributes\CoversClass;
use RuntimeException;
use PHPUnit\Framework\TestCase;

/**
 * DigipoortException.
 */
#[CoversClass(\OCA\Integriq\Service\Digipoort\DigipoortException::class)]
class DigipoortExceptionTest extends TestCase {
	/**
	 * The exception keeps its message, retryability and cause.
	 *
	 * @return void
	 */
	public function testItKeepsMessageRetryabilityAndCause(): void {
		$cause = new RuntimeException(message: 'tls');
		$e     = new DigipoortException(message: 'delivery failed', retryable: false, previous: $cause);

		$this->assertSame('delivery failed', $e->getMessage());
		$this->assertFalse($e->retryable);
		$this->assertSame($cause, $e->getPrevious());
		$this->assertTrue((new DigipoortException(message: 'x'))->retryable);
	}//end testItKeepsMessageRetryabilityAndCause()
}//end class
