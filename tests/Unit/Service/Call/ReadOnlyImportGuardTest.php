<?php

/**
 * Tests for ReadOnlyImportGuard.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service\Call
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

namespace OCA\Integriq\Tests\Unit\Service\Call;

use OCA\Integriq\Service\Call\ReadOnlyImportGuard;
use PHPUnit\Framework\TestCase;

/**
 * A read-only source is refused on import when the stored schema cannot hold its switch.
 */
class ReadOnlyImportGuardTest extends TestCase {

	/**
	 * A document with one read-only source, one writable source and one that only declares calls.
	 *
	 * @return array<string, mixed>
	 */
	private function document(): array {
		return [
			'components' => [
				'sources' => [
					'ro'    => ['slug' => 'ledger-api', 'readOnly' => true],
					'rw'    => ['slug' => 'open-api', 'readOnly' => false],
					'allow' => ['readOnlyAllow' => []],
				],
			],
		];
	}//end document()

	/**
	 * A schema that lacks the properties refuses every source that sets the switch, naming it.
	 *
	 * @return void
	 */
	public function testALaggingSchemaRefusesReadOnlySources(): void {
		$refusals = (new ReadOnlyImportGuard())->refusals(document: $this->document(), missing: ['readOnly', 'readOnlyAllow']);

		$this->assertCount(expectedCount: 2, haystack: $refusals);
		$this->assertStringContainsString(needle: '"ledger-api"', haystack: $refusals[0]);
		$this->assertStringContainsString(needle: 'does not declare readOnly and readOnlyAllow', haystack: $refusals[0]);
		$this->assertStringContainsString(needle: '"allow"', haystack: $refusals[1]);
	}//end testALaggingSchemaRefusesReadOnlySources()

	/**
	 * An unreadable schema fails closed; a ready schema refuses nothing.
	 *
	 * @return void
	 */
	public function testUnknownFailsClosedAndReadyPasses(): void {
		$unknown = (new ReadOnlyImportGuard())->refusals(document: $this->document(), missing: null);

		$this->assertCount(expectedCount: 2, haystack: $unknown);
		$this->assertStringContainsString(needle: 'could not be read', haystack: $unknown[0]);
		$this->assertSame(expected: [], actual: (new ReadOnlyImportGuard())->refusals(document: $this->document(), missing: []));
	}//end testUnknownFailsClosedAndReadyPasses()

	/**
	 * A document without read-only sources, or with a malformed bucket, is never refused.
	 *
	 * @return void
	 */
	public function testNoReadOnlySourceIsNeverRefused(): void {
		$this->assertSame(expected: [], actual: (new ReadOnlyImportGuard())->refusals(document: ['components' => ['sources' => [['readOnly' => null]]]], missing: null));
		$this->assertSame(expected: [], actual: (new ReadOnlyImportGuard())->refusals(document: ['components' => ['sources' => 'x']], missing: null));
		$this->assertSame(expected: [], actual: (new ReadOnlyImportGuard())->refusals(document: [], missing: null));
	}//end testNoReadOnlySourceIsNeverRefused()
}//end class
