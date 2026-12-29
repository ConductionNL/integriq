<?php

/**
 * Integriq — ConnectionStatusCheck tests.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service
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

namespace OCA\Integriq\Tests\Unit\Service;

use OCA\Integriq\Service\ConnectionStatusCheck;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * ConnectionStatusCheck.
 */
#[CoversClass(\OCA\Integriq\Service\ConnectionStatusCheck::class)]
class ConnectionStatusCheckTest extends TestCase {
	/**
	 * A declaration that is not an array reads as empty; an array is kept.
	 *
	 * @return void
	 */
	public function testANonArrayDeclarationReadsAsEmpty(): void {
		$now = '2026-12-08T00:00:00Z';

		$this->assertSame([], (new ConnectionStatusCheck(row: ['declaration' => 'oops'], now: $now))->declaration);
		$this->assertSame(['a' => 1], (new ConnectionStatusCheck(row: ['declaration' => ['a' => 1]], now: $now))->declaration);
	}//end testANonArrayDeclarationReadsAsEmpty()
}//end class
