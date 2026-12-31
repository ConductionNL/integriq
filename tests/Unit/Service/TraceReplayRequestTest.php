<?php

/**
 * Unit tests for TraceReplayRequest, the replay request read from an original
 * trace.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @spec openspec/specs/execution-trace/spec.md
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service;

use OCA\Integriq\Service\TraceReplayRequest;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * The replay request copies the entry point, its id and the steps from the
 * original trace, and starts unforced with no actor.
 */
#[CoversClass(TraceReplayRequest::class)]
final class TraceReplayRequestTest extends TestCase {

	/**
	 * A full trace gives its entry point, id and steps.
	 *
	 * @return void
	 */
	public function testItReadsTheOriginalTrace(): void {
		$steps   = [['type' => 'mapping', 'id' => 'm-1'], ['type' => 'rule', 'id' => 'r-2']];
		$request = new TraceReplayRequest(original: ['entryPoint' => 'synchronization', 'entryPointId' => 'sync-7', 'steps' => $steps]);

		$this->assertSame(expected: 'synchronization', actual: $request->entryPoint);
		$this->assertSame(expected: 'sync-7', actual: $request->entryPointId);
		$this->assertSame(expected: $steps, actual: $request->steps);
		$this->assertFalse(condition: $request->force);
		$this->assertSame(expected: '', actual: $request->actorUid);
	}//end testItReadsTheOriginalTrace()

	/**
	 * An empty trace gives an empty entry point, no id and no steps.
	 *
	 * @return void
	 */
	public function testAnEmptyTraceGivesEmptyValues(): void {
		$request = new TraceReplayRequest(original: []);

		$this->assertSame(expected: '', actual: $request->entryPoint);
		$this->assertNull(actual: $request->entryPointId);
		$this->assertSame(expected: [], actual: $request->steps);
	}//end testAnEmptyTraceGivesEmptyValues()

	/**
	 * A numeric entry point becomes a string and a scalar steps value a list.
	 *
	 * @return void
	 */
	public function testItCastsLooseValues(): void {
		$request = new TraceReplayRequest(original: ['entryPoint' => 42, 'steps' => 'one']);

		$this->assertSame(expected: '42', actual: $request->entryPoint);
		$this->assertSame(expected: ['one'], actual: $request->steps);
	}//end testItCastsLooseValues()

	/**
	 * The caller marks a replay forced and names its actor afterwards.
	 *
	 * @return void
	 */
	public function testForceAndActorAreSetByTheCaller(): void {
		$request           = new TraceReplayRequest(original: ['entryPoint' => 'job']);
		$request->force    = true;
		$request->actorUid = 'admin';

		$this->assertTrue(condition: $request->force);
		$this->assertSame(expected: 'admin', actual: $request->actorUid);
	}//end testForceAndActorAreSetByTheCaller()
}//end class
