<?php

/**
 * Integriq — OpenApiSourceChoice tests.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service\OpenApi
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

namespace OCA\Integriq\Tests\Unit\Service\OpenApi;

use OCA\Integriq\Service\OpenApi\OpenApiSourceChoice;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * OpenApiSourceChoice.
 */
#[CoversClass(\OCA\Integriq\Service\OpenApi\OpenApiSourceChoice::class)]
class OpenApiSourceChoiceTest extends TestCase {
	/**
	 * The choice defaults to the first server and a derived name.
	 *
	 * @return void
	 */
	public function testDefaultsAndExplicitValues(): void {
		$default = new OpenApiSourceChoice();
		$chosen  = new OpenApiSourceChoice(serverIndex: 2, name: 'Petstore');

		$this->assertSame([null, null], [$default->serverIndex, $default->name]);
		$this->assertSame([2, 'Petstore'], [$chosen->serverIndex, $chosen->name]);
	}//end testDefaultsAndExplicitValues()
}//end class
