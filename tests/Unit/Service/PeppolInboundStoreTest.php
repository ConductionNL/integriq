<?php

/**
 * Unit tests for PeppolInboundStore.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @spec openspec/specs/peppol-transmission/spec.md
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service;

use Exception;
use OCA\Integriq\Exception\PeppolProviderException;
use OCA\Integriq\Service\PeppolInboundStore;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Service\ObjectService as ORObjectService;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * An inbound Peppol document is opened as fetch-failed, retried on its own row and failed with a reason.
 *
 * @covers \OCA\Integriq\Service\PeppolInboundStore
 *
 * @spec openspec/specs/peppol-transmission/spec.md
 */
class PeppolInboundStoreTest extends TestCase {

	/**
	 * Object service double.
	 *
	 * @var ORObjectService&\PHPUnit\Framework\MockObject\MockObject
	 */
	private $objects;

	/**
	 * Logger double.
	 *
	 * @var LoggerInterface&\PHPUnit\Framework\MockObject\MockObject
	 */
	private $logger;

	/**
	 * Build the doubles.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		$this->objects = $this->createMock(originalClassName: ORObjectService::class);
		$this->logger  = $this->createMock(originalClassName: LoggerInterface::class);
	}//end setUp()

	/**
	 * Build the store over the doubles.
	 *
	 * @return PeppolInboundStore
	 */
	private function store(): PeppolInboundStore {
		return new PeppolInboundStore(objectService: $this->objects, logger: $this->logger);
	}//end store()

	/**
	 * A stored row double.
	 *
	 * @param array<string, mixed> $data The row's data.
	 * @param string               $uuid The row's uuid.
	 *
	 * @return ObjectEntity
	 */
	private function row(array $data, string $uuid='uuid-1'): ObjectEntity {
		$row = $this->createMock(originalClassName: ObjectEntity::class);
		$row->method('getObject')->willReturn($data);
		$row->method('getUuid')->willReturn($uuid);

		return $row;
	}//end row()

	/**
	 * A new document is saved as fetch-failed with no file, ready for its retry.
	 *
	 * @return void
	 */
	public function testOpenWithoutARecordSavesAFetchPendingRow(): void {
		$saved = null;
		$this->objects->expects($this->once())->method('saveObject')->willReturnCallback(
			function (array $object) use (&$saved) {
				$saved = $object;

				return $this->row(data: $object);
			}
		);

		$this->store()->open(record: null, received: ['senderPeppolId' => '0106:sender', 'documentType' => 'invoice']);

		$this->assertSame(expected: '0106:sender', actual: $saved['senderPeppolId']);
		$this->assertSame(expected: 'fetch-failed', actual: $saved['status']);
		$this->assertNull(actual: $saved['detail']);
		$this->assertNull(actual: $saved['fileId']);
		$this->assertNull(actual: $saved['fileName']);
		$this->assertNotEmpty(actual: $saved['receivedAt']);
	}//end testOpenWithoutARecordSavesAFetchPendingRow()

	/**
	 * A known document is reopened on its own row; the sender and type are refreshed, the rest kept.
	 *
	 * @return void
	 */
	public function testOpenWithARecordUpdatesThatRowInPlace(): void {
		$saved = null;
		$this->objects->expects($this->once())->method('saveObject')->willReturnCallback(
			function (array $object) use (&$saved) {
				$saved = $object;

				return $this->row(data: $object);
			}
		);
		$record = $this->row(
			data: ['senderPeppolId' => 'old', 'documentType' => 'old', 'accessPointReference' => 'ref-1'],
			uuid: 'uuid-9'
		);

		$this->store()->open(record: $record, received: ['senderPeppolId' => 'new', 'documentType' => 'credit-note']);

		$this->assertSame(expected: 'new', actual: $saved['senderPeppolId']);
		$this->assertSame(expected: 'credit-note', actual: $saved['documentType']);
		$this->assertSame(expected: 'ref-1', actual: $saved['accessPointReference']);
	}//end testOpenWithARecordUpdatesThatRowInPlace()

	/**
	 * A failure is logged with the reference and stored as fetch-failed with the reason.
	 *
	 * @return void
	 */
	public function testFailStoresTheReasonAndLogsAWarning(): void {
		$saved = null;
		$this->objects->expects($this->once())->method('saveObject')->willReturnCallback(
			function (array $object) use (&$saved) {
				$saved = $object;

				return $this->row(data: $object);
			}
		);
		$this->logger->expects($this->once())->method('warning')->with(
			$this->stringContains(string: 'left fetch-failed'),
			$this->callback(callback: 
				static fn (array $context): bool => $context['accessPointReference'] === 'ref-1' && $context['exception'] === 'boom'
			)
		);

		$this->store()->fail(
			record: $this->row(data: ['accessPointReference' => 'ref-1', 'status' => 'received']),
			exception: new Exception('boom')
		);

		$this->assertSame(expected: 'fetch-failed', actual: $saved['status']);
		$this->assertSame(expected: 'boom', actual: $saved['detail']);
	}//end testFailStoresTheReasonAndLogsAWarning()

	/**
	 * Without an active source the inbound document cannot be fetched.
	 *
	 * @return void
	 */
	public function testSourceConfigurationRefusesWhenNoActiveSourceExists(): void {
		$this->objects->method('findAll')->willReturn(['results' => []]);

		$this->expectException(exception: PeppolProviderException::class);
		$this->store()->sourceConfiguration();
	}//end testSourceConfigurationRefusesWhenNoActiveSourceExists()

	/**
	 * The active source's configuration is returned, or an empty list when it holds none.
	 *
	 * @return void
	 */
	public function testSourceConfigurationReturnsTheConfigurationOrAnEmptyList(): void {
		$this->objects->method('findAll')->willReturnOnConsecutiveCalls(
			['results' => [$this->row(data: ['configuration' => ['endpoint' => 'https://ap.example']])]],
			['results' => [$this->row(data: ['configuration' => 'not-an-array'])]]
		);

		$this->assertSame(expected: ['endpoint' => 'https://ap.example'], actual: $this->store()->sourceConfiguration());
		$this->assertSame(expected: [], actual: $this->store()->sourceConfiguration());
	}//end testSourceConfigurationReturnsTheConfigurationOrAnEmptyList()

	/**
	 * An empty reference finds nothing without asking the register.
	 *
	 * @return void
	 */
	public function testFindWithAnEmptyReferenceDoesNotQuery(): void {
		$this->objects->expects($this->never())->method('findAll');

		$this->assertNull(actual: $this->store()->find(accessPointReference: ''));
	}//end testFindWithAnEmptyReferenceDoesNotQuery()

	/**
	 * A reference is looked up by its access-point reference, taking the first match or null.
	 *
	 * @return void
	 */
	public function testFindReturnsTheFirstMatchOrNull(): void {
		$match = $this->row(data: ['accessPointReference' => 'ref-1']);
		$this->objects->method('findAll')->willReturnOnConsecutiveCalls(['results' => [$match]], ['results' => []]);

		$this->assertSame(expected: $match, actual: $this->store()->find(accessPointReference: 'ref-1'));
		$this->assertNull(actual: $this->store()->find(accessPointReference: 'ref-2'));
	}//end testFindReturnsTheFirstMatchOrNull()
}//end class
