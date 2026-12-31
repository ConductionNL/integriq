<?php

/**
 * The dead-letter projection gives an agent exactly the named metadata of a dead letter, never its payload.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service\AgentTools
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @spec openspec/changes/archive/2026-11-30-hermiq-ai-tooling/specs/openconnector-mcp-tool-surface/spec.md#requirement-req-mcp-109--the-dead-letter-read-must-be-payload-free-and-no-tool-may-return-or-accept-payload-content
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\AgentTools;

use OCA\Integriq\Service\AgentTools\DeadLetterProjection;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(DeadLetterProjection::class)]
class DeadLetterProjectionTest extends TestCase {

	/**
	 * A sync dead letter keeps its metadata and drops payload and lastResponse.
	 *
	 * @return void
	 */
	public function testASyncDeadLetterCarriesItsMetadataAndNoPayload(): void {
		$row = (new DeadLetterProjection())->project(
			store: 'sync',
			id: 'uuid-1',
			data: [
				'synchronization' => 'sync-7',
				'phase'           => 'target',
				'error'           => 'Upstream answered 502',
				'attempts'        => [['at' => 'a'], ['at' => 'b'], ['at' => 'c']],
				'retryCount'      => '2',
				'status'          => 'pending',
				'created'         => '2026-12-30T07:00:00Z',
				'payload'         => ['secret' => 'value'],
				'lastResponse'    => '<html>upstream body</html>',
				'extra'           => 'a property added later',
			]
		);

		self::assertSame(expected: DeadLetterProjection::KEYS, actual: array_keys(array: $row));
		self::assertArrayNotHasKey(key: 'payload', array: $row);
		self::assertArrayNotHasKey(key: 'lastResponse', array: $row);
		self::assertArrayNotHasKey(key: 'extra', array: $row);
		self::assertSame(expected: 'uuid-1', actual: $row['id']);
		self::assertSame(expected: 'sync', actual: $row['store']);
		self::assertSame(expected: 'sync-7', actual: $row['synchronization']);
		self::assertNull(actual: $row['subscription']);
		self::assertSame(expected: 'target', actual: $row['phase']);
		self::assertSame(expected: 'Upstream answered 502', actual: $row['error']);
		self::assertSame(expected: 3, actual: $row['attempts']);
		self::assertSame(expected: 2, actual: $row['retryCount']);
		self::assertSame(expected: 'pending', actual: $row['status']);
		self::assertSame(expected: '2026-12-30T07:00:00Z', actual: $row['created']);
		self::assertNull(actual: $row['replayedAt']);
		self::assertNull(actual: $row['discardedAt']);
	}//end testASyncDeadLetterCarriesItsMetadataAndNoPayload()

	/**
	 * An event dead letter never shows its error, even when the stored object has one.
	 *
	 * @return void
	 */
	public function testAnEventDeadLetterShowsNoError(): void {
		$row = (new DeadLetterProjection())->project(
			store: 'event',
			id: 'uuid-2',
			data: ['subscription' => 'sub-1', 'error' => 'carries payload text', 'discardedAt' => '2026-12-29']
		);

		self::assertSame(expected: DeadLetterProjection::KEYS, actual: array_keys(array: $row));
		self::assertSame(expected: 'event', actual: $row['store']);
		self::assertSame(expected: 'sub-1', actual: $row['subscription']);
		self::assertNull(actual: $row['error']);
		self::assertSame(expected: '2026-12-29', actual: $row['discardedAt']);
	}//end testAnEventDeadLetterShowsNoError()

	/**
	 * Missing or non-scalar fields become null, and a missing retry count is zero.
	 *
	 * @return void
	 */
	public function testMissingAndNonScalarFieldsBecomeNull(): void {
		$row = (new DeadLetterProjection())->project(
			store: 'sync',
			id: 'uuid-3',
			data: [
				'synchronization' => 42,
				'phase'           => ['not', 'a', 'string'],
				'error'           => ['message' => 'structured'],
				'attempts'        => 'three',
				'status'          => true,
			]
		);

		self::assertSame(expected: '42', actual: $row['synchronization']);
		self::assertNull(actual: $row['phase']);
		self::assertNull(actual: $row['error']);
		self::assertNull(actual: $row['attempts']);
		self::assertSame(expected: 0, actual: $row['retryCount']);
		self::assertNull(actual: $row['status']);
		self::assertNull(actual: $row['created']);
	}//end testMissingAndNonScalarFieldsBecomeNull()

	/**
	 * An error up to the fixed length stays whole; a longer one is cut there with an ellipsis.
	 *
	 * @return void
	 */
	public function testALongErrorIsCutAtTheFixedLength(): void {
		$projection = new DeadLetterProjection();
		$exact      = str_repeat(string: 'é', times: DeadLetterProjection::ERROR_LENGTH);

		self::assertSame(expected: $exact, actual: $projection->truncate(value: $exact));
		self::assertSame(expected: $exact.'…', actual: $projection->truncate(value: $exact.'xyz'));

		$row = $projection->project(store: 'sync', id: 'uuid-4', data: ['error' => str_repeat(string: 'a', times: 500)]);
		self::assertSame(expected: DeadLetterProjection::ERROR_LENGTH + 1, actual: mb_strlen(string: $row['error']));
		self::assertStringEndsWith(suffix: '…', string: $row['error']);
	}//end testALongErrorIsCutAtTheFixedLength()
}//end class
