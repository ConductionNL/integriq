<?php

/**
 * A source-call target names where a call went, for failure details.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Flow
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2
 *
 * @spec openspec/specs/flow-orchestration/spec.md#requirement-a-node-that-calls-a-source-once-per-item-dispatches-those-calls-concurrently-req-015
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Flow;

use OCA\Integriq\Flow\SourceCallTarget;
use OCA\OpenRegister\Db\ObjectEntity;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * The source, endpoint and method a failed call reports.
 */
#[CoversClass(SourceCallTarget::class)]
final class SourceCallTargetTest extends TestCase {

	// phpcs:disable PEAR.Commenting.FunctionComment.Missing -- arrange/act/assert PHPUnit conventions.

	public function testWhereNamesTheAuthoredReferenceEndpointAndMethod(): void {
		$target = new SourceCallTarget(
			reference: 'crm',
			source: new ObjectEntity(),
			endpoint: '/contacts/42',
			method: 'POST',
			accepted: [404],
			decode: 'json',
		);

		$this->assertSame(
			expected: ['source' => 'crm', 'endpoint' => '/contacts/42', 'method' => 'POST'],
			actual: $target->where()
		);
	}//end testWhereNamesTheAuthoredReferenceEndpointAndMethod()

	public function testWhereLeavesOutTheAcceptedStatusesAndDecodeMode(): void {
		$target = new SourceCallTarget(
			reference: 'crm',
			source: new ObjectEntity(),
			endpoint: '/x',
			method: 'GET',
			accepted: [404, 410],
			decode: 'raw',
		);

		$this->assertSame(expected: ['source', 'endpoint', 'method'], actual: array_keys($target->where()));
		$this->assertSame(expected: [404, 410], actual: $target->accepted);
		$this->assertSame(expected: 'raw', actual: $target->decode);
	}//end testWhereLeavesOutTheAcceptedStatusesAndDecodeMode()
}//end class
