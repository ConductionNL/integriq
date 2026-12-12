<?php

/**
 * PdokWmsClientMock's map tile.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Adapters\Pdok
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git-id>
 *
 * @link https://conduction.nl
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Adapters\Pdok;

use OCA\Integriq\Adapters\Pdok\PdokWmsClientMock;
use OCA\Integriq\Tests\Support\FunctionShadow;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * The mock serves a transparent PNG, and an empty tile when that cannot be decoded.
 */
#[CoversClass(PdokWmsClientMock::class)]
final class PdokWmsClientMockTest extends TestCase {

	protected function tearDown(): void {
		FunctionShadow::reset();
		parent::tearDown();
	}//end tearDown()

	public function testTheMapIsATransparentPng(): void {
		$png = (new PdokWmsClientMock())->getMap(dataset: 'bgt', layer: 'pand', bbox: [0, 0, 1, 1]);

		$this->assertStringStartsWith("\x89PNG\r\n\x1a\n", $png);
	}//end testTheMapIsATransparentPng()

	public function testAnUndecodableTileIsEmpty(): void {
		FunctionShadow::override('base64_decode', static fn (): bool => false);

		$this->assertSame('', (new PdokWmsClientMock())->getMap(dataset: 'bgt', layer: 'pand', bbox: [0, 0, 1, 1]));
	}//end testAnUndecodableTileIsEmpty()
}//end class
