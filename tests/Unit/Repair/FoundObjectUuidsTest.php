<?php

/**
 * Tests for FoundObjectUuids.
 *
 * @category Tests
 * @package  OCA\Integriq\Tests\Unit\Repair
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git_id>
 *
 * @link https://www.Integriq.nl
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Repair;

use OCA\Integriq\Repair\FoundObjectUuids;
use OCA\OpenRegister\Db\ObjectEntity;
use PHPUnit\Framework\TestCase;

/**
 * The uuids in an OpenRegister findAll() answer, wrapped or bare, arrays or entities.
 */
class FoundObjectUuidsTest extends TestCase {
	/**
	 * A wrapped answer of arrays and entities gives the uuids in order; empty and non-string ids are left out.
	 *
	 * @return void
	 */
	public function testWrappedMixedAnswer(): void {
		$entity = new ObjectEntity();
		$entity->setUuid('u-3');
		$found = ['results' => [['id' => 'u-1'], ['uuid' => 'u-2'], $entity, ['id' => ''], ['id' => 7], 'junk'], 'total' => 6];

		self::assertSame(expected: ['u-1', 'u-2', 'u-3'], actual: (new FoundObjectUuids())->uuids(found: $found));
	}//end testWrappedMixedAnswer()

	/**
	 * A bare list is read as is; `id` wins over `uuid`.
	 *
	 * @return void
	 */
	public function testBareList(): void {
		self::assertSame(expected: ['a'], actual: (new FoundObjectUuids())->uuids(found: [['id' => 'a', 'uuid' => 'b']]));
		self::assertSame(expected: [], actual: (new FoundObjectUuids())->uuids(found: []));
	}//end testBareList()
}//end class
