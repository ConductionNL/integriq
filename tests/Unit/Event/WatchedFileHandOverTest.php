<?php

/**
 * The path a watched-folder hand-over announces when no owner is configured.
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @spec openspec/specs/data-infra-connectors/spec.md#requirement-a-watched-folder-hands-a-file-to-a-named-intake-through-a-typed-event-req-sftp-005
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Event;

use OCA\Integriq\Event\WatchedFileArrivedEvent;
use OCA\Integriq\Event\WatchedFileHandOver;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\Files\File;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * Without an owner the file's absolute path is announced without its leading slash.
 */
#[CoversClass(WatchedFileHandOver::class)]
final class WatchedFileHandOverTest extends TestCase {

	/**
	 * A source without an owner announces the path as found, relative, and
	 * returns the reference the intake app accepted with.
	 *
	 * @return void
	 */
	public function testWithoutAnOwnerThePathIsOnlyMadeRelative(): void {
		$file = $this->createMock(File::class);
		$file->method('getId')->willReturn(42);
		$file->method('getPath')->willReturn('/bob/files/Inbox/scan.pdf');

		$seen = null;
		$dispatcher = $this->createMock(IEventDispatcher::class);
		$dispatcher->expects($this->once())->method('dispatchTyped')->willReturnCallback(
			static function (WatchedFileArrivedEvent $event) use (&$seen): void {
				$seen = $event;
				$event->accept('filinq', 'batch-7');
			}
		);

		$reference = (new WatchedFileHandOver(dispatcher: $dispatcher))->handOver(
			synchronization: ['id' => 'sync-1', 'sourceConfig' => ['intakeApp' => 'filinq']],
			source: ['id' => 'source-1', 'configuration' => []],
			file: $file
		);

		$this->assertSame('batch-7', $reference);
		$this->assertInstanceOf(WatchedFileArrivedEvent::class, $seen);
		$this->assertSame('bob/files/Inbox/scan.pdf', $seen->getPath());
		$this->assertSame('', $seen->getOwnerUid());
	}//end testWithoutAnOwnerThePathIsOnlyMadeRelative()
}//end class
