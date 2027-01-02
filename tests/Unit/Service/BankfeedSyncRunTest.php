<?php

/**
 * The transaction window of one bank connection sync.
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service;

use DateTimeImmutable;
use OCA\Integriq\Service\BankfeedSyncRun;
use PHPUnit\Framework\TestCase;

/**
 * @spec openspec/specs/psd2-ais-bank-feed-connector/spec.md#requirement-scheduled-transaction-sync-emitting-a-synced-event-with-a-batch-uri-req-004
 */
final class BankfeedSyncRunTest extends TestCase {

	/**
	 * The window starts at the last watermark when the connection has synced before.
	 *
	 * @return void
	 */
	public function testTheWindowStartsAtTheLastWatermark(): void {
		$run = new BankfeedSyncRun(
			configuration: ['bank' => 'x'],
			connection: ['connectionId' => 'c-1', 'lastSyncAt' => '2026-12-01T10:00:00+00:00', 'consentGrantedAt' => '2026-11-01T10:00:00+00:00']
		);

		$this->assertSame(expected: '2026-12-01T10:00:00+00:00', actual: $run->since);
		$this->assertSame(expected: 'c-1', actual: $run->connectionId);
		$this->assertSame(expected: ['bank' => 'x'], actual: $run->configuration);
	}//end testTheWindowStartsAtTheLastWatermark()

	/**
	 * A connection that has never synced starts at the moment its consent was granted.
	 *
	 * @return void
	 */
	public function testAFirstSyncStartsAtTheConsentGrant(): void {
		$run = new BankfeedSyncRun(configuration: [], connection: ['consentGrantedAt' => '2026-11-01T10:00:00+00:00']);

		$this->assertSame(expected: '2026-11-01T10:00:00+00:00', actual: $run->since);
	}//end testAFirstSyncStartsAtTheConsentGrant()

	/**
	 * Without a watermark or a consent grant the window reaches back 30 days, and ends now.
	 *
	 * @return void
	 */
	public function testWithoutAnyMarkTheWindowReachesBackThirtyDays(): void {
		$before = new DateTimeImmutable();
		$run    = new BankfeedSyncRun(configuration: [], connection: ['lastSyncAt' => null]);
		$after  = new DateTimeImmutable();

		$since = new DateTimeImmutable($run->since);
		$until = new DateTimeImmutable($run->until);

		$this->assertGreaterThanOrEqual(minimum: $before->modify('-30 days')->getTimestamp() - 1, actual: $since->getTimestamp());
		$this->assertLessThanOrEqual(maximum: $after->modify('-30 days')->getTimestamp() + 1, actual: $since->getTimestamp());
		$this->assertGreaterThanOrEqual(minimum: $before->getTimestamp() - 1, actual: $until->getTimestamp());
		$this->assertLessThanOrEqual(maximum: $after->getTimestamp() + 1, actual: $until->getTimestamp());
	}//end testWithoutAnyMarkTheWindowReachesBackThirtyDays()

	/**
	 * The accounts are the connection's own, and a connection without any has none.
	 *
	 * @return void
	 */
	public function testTheAccountsAreTheConnectionsOwn(): void {
		$accounts = [['iban' => 'NL01'], ['iban' => 'NL02']];

		$this->assertSame(expected: $accounts, actual: (new BankfeedSyncRun(configuration: [], connection: ['accounts' => $accounts]))->accounts);
		$this->assertSame(expected: [], actual: (new BankfeedSyncRun(configuration: [], connection: []))->accounts);
		$this->assertNull(actual: (new BankfeedSyncRun(configuration: [], connection: []))->connectionId);
	}//end testTheAccountsAreTheConnectionsOwn()
}//end class
