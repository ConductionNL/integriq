<?php

/**
 * Tests for the migration that re-keys opt-outs stored under a bare BSN.
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * @category Tests
 * @package  OCA\Integriq\Tests\Unit\Migration
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://www.integriq.nl
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Migration;

use Closure;
use OCA\Integriq\Db\OptOut;
use OCA\Integriq\Db\OptOutLogMapper;
use OCA\Integriq\Db\OptOutMapper;
use OCA\Integriq\Migration\Version2Date20261206120000;
use OCA\Integriq\Outbound\Identity\RecipientKeyInterface;
use OCP\Migration\IOutput;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/**
 * A bare BSN becomes the hashed key a send looks up; a taken key keeps the newer wish.
 */
class BareBsnOptOutRekeyTest extends TestCase {

	/**
	 * The opt-out rows.
	 *
	 * @var OptOutMapper&MockObject
	 */
	private OptOutMapper&MockObject $mapper;

	/**
	 * The opt-out log.
	 *
	 * @var OptOutLogMapper&MockObject
	 */
	private OptOutLogMapper&MockObject $log;

	/**
	 * The migration.
	 *
	 * @var Version2Date20261206120000
	 */
	private Version2Date20261206120000 $migration;

	/**
	 * Build the migration over mocked mappers and a predictable hash.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		$this->mapper = $this->createMock(OptOutMapper::class);
		$this->log = $this->createMock(OptOutLogMapper::class);
		$keys = $this->createMock(RecipientKeyInterface::class);
		$keys->method('hashBsn')->willReturnCallback(static fn (string $bsn): string => 'bsn:h' . $bsn);
		$this->migration = new Version2Date20261206120000(mapper: $this->mapper, log: $this->log, keys: $keys);
		$this->log->method('findPlainAddresses')->willReturn([]);

	}//end setUp()

	/**
	 * A row with a bare BSN gets the hashed address and its key; other plain addresses stay.
	 *
	 * @return void
	 */
	public function testABareBsnRowGetsTheHashedAddressAndKey(): void {
		$bsn = $this->row(address: '999993653', state: 'opted-out', updatedAt: 100);
		$handle = $this->row(address: 'handle-jan', state: 'opted-out', updatedAt: 100);
		$this->mapper->method('findPage')->willReturn([$bsn, $handle]);
		$this->mapper->method('findByKey')->willReturn(null);
		$this->mapper->expects($this->once())->method('update')->with($bsn);
		$this->mapper->expects($this->never())->method('delete');

		$this->migrate();

		$this->assertSame('bsn:h999993653', $bsn->getAddress());
		$this->assertSame(OptOut::keyFor(address: 'bsn:h999993653', scope: 'instance', ref: '', channel: '', purpose: ''), $bsn->getDedupeKey());
		$this->assertSame('handle-jan', $handle->getAddress());

	}//end testABareBsnRowGetsTheHashedAddressAndKey()

	/**
	 * When the hashed key is taken, the newer plain row's state wins and the plain row goes.
	 *
	 * @return void
	 */
	public function testANewerPlainRowDecidesTheTakenRowsState(): void {
		$plain = $this->row(address: '999993653', state: 'opted-out', updatedAt: 200);
		$taken = $this->row(address: 'bsn:h999993653', state: 'opted-in', updatedAt: 100);
		$this->mapper->method('findPage')->willReturn([$plain]);
		$this->mapper->method('findByKey')->willReturn($taken);
		$this->mapper->expects($this->once())->method('update')->with($taken);
		$this->mapper->expects($this->once())->method('delete')->with($plain);

		$this->migrate();

		$this->assertSame('opted-out', $taken->getState());
		$this->assertSame(200, $taken->getUpdatedAt());

	}//end testANewerPlainRowDecidesTheTakenRowsState()

	/**
	 * When the hashed key is taken by a newer row, that row stays as it is and the plain row goes.
	 *
	 * @return void
	 */
	public function testAnOlderPlainRowOnlyGoes(): void {
		$plain = $this->row(address: '999993653', state: 'opted-out', updatedAt: 100);
		$taken = $this->row(address: 'bsn:h999993653', state: 'opted-in', updatedAt: 200);
		$this->mapper->method('findPage')->willReturn([$plain]);
		$this->mapper->method('findByKey')->willReturn($taken);
		$this->mapper->expects($this->never())->method('update');
		$this->mapper->expects($this->once())->method('delete')->with($plain);

		$this->migrate();

		$this->assertSame('opted-in', $taken->getState());

	}//end testAnOlderPlainRowOnlyGoes()

	/**
	 * Log entries under a bare BSN are rewritten to the hashed key; other addresses are left.
	 *
	 * @return void
	 */
	public function testLogEntriesUnderABareBsnAreRewritten(): void {
		$log = $this->createMock(OptOutLogMapper::class);
		$keys = $this->createMock(RecipientKeyInterface::class);
		$keys->method('hashBsn')->willReturnCallback(static fn (string $bsn): string => 'bsn:h' . $bsn);
		$log->method('findPlainAddresses')->willReturn(['999993653', '', 'handle-jan']);
		$log->expects($this->once())->method('rewriteAddress')->with('999993653', 'bsn:h999993653')->willReturn(2);
		$this->mapper->method('findPage')->willReturn([]);

		$output = $this->createMock(IOutput::class);
		$output->expects($this->once())->method('info')->with('Opt-outs re-keyed from a bare BSN: 0, log entries: 2');
		(new Version2Date20261206120000(mapper: $this->mapper, log: $log, keys: $keys))
			->postSchemaChange($output, static fn () => null, []);

	}//end testLogEntriesUnderABareBsnAreRewritten()

	/**
	 * A row that cannot be saved keeps its plain address, is reported and is not counted.
	 *
	 * @return void
	 */
	public function testARowThatCannotBeSavedIsReportedAndNotCounted(): void {
		$bsn = $this->row(address: '999993653', state: 'opted-out', updatedAt: 100);
		$bsn->setId(7);
		$this->mapper->method('findPage')->willReturn([$bsn]);
		$this->mapper->method('findByKey')->willReturn(null);
		$this->mapper->method('update')->willThrowException(new \RuntimeException('locked'));

		$output = $this->createMock(IOutput::class);
		$output->expects($this->once())->method('warning')->with('Opt-out 7 kept its plain address: locked');
		$output->expects($this->once())->method('info')->with('Opt-outs re-keyed from a bare BSN: 0, log entries: 0');
		$this->migration->postSchemaChange($output, static fn () => null, []);

	}//end testARowThatCannotBeSavedIsReportedAndNotCounted()

	/**
	 * Run the migration with a silent output.
	 *
	 * @return void
	 */
	private function migrate(): void {
		$this->migration->postSchemaChange($this->createMock(IOutput::class), Closure::fromCallable(static fn () => null), []);

	}//end migrate()

	/**
	 * An instance-wide opt-out row.
	 *
	 * @param string $address   The address.
	 * @param string $state     The state.
	 * @param int    $updatedAt When it changed last.
	 *
	 * @return OptOut The row.
	 */
	private function row(string $address, string $state, int $updatedAt): OptOut {
		$row = new OptOut();
		$row->setAddress($address);
		$row->setScope('instance');
		$row->setChannel('');
		$row->setPurpose('');
		$row->setCaseRef('');
		$row->setListRef('');
		$row->setState($state);
		$row->setUpdatedAt($updatedAt);
		$row->assignDedupeKey();

		return $row;

	}//end row()
}//end class
