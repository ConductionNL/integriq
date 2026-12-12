<?php

/**
 * What LookupAllowlist::entries() keeps from a stored list.
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @spec openspec/changes/archive/2026-11-24-mapping-formats-and-lookups/specs/mapping-and-search/spec.md#requirement-the-lookup-allowlist-is-administered-and-every-change-is-recorded-req-mfl-005
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service;

use OCA\Integriq\Service\LookupAllowlist;
use OCP\IAppConfig;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * A stored wildcard or a malformed entry never makes it into the list.
 */
#[CoversClass(LookupAllowlist::class)]
final class LookupAllowlistEntriesTest extends TestCase {

	/**
	 * Wildcards and entries that are not maps are dropped on read.
	 *
	 * @return void
	 */
	public function testRefusedSchemasAndMalformedEntriesAreDropped(): void {
		$appConfig = $this->createMock(IAppConfig::class);
		$appConfig->method('getValueString')->willReturn(json_encode([
			'bag/*' => ['addedBy' => 'mallory', 'addedAt' => '2026-01-01'],
			'brp/personen' => 'not-a-map',
			'bag/adressen' => ['addedBy' => 'alice', 'addedAt' => '2026-02-02'],
		]));

		$entries = (new LookupAllowlist(appConfig: $appConfig, logger: $this->createMock(LoggerInterface::class)))->entries();

		$this->assertSame(['bag/adressen' => ['addedBy' => 'alice', 'addedAt' => '2026-02-02']], $entries);
	}//end testRefusedSchemasAndMalformedEntriesAreDropped()
}//end class
