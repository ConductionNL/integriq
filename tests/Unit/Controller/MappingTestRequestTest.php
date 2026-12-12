<?php

/**
 * Unit tests for MappingTestRequest.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Controller
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Controller;

use OCA\Integriq\Controller\MappingTestRequest;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * A mapping test validates only with a schema and a validation request.
 */
#[CoversClass(MappingTestRequest::class)]
final class MappingTestRequestTest extends TestCase {

	/**
	 * Validation needs both a resolved schema and the validation flag.
	 *
	 * @return void
	 */
	public function testValidatesNeedsSchemaAndFlag(): void {
		$request = new MappingTestRequest();
		$this->assertFalse($request->validates());

		$request->data = ['validation' => true];
		$this->assertFalse($request->validates());

		$request->schema = new \stdClass();
		$this->assertTrue($request->validates());

		$request->data = ['validation' => false];
		$this->assertFalse($request->validates());
	}//end testValidatesNeedsSchemaAndFlag()
}//end class
