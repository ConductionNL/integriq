<?php

/**
 * Integriq — ServiceFetchRefusal tests.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service\ServiceFetch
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

namespace OCA\Integriq\Tests\Unit\Service\ServiceFetch;

use OCA\Integriq\Service\ServiceFetch\ServiceFetchRefusal;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * ServiceFetchRefusal.
 */
#[CoversClass(\OCA\Integriq\Service\ServiceFetch\ServiceFetchRefusal::class)]
class ServiceFetchRefusalTest extends TestCase {
	/**
	 * The refusal code is the message; the detail rides along.
	 *
	 * @return void
	 */
	public function testTheCodeIsTheMessage(): void {
		$refusal = new ServiceFetchRefusal(refusal: 'missing_input', detail: 'bsn');

		$this->assertSame('missing_input', $refusal->getMessage());
		$this->assertSame('bsn', $refusal->detail);
		$this->assertNull((new ServiceFetchRefusal(refusal: 'x'))->detail);
	}//end testTheCodeIsTheMessage()
}//end class
