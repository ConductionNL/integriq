<?php

/**
 * The verdict of the outbound content guard: whether it blocks and how it counts.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service\OutboundContentGuard
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @link https://www.conduction.nl
 *
 * @spec openspec/changes/archive/2026-12-20-case-publish-to-github/specs/outbound-content-guard/spec.md#requirement-a-hit-is-redacted-and-sent-to-review-req-ocg-005
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\OutboundContentGuard;

use OCA\Integriq\Service\OutboundContentGuard\GuardVerdict;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * Tests for GuardVerdict.
 */
#[CoversClass(GuardVerdict::class)]
class GuardVerdictTest extends TestCase {

	/**
	 * A verdict without findings lets the publish through.
	 *
	 * @return void
	 */
	public function testAVerdictWithoutFindingsDoesNotBlock(): void {
		$verdict = new GuardVerdict(redacted: 'nothing to hide', findings: []);

		$this->assertFalse($verdict->blocked());
		$this->assertSame([], $verdict->countsByType());
		$this->assertSame('nothing to hide', $verdict->redacted);

	}//end testAVerdictWithoutFindingsDoesNotBlock()

	/**
	 * One finding stops the publish and sends it to review.
	 *
	 * @return void
	 */
	public function testASingleFindingBlocksThePublish(): void {
		$verdict = new GuardVerdict(
			redacted: 'see [REDACTED:bsn]',
			findings: [['type' => 'bsn', 'fingerprint' => 'abc']]
		);

		$this->assertTrue($verdict->blocked());

	}//end testASingleFindingBlocksThePublish()

	/**
	 * The count per type groups findings of the same type.
	 *
	 * @return void
	 */
	public function testTheCountsAreGroupedByType(): void {
		$verdict = new GuardVerdict(
			redacted: '[REDACTED:bsn] [REDACTED:bsn] [REDACTED:key]',
			findings: [
				['type' => 'bsn', 'fingerprint' => 'a'],
				['type' => 'key', 'fingerprint' => 'b'],
				['type' => 'bsn', 'fingerprint' => 'c'],
			]
		);

		$this->assertSame(['bsn' => 2, 'key' => 1], $verdict->countsByType());

	}//end testTheCountsAreGroupedByType()
}//end class
