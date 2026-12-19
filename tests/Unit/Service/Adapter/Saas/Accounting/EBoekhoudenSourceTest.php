<?php

/**
 * Tests for the e-Boekhouden accounting source against the documented fixtures.
 *
 * @category Tests
 * @package  OCA\Integriq\Tests\Unit\Service\Adapter\Saas\Accounting
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @link https://conduction.nl
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\Adapter\Saas\Accounting;

use OCA\Integriq\Service\Adapter\Saas\Accounting\Cursor;
use OCA\Integriq\Service\Adapter\Saas\Accounting\EBoekhouden\EBoekhoudenClient;
use OCA\Integriq\Service\Adapter\Saas\Accounting\EBoekhouden\EBoekhoudenSource;
use PHPUnit\Framework\TestCase;

/**
 * REQ-ACS-001, REQ-ACS-003 (re-run) and REQ-ACS-005 (balances).
 *
 * @spec openspec/changes/accounting-source-eboekhouden/specs/accounting-source/spec.md#requirement-an-accounting-source-delivers-the-import-exchange-shape-req-acs-001
 */
class EBoekhoudenSourceTest extends TestCase {

	/**
	 * A source over the fixtures.
	 *
	 * @param FixtureTransport $transport The transport.
	 *
	 * @return EBoekhoudenSource
	 */
	private function source(FixtureTransport $transport): EBoekhoudenSource {
		return new EBoekhoudenSource(client: new EBoekhoudenClient(transport: $transport, apiToken: 't'), administration: 'adm1');
	}//end source()

	/**
	 * Ledgers map to code, name, B/P type and sourceRef.
	 *
	 * @return void
	 */
	public function testLedgerAccounts(): void {
		$ledgers = $this->source(new FixtureTransport())->ledgerAccounts();

		self::assertCount(6, $ledgers);
		self::assertSame('1100', $ledgers[0]['code']);
		self::assertSame('Bank', $ledgers[0]['name']);
		self::assertSame('B', $ledgers[0]['type']);
		self::assertSame('P', $ledgers[5]['type']);
		self::assertSame('e-boekhouden:adm1:ledger:101', $ledgers[0]['sourceRef']);
	}//end testLedgerAccounts()

	/**
	 * Relations read their detail and map kvk, vat and e-mail.
	 *
	 * @return void
	 */
	public function testRelations(): void {
		$relations = $this->source(new FixtureTransport())->relations();

		self::assertCount(2, $relations);
		self::assertSame('Voorbeeld B.V.', $relations[0]['name']);
		self::assertSame('12345678', $relations[0]['kvk']);
		self::assertSame('NL000000000B01', $relations[0]['vat']);
		self::assertSame('e-boekhouden:adm1:relation:202', $relations[1]['sourceRef']);
	}//end testRelations()

	/**
	 * Mutations come in id order, balance, and move the cursor to the highest id.
	 *
	 * @return void
	 */
	public function testMutationsBalanceAndMoveTheCursor(): void {
		$page = $this->source(new FixtureTransport())->mutationsAfter(new Cursor());

		self::assertSame(302, $page->next->lastId);
		self::assertSame(['e-boekhouden:adm1:mutation:301', 'e-boekhouden:adm1:mutation:302'], array_column($page->mutations, 'sourceRef'));
		foreach ($page->mutations as $mutation) {
			$sum = 0.0;
			foreach ($mutation['lines'] as $line) {
				$sum += $line['amountType'] === 'D' ? $line['amount'] : -$line['amount'];
			}

			self::assertEqualsWithDelta(0.0, $sum, 0.001);
		}

		$invoice = $page->mutations[1]['lines'];
		self::assertSame(['accountCode' => '8000', 'amount' => 121.0, 'amountType' => 'C'], $invoice[0]);
		self::assertSame(['accountCode' => '1300', 'amount' => 121.0, 'amountType' => 'D'], $invoice[1]);
		self::assertSame(['sign-rule-unverified'], array_column($page->findings, 'code'));
	}//end testMutationsBalanceAndMoveTheCursor()

	/**
	 * A re-run from 0 gives the same references and hashes; from the cursor, nothing.
	 *
	 * @return void
	 */
	public function testReRunCreatesNoDuplicates(): void {
		$first  = $this->source(new FixtureTransport())->mutationsAfter(new Cursor());
		$second = $this->source(new FixtureTransport())->mutationsAfter(new Cursor());
		$after  = $this->source(new FixtureTransport())->mutationsAfter($first->next);

		self::assertSame(array_column($first->mutations, 'hash', 'sourceRef'), array_column($second->mutations, 'hash', 'sourceRef'));
		self::assertSame([], $after->mutations);
		self::assertSame(302, $after->next->lastId);
	}//end testReRunCreatesNoDuplicates()

	/**
	 * The cursor is sent as the documented id[gt] filter, with the largest page size.
	 *
	 * @return void
	 */
	public function testCursorIsSentAsIdGreaterThan(): void {
		$transport = new FixtureTransport();
		$this->source($transport)->mutationsAfter(new Cursor(lastId: 301));

		$list = $transport->dataCalls()[0]['url'];
		self::assertStringContainsString('id%5Bgt%5D=301', $list);
		self::assertStringContainsString('limit=2000', $list);
	}//end testCursorIsSentAsIdGreaterThan()

	/**
	 * Balances per period are keyed by ledger code.
	 *
	 * @return void
	 */
	public function testBalances(): void {
		$balances = $this->source(new FixtureTransport())->balances('2026-11-01', '2026-11-30');

		self::assertSame(['1100' => -50.0, '4000' => 50.0, '8000' => -121.0], $balances);
	}//end testBalances()
}//end class
