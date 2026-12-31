<?php

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\Adapter\DataInfra\RemoteFiles;

use OCA\Integriq\Service\Adapter\DataInfra\RemoteFiles\RemoteFileEntry;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * RemoteFileEntry is one file in a remote listing.
 */
#[CoversClass(\OCA\Integriq\Service\Adapter\DataInfra\RemoteFiles\RemoteFileEntry::class)]
final class RemoteFileEntryTest extends TestCase {

	/**
	 * The array form carries every field and is never a directory.
	 *
	 * @return void
	 */
	public function testToArrayCarriesEveryField(): void {
		$entry = new RemoteFileEntry(name: 'a.csv', path: '/in/a.csv', size: 12, modifiedAt: 1700000000);

		$this->assertSame(
			[
				'name'        => 'a.csv',
				'path'        => '/in/a.csv',
				'size'        => 12,
				'modifiedAt'  => 1700000000,
				'isDirectory' => false,
			],
			$entry->toArray()
		);
	}//end testToArrayCarriesEveryField()

	/**
	 * Size and modification time are optional and read back as null.
	 *
	 * @return void
	 */
	public function testSizeAndTimeDefaultToNull(): void {
		$entry = new RemoteFileEntry(name: 'a', path: '/a');

		$this->assertNull($entry->size);
		$this->assertNull($entry->modifiedAt);
		$this->assertNull($entry->toArray()['size']);
	}//end testSizeAndTimeDefaultToNull()

	/**
	 * The version joins the modification time and the size, so a change to either shows.
	 *
	 * @return void
	 */
	public function testVersionJoinsTimeAndSize(): void {
		$this->assertSame('1700000000:12', (new RemoteFileEntry('a', '/a', 12, 1700000000))->version());
		$this->assertSame(':12', (new RemoteFileEntry('a', '/a', 12, null))->version());
		$this->assertSame('5:', (new RemoteFileEntry('a', '/a', null, 5))->version());
		$this->assertSame(':', (new RemoteFileEntry('a', '/a'))->version());
		$this->assertNotSame(
			(new RemoteFileEntry('a', '/a', 1, 2))->version(),
			(new RemoteFileEntry('a', '/a', 1, 3))->version()
		);
	}//end testVersionJoinsTimeAndSize()
}//end class
