<?php

/**
 * Unit tests for SystemDnsResolver: a host it cannot look up answers no
 * records instead of throwing, so a missing record reads as "not checked".
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Outbound\Identity
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Outbound\Identity;

use OCA\Integriq\Outbound\Identity\SystemDnsResolver;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/Fixtures/dns_get_record.php';

/**
 * Tests for the host-resolver binding's refusals.
 */
#[CoversClass(\OCA\Integriq\Outbound\Identity\SystemDnsResolver::class)]
class SystemDnsResolverTest extends TestCase {

	/**
	 * An empty or blank host answers no records without a lookup.
	 *
	 *
	 * @param string $host The host.
	 *
	 * @return void
	 */
	#[DataProvider('blankHosts')]
	public function testABlankHostAnswersNoRecords(string $host): void {
		$this->assertSame([], (new SystemDnsResolver())->txt($host));
	}//end testABlankHostAnswersNoRecords()

	/**
	 * Blank hosts.
	 *
	 * @return array<string,array{0:string}>
	 */
	public static function blankHosts(): array {
		return [
			'empty' => [''],
			'spaces' => ['   '],
			'whitespace' => ["\t\n "],
		];
	}//end blankHosts()

	/**
	 * Forget the canned answer.
	 *
	 * @return void
	 */
	protected function tearDown(): void {
		DnsRecordsFake::$answer = null;
		DnsRecordsFake::$asked = [];
		parent::tearDown();
	}//end tearDown()

	/**
	 * A failed lookup answers no records, and asks for TXT records of the host.
	 *
	 * @return void
	 */
	public function testAFailedLookupAnswersNoRecords(): void {
		DnsRecordsFake::$answer = false;

		$this->assertSame([], (new SystemDnsResolver())->txt('example.org'));
		$this->assertSame([['example.org', DNS_TXT]], DnsRecordsFake::$asked);
	}//end testAFailedLookupAnswersNoRecords()

	/**
	 * Split TXT strings are joined, a single `txt` is used as is, and a record with neither is left out.
	 *
	 * @return void
	 */
	public function testRecordsAreReadFromTheirEntriesOrTheirText(): void {
		DnsRecordsFake::$answer = [
			['host' => 'example.org', 'type' => 'TXT', 'entries' => ['v=spf1 ', 'include:x ', '-all'], 'txt' => 'ignored'],
			['host' => 'example.org', 'type' => 'TXT', 'txt' => 'google-site-verification=abc'],
			['host' => 'example.org', 'type' => 'TXT'],
			['host' => 'example.org', 'type' => 'TXT', 'entries' => 'not-a-list', 'txt' => 12],
		];

		$this->assertSame(
			['v=spf1 include:x -all', 'google-site-verification=abc', '12'],
			(new SystemDnsResolver())->txt('example.org')
		);
	}//end testRecordsAreReadFromTheirEntriesOrTheirText()
}//end class
