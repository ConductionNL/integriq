<?php

/**
 * A SCIM read starts at the first page, with nothing read yet.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Directory
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2
 *
 * @spec openspec/changes/archive/2026-10-07-directory-and-group-sync/specs/directory-sync/spec.md#requirement-a-directory-connection-synchronises-users-and-groups-req-ds-001
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Directory;

use OCA\Integriq\Directory\ScimRead;
use OCA\OpenRegister\Db\ObjectEntity;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * The starting state of one paged SCIM read.
 */
#[CoversClass(ScimRead::class)]
final class ScimReadTest extends TestCase {

	// phpcs:disable PEAR.Commenting.FunctionComment.Missing -- arrange/act/assert PHPUnit conventions.

	public function testAReadStartsAtTheFirstPageOfTwoHundredWithNoRows(): void {
		$connection = new ObjectEntity();
		$read = new ScimRead(connection: $connection, endpoint: '/scim/v2/Users');

		$this->assertSame(expected: 200, actual: $read->pageSize);
		$this->assertSame(expected: 1, actual: $read->startIndex);
		$this->assertSame(expected: [], actual: $read->rows);
		$this->assertSame(expected: '/scim/v2/Users', actual: $read->endpoint);
		$this->assertSame(expected: $connection, actual: $read->connection);
	}//end testAReadStartsAtTheFirstPageOfTwoHundredWithNoRows()

	public function testThePagingStateMovesWhileTheConnectionStaysFixed(): void {
		$read = new ScimRead(connection: new ObjectEntity(), endpoint: '/Users');
		$read->rows[] = ['userName' => 'ada'];
		$read->startIndex += $read->pageSize;

		$this->assertSame(expected: 201, actual: $read->startIndex);
		$this->assertSame(expected: [['userName' => 'ada']], actual: $read->rows);
	}//end testThePagingStateMovesWhileTheConnectionStaysFixed()
}//end class
