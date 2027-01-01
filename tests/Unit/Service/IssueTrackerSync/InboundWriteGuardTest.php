<?php

/**
 * Unit tests for InboundWriteGuard: the request-wide marker that stops the sync answering its own writes.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service\IssueTrackerSync
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @link https://www.conduction.nl
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\IssueTrackerSync;

use OCA\Integriq\Service\IssueTrackerSync\InboundWriteGuard;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * The marker is set only while an inbound write runs, is shared between instances and always cleared.
 *
 * @spec openspec/changes/archive/2026-12-20-issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-the-sync-never-answers-its-own-writes-req-its-007
 */
final class InboundWriteGuardTest extends TestCase {

	/**
	 * The guard is active inside the write only, and the write's result comes back.
	 *
	 * @return void
	 */
	public function testActiveOnlyWhileTheWriteRuns(): void {
		$guard = new InboundWriteGuard();
		$seen  = null;

		$this->assertFalse(condition: $guard->active());
		$result = $guard->during(write: function () use ($guard, &$seen): string {
			$seen = $guard->active();
			return 'saved';
		});

		$this->assertTrue(condition: $seen);
		$this->assertSame(expected: 'saved', actual: $result);
		$this->assertFalse(condition: $guard->active());
	}//end testActiveOnlyWhileTheWriteRuns()

	/**
	 * Another instance in the same request sees the marker.
	 *
	 * @return void
	 */
	public function testMarkerIsSharedBetweenInstances(): void {
		$writer   = new InboundWriteGuard();
		$listener = new InboundWriteGuard();
		$seen     = null;

		$writer->during(write: function () use ($listener, &$seen): void {
			$seen = $listener->active();
		});

		$this->assertTrue(condition: $seen);
	}//end testMarkerIsSharedBetweenInstances()

	/**
	 * A nested write does not clear the marker of the outer one.
	 *
	 * @return void
	 */
	public function testNestedWritesKeepTheMarkerUntilTheOuterEnds(): void {
		$guard  = new InboundWriteGuard();
		$during = [];

		$guard->during(write: function () use ($guard, &$during): void {
			$guard->during(write: function (): void {
			});
			$during[] = $guard->active();
		});

		$this->assertSame(expected: [true], actual: $during);
		$this->assertFalse(condition: $guard->active());
	}//end testNestedWritesKeepTheMarkerUntilTheOuterEnds()

	/**
	 * A write that throws still clears the marker, and the exception passes through.
	 *
	 * @return void
	 */
	public function testMarkerIsClearedWhenTheWriteThrows(): void {
		$guard = new InboundWriteGuard();

		try {
			$guard->during(write: static function (): never {
				throw new RuntimeException('boom');
			});
			$this->fail(message: 'The exception was swallowed.');
		} catch (RuntimeException $exception) {
			$this->assertSame(expected: 'boom', actual: $exception->getMessage());
		}

		$this->assertFalse(condition: $guard->active());
	}//end testMarkerIsClearedWhenTheWriteThrows()
}//end class
