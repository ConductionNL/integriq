<?php

/**
 * TargetOwnerField keeps the source's owner out of a target write.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service\Synchronization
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

namespace OCA\Integriq\Tests\Unit\Service\Synchronization;

use OCA\Integriq\Service\Synchronization\TargetOwnerField;
use PHPUnit\Framework\TestCase;

/**
 * Tests for TargetOwnerField.
 */
class TargetOwnerFieldTest extends TestCase {
	/**
	 * An object read from another OpenRegister loses only its owner.
	 *
	 * @return void
	 */
	public function testTheOwnerOfAnOpenRegisterSourceObjectIsDropped(): void {
		$object = [
			'name'  => 'alice',
			'@self' => ['id' => 'f2fc510a', 'owner' => 'admin', 'published' => null],
		];

		self::assertSame(
			['name' => 'alice', '@self' => ['id' => 'f2fc510a', 'published' => null]],
			TargetOwnerField::strip(object: $object)
		);
	}//end testTheOwnerOfAnOpenRegisterSourceObjectIsDropped()

	/**
	 * An object without a `@self` block is written as it is.
	 *
	 * @return void
	 */
	public function testAPlainObjectIsUntouched(): void {
		self::assertSame(['name' => 'bob', 'owner' => 'kept'], TargetOwnerField::strip(object: ['name' => 'bob', 'owner' => 'kept']));
	}//end testAPlainObjectIsUntouched()

	/**
	 * A `@self` that is not a block is left alone.
	 *
	 * @return void
	 */
	public function testANonArraySelfIsUntouched(): void {
		self::assertSame(['@self' => 'x'], TargetOwnerField::strip(object: ['@self' => 'x']));
	}//end testANonArraySelfIsUntouched()
}//end class
