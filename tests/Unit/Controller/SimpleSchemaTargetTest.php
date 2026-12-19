<?php

/**
 * Unit tests for SimpleSchemaTarget: an endpoint's register/schema target id.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Controller
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Controller;

use OCA\Integriq\Controller\SimpleSchemaTarget;
use PHPUnit\Framework\TestCase;

/**
 * Reading and validating a "register/schema" target.
 */
class SimpleSchemaTargetTest extends TestCase {

	public function testAWellFormedTargetSplitsIntoRegisterAndSchema(): void {
		$target = SimpleSchemaTarget::fromEndpoint(['endpoint' => '/api/pets', 'targetId' => '4/12']);
		$this->assertTrue($target->isWellFormed());
		$this->assertSame(4, $target->register());
		$this->assertSame(12, $target->schema());
		$this->assertSame(['endpoint' => '/api/pets', 'register' => 4, 'schema' => 12], $target->logContext());

	}//end testAWellFormedTargetSplitsIntoRegisterAndSchema()

	public function testTargetsThatAreNotTwoNumbersAreMalformed(): void {
		foreach (['4', '4/12/1', 'pets/12', '4/', ''] as $id) {
			$this->assertFalse(SimpleSchemaTarget::fromEndpoint(['targetId' => $id])->isWellFormed(), $id);
		}

	}//end testTargetsThatAreNotTwoNumbersAreMalformed()

	public function testMissingKeysDefaultToEmpty(): void {
		$target = SimpleSchemaTarget::fromEndpoint([]);
		$this->assertSame('', $target->endpoint);
		$this->assertSame('', $target->targetId);
		$this->assertSame([''], $target->parts());

	}//end testMissingKeysDefaultToEmpty()
}//end class
