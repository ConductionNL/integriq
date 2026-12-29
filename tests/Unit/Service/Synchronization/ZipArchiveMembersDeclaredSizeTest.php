<?php

/**
 * Tests that a member is read no further than its declared size.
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

use OCA\Integriq\Service\Synchronization\ZipArchiveMembers;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * A small archive no longer allocates the whole byte budget, and a lying size is caught.
 */
#[CoversClass(\OCA\Integriq\Service\Synchronization\ZipArchiveMembers::class)]
class ZipArchiveMembersDeclaredSizeTest extends TestCase {

	/**
	 * A small archive under the default 256 MiB budget unpacks without a budget-sized allocation.
	 *
	 * @return void
	 */
	public function testASmallArchiveDoesNotAllocateTheWholeBudget(): void {
		$bytes = ZipArchiveMembersTest::archive(['a.json' => '{"a":1}', 'b.json' => str_repeat('x', 2048)]);

		memory_reset_peak_usage();
		$before = memory_get_peak_usage();
		$members = (new ZipArchiveMembers())->read($bytes);
		$growth = memory_get_peak_usage() - $before;

		$this->assertSame('{"a":1}', $members[0]['body']);
		$this->assertSame(2048, strlen($members[1]['body']));
		$this->assertLessThan(8 * 1024 * 1024, $growth);
	}//end testASmallArchiveDoesNotAllocateTheWholeBudget()

	/**
	 * A member that unpacks to more than its header declares is refused.
	 *
	 * @return void
	 */
	public function testAMemberLargerThanItsDeclaredSizeIsRefused(): void {
		$bytes = self::withDeclaredSize(ZipArchiveMembersTest::archive(['a.json' => str_repeat('x', 500)]), 10);

		$this->expectException(RuntimeException::class);
		$this->expectExceptionMessage('more than its declared 10 bytes');

		(new ZipArchiveMembers())->read($bytes);
	}//end testAMemberLargerThanItsDeclaredSizeIsRefused()

	/**
	 * A member that declares less than the budget but unpacks past it is still refused by the budget.
	 *
	 * @return void
	 */
	public function testAMemberDeclaringMoreThanTheBudgetIsRefusedByTheBudget(): void {
		$bytes = ZipArchiveMembersTest::archive(['a.json' => str_repeat('x', 500)]);

		$this->expectException(RuntimeException::class);
		$this->expectExceptionMessage('more than 100 bytes');

		(new ZipArchiveMembers(maxTotalBytes: 100))->read($bytes);
	}//end testAMemberDeclaringMoreThanTheBudgetIsRefusedByTheBudget()

	/**
	 * An archive whose single member's uncompressed size is rewritten in both headers.
	 *
	 * @param string $bytes    A one-member archive.
	 * @param int    $declared The size to declare.
	 *
	 * @return string The patched archive.
	 */
	private static function withDeclaredSize(string $bytes, int $declared): string {
		$size = pack('V', $declared);
		$local = strpos($bytes, "PK\x03\x04");
		$central = strpos($bytes, "PK\x01\x02");
		self::assertNotFalse($local);
		self::assertNotFalse($central);

		$bytes = substr_replace($bytes, $size, ($local + 22), 4);

		return substr_replace($bytes, $size, ($central + 24), 4);
	}//end withDeclaredSize()
}//end class
