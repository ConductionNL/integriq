<?php

/**
 * A watched file goes to the intake app or the mapping target.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service\WatchedFolder
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\WatchedFolder;

use OCA\Integriq\Event\WatchedFileHandOver;
use OCA\Integriq\Service\WatchedFolder\WatchedFileDelivery;
use OCA\Integriq\Service\WatchedFolder\WatchedFileWriter;
use OCA\Integriq\Service\WatchedFolder\WatchedFolder;
use OCP\Files\File;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * deliver(): intake hand-over, mapping write, and a mapping without a target.
 */
#[CoversClass(WatchedFileDelivery::class)]
#[UsesClass(WatchedFolder::class)]
class WatchedFileDeliveryTest extends TestCase {

	/**
	 * A mapping target writes the draft object to the named register and schema.
	 *
	 * @return void
	 */
	public function testAMappingTargetWritesTheFile(): void {
		$file = $this->createMock(File::class);
		$watched = new WatchedFolder(['targetId' => 'reg/schema'], []);
		$writer = $this->createMock(WatchedFileWriter::class);
		$writer->expects($this->once())->method('write')
			->with($watched, $file, $this->isType('array'))
			->willReturn('obj-1');
		$handOver = $this->createMock(WatchedFileHandOver::class);
		$handOver->expects($this->never())->method('handOver');

		$this->assertSame('obj-1', (new WatchedFileDelivery(writer: $writer, handOver: $handOver))->deliver($watched, $file));
	}//end testAMappingTargetWritesTheFile()

	/**
	 * A mapping without a register and schema is refused, and nothing is written.
	 *
	 * @return void
	 */
	public function testAMappingWithoutATargetIsRefused(): void {
		$writer = $this->createMock(WatchedFileWriter::class);
		$writer->expects($this->never())->method('write');
		$handOver = $this->createMock(WatchedFileHandOver::class);
		$handOver->expects($this->never())->method('handOver');

		$this->expectException(RuntimeException::class);
		$this->expectExceptionMessage('The synchronization names no target register and schema.');

		(new WatchedFileDelivery(writer: $writer, handOver: $handOver))->deliver(new WatchedFolder(['targetId' => 'only-one-part'], []), $this->createMock(File::class));
	}//end testAMappingWithoutATargetIsRefused()
}//end class
