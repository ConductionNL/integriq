<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 */

namespace OCA\Integriq\Tests\Unit\Service\Helper;

use OCA\Integriq\Service\Helper\FlowToken;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * The four snapshot pairs of a flow token: each amended snapshot starts as
 * a copy of its original and is changed on its own, and serialising writes
 * all eight under their names.
 */
#[CoversClass(\OCA\Integriq\Service\Helper\FlowToken::class)]
final class FlowTokenSnapshotsTest extends TestCase {

	/**
	 * Proves the scenario named below.
	 *
	 * @spec openspec/specs/flow-token-helper/spec.md#scenario-amended-seeds-from-original-at-construction
	 *
	 * @return void
	 */
	public function testEachAmendedSnapshotStartsAsItsOriginal(): void {
		$token = new FlowToken(
			requestOriginal: ['method' => 'POST'],
			responseOriginal: ['status' => 201],
			syncInputOriginal: ['in' => 1],
			syncOutputOriginal: ['out' => 2]
		);

		$this->assertSame(['method' => 'POST'], $token->getRequestAmended());
		$this->assertSame(['status' => 201], $token->getResponseAmended());
		$this->assertSame(['in' => 1], $token->getSyncInputAmended());
		$this->assertSame(['out' => 2], $token->getSyncOutputAmended());
	}

	public function testAmendingASyncSnapshotLeavesItsOriginal(): void {
		$token = new FlowToken(syncInputOriginal: ['in' => 1], syncOutputOriginal: ['out' => 2]);

		$this->assertSame(['in' => 9], $token->setSyncInputAmended(syncInputAmended: ['in' => 9]));
		$this->assertSame(['out' => 8], $token->setSyncOutputAmended(syncOutputAmended: ['out' => 8]));

		$this->assertSame(['in' => 9], $token->getSyncInputAmended());
		$this->assertSame(['in' => 1], $token->getSyncInputOriginal());
		$this->assertSame(['out' => 8], $token->getSyncOutputAmended());
		$this->assertSame(['out' => 2], $token->getSyncOutputOriginal());
	}

	/**
	 * Proves the scenario named below.
	 *
	 * @spec openspec/specs/flow-token-helper/spec.md#scenario-serialise-round-trips-an-8-key-array
	 *
	 * @return void
	 */
	public function testSerialisingWritesEverySnapshotByName(): void {
		$token = new FlowToken(requestOriginal: ['method' => 'GET'], responseOriginal: ['status' => 200], syncInputOriginal: ['a' => 1]);
		$token->setRequestAmended(requestAmended: ['method' => 'PUT']);
		$token->setSyncOutputAmended(syncOutputAmended: ['z' => 26]);

		$this->assertSame(
			[
				'requestOriginal' => ['method' => 'GET'],
				'requestAmended' => ['method' => 'PUT'],
				'responseOriginal' => ['status' => 200],
				'responseAmended' => ['status' => 200],
				'syncInputOriginal' => ['a' => 1],
				'syncInputAmended' => ['a' => 1],
				'syncOutputOriginal' => [],
				'syncOutputAmended' => ['z' => 26],
			],
			$token->__serialize()
		);
		$this->assertStringContainsString('s:17:"syncOutputAmended";a:1:{s:1:"z";i:26;}', serialize($token));
	}

	/**
	 * An array handed to the request setter is stored and returned as it came.
	 *
	 * @spec openspec/specs/flow-token-helper/spec.md#scenario-array-argument-is-stored-verbatim
	 *
	 * @return void
	 */
	public function testAnArrayRequestIsStoredVerbatim(): void {
		$request = ['method' => 'GET', 'parameters' => ['x' => 1]];
		$token   = new FlowToken();

		$this->assertSame($request, $token->setRequestOriginal(requestOriginal: $request));
		$this->assertSame($request, $token->getRequestOriginal());
	}

	/**
	 * The sync input and output setters keep what they are given, an empty output included.
	 *
	 * @spec openspec/specs/flow-token-helper/spec.md#scenario-setsyncinputoriginal-stores-verbatim
	 * @spec openspec/specs/flow-token-helper/spec.md#scenario-setsyncoutputoriginal-allows-empty-array
	 *
	 * @return void
	 */
	public function testSyncOriginalsAreStoredVerbatim(): void {
		$token = new FlowToken(syncOutputOriginal: ['old' => true]);

		$token->setSyncInputOriginal(syncInputOriginal: ['records' => [1, 2, 3]]);
		$token->setSyncOutputOriginal(syncOutputOriginal: []);

		$this->assertSame(['records' => [1, 2, 3]], $token->getSyncInputOriginal());
		$this->assertSame([], $token->getSyncOutputOriginal());
	}

	/**
	 * Setting the original again leaves an amended snapshot as it was rewritten.
	 *
	 * @spec openspec/specs/flow-token-helper/spec.md#scenario-re-setting-original-does-not-re-seed-amended
	 *
	 * @return void
	 */
	public function testResettingTheOriginalDoesNotReseedTheAmended(): void {
		$token = new FlowToken(requestOriginal: ['a' => 1]);
		$token->setRequestAmended(requestAmended: ['b' => 2]);

		$token->setRequestOriginal(requestOriginal: ['c' => 3]);

		$this->assertSame(['c' => 3], $token->getRequestOriginal());
		$this->assertSame(['b' => 2], $token->getRequestAmended());
	}
}
