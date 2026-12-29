<?php

/**
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git_id>
 *
 * @link https://www.Integriq.nl
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service;

use OCA\Integriq\Exception\PeppolProviderException;
use OCA\Integriq\Service\PeppolInboundStore;
use OCA\Integriq\Service\PeppolTransmissionService;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Service\ObjectService;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;

/**
 * Inbound Peppol documents are found, opened, failed and saved in the integriq register.
 */
#[CoversClass(PeppolInboundStore::class)]
class PeppolInboundStoreTest extends TestCase {

	/**
	 * The object service double.
	 *
	 * @var ObjectService&MockObject
	 */
	private ObjectService $objects;

	/**
	 * The logger double.
	 *
	 * @var LoggerInterface&MockObject
	 */
	private LoggerInterface $logger;

	/**
	 * Build the doubles.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();
		$this->objects = $this->createMock(ObjectService::class);
		$this->logger  = $this->createMock(LoggerInterface::class);
	}//end setUp()

	/**
	 * Build the store over the doubles.
	 *
	 * @return PeppolInboundStore The store.
	 */
	private function store(): PeppolInboundStore {
		return new PeppolInboundStore(objectService: $this->objects, logger: $this->logger);
	}//end store()

	/**
	 * A stored record with the given uuid and data.
	 *
	 * @param string               $uuid The uuid.
	 * @param array<string, mixed> $data The data.
	 *
	 * @return ObjectEntity The record.
	 */
	private function record(string $uuid, array $data): ObjectEntity {
		$record = new ObjectEntity();
		$record->setUuid($uuid);
		$record->setObject($data);

		return $record;
	}//end record()

	/**
	 * Find answers null for an empty reference and does not ask the register.
	 *
	 * @return void
	 */
	public function testFindAnswersNullForAnEmptyReferenceWithoutAskingTheRegister(): void {
		$this->objects->expects($this->never())->method('findAll');

		$this->assertNull($this->store()->find(accessPointReference: ''));
	}//end testFindAnswersNullForAnEmptyReferenceWithoutAskingTheRegister()

	/**
	 * Find asks for one document of the reference, reads the results list, and gives null when there is none.
	 *
	 * @return void
	 */
	public function testFindReturnsTheFirstMatchOrNull(): void {
		$hit   = $this->record(uuid: 'u1', data: []);
		$seen  = [];
		$this->objects->method('findAll')->willReturnCallback(
			function (array $config, bool $_rbac) use (&$seen, $hit): array {
				$seen[] = [$config, $_rbac];
				return count($seen) === 1 ? ['results' => [$hit]] : ['results' => []];
			}
		);

		$this->assertSame($hit, $this->store()->find(accessPointReference: 'ref-1'));
		$this->assertNull($this->store()->find(accessPointReference: 'ref-2'));
		$this->assertSame(1, $seen[0][0]['limit']);
		$this->assertFalse($seen[0][1]);
		$this->assertSame(PeppolTransmissionService::REGISTER, $seen[0][0]['filters']['register']);
		$this->assertSame(PeppolTransmissionService::SCHEMA_INBOUND_DOCUMENT, $seen[0][0]['filters']['schema']);
		$this->assertSame('ref-1', $seen[0][0]['filters']['accessPointReference']);
	}//end testFindReturnsTheFirstMatchOrNull()

	/**
	 * The source configuration is the active source's configuration, an empty list when it is not an array,
	 * and a provider error when no source is active.
	 *
	 * @return void
	 */
	public function testSourceConfigurationReadsTheActiveSource(): void {
		$sources = [
			['results' => [$this->record(uuid: 's1', data: ['configuration' => ['url' => 'https://ap.test']])]],
			['results' => [$this->record(uuid: 's2', data: ['configuration' => 'broken'])]],
			['results' => []],
		];
		$this->objects->method('findAll')->willReturnOnConsecutiveCalls(...$sources);

		$this->assertSame(['url' => 'https://ap.test'], $this->store()->sourceConfiguration());
		$this->assertSame([], $this->store()->sourceConfiguration());
		$this->expectException(PeppolProviderException::class);
		$this->store()->sourceConfiguration();
	}//end testSourceConfigurationReadsTheActiveSource()

	/**
	 * A first delivery is saved as a new fetch-failed record carrying what was received.
	 *
	 * @return void
	 */
	public function testOpenSavesANewFetchPendingRecordWhenThereIsNone(): void {
		$saved = null;
		$this->objects->method('saveObject')->willReturnCallback(
			function (array $object, mixed $options, bool $_rbac) use (&$saved): ObjectEntity {
				$saved = [$object, $_rbac];
				return $this->record(uuid: 'new', data: $object);
			}
		);

		$out = $this->store()->open(record: null, received: ['senderPeppolId' => '0106:1', 'documentType' => 'invoice']);

		$this->assertSame('new', $out->getUuid());
		$this->assertSame('0106:1', $saved[0]['senderPeppolId']);
		$this->assertSame(PeppolTransmissionService::INBOUND_FETCH_FAILED, $saved[0]['status']);
		$this->assertNull($saved[0]['detail']);
		$this->assertNull($saved[0]['fileId']);
		$this->assertNotEmpty($saved[0]['receivedAt']);
		$this->assertFalse($saved[1]);
	}//end testOpenSavesANewFetchPendingRecordWhenThereIsNone()

	/**
	 * A second delivery updates the same record, changing only the sender and the document type.
	 *
	 * @return void
	 */
	public function testOpenReopensAnExistingRecordChangingOnlySenderAndType(): void {
		$existing = $this->record(uuid: 'u9', data: ['senderPeppolId' => 'old', 'documentType' => 'old', 'fileId' => 'f1', 'status' => 'stored']);
		$saved    = null;
		$this->objects->method('saveObject')->willReturnCallback(
			function (array $object) use (&$saved, $existing): ObjectEntity {
				$saved = $object;
				return $existing;
			}
		);

		$this->store()->open(record: $existing, received: ['senderPeppolId' => 'new', 'documentType' => 'credit-note']);

		$this->assertSame(['senderPeppolId' => 'new', 'documentType' => 'credit-note', 'fileId' => 'f1', 'status' => 'stored'], $saved);
	}//end testOpenReopensAnExistingRecordChangingOnlySenderAndType()

	/**
	 * A failure is logged with the reference and reason, and the record is left fetch-failed with the reason as detail.
	 *
	 * @return void
	 */
	public function testFailLogsAndLeavesTheRecordFetchFailedWithTheReason(): void {
		$record = $this->record(uuid: 'u5', data: ['accessPointReference' => 'ref-5', 'status' => 'received']);
		$this->logger->expects($this->once())->method('warning')->with(
			$this->stringContains('left fetch-failed'),
			['accessPointReference' => 'ref-5', 'exception' => 'timeout']
		);
		$saved = null;
		$this->objects->method('saveObject')->willReturnCallback(
			function (array $object) use (&$saved, $record): ObjectEntity {
				$saved = $object;
				return $record;
			}
		);

		$this->store()->fail(record: $record, exception: new RuntimeException('timeout'));

		$this->assertSame(PeppolTransmissionService::INBOUND_FETCH_FAILED, $saved['status']);
		$this->assertSame('timeout', $saved['detail']);
		$this->assertSame('ref-5', $saved['accessPointReference']);
	}//end testFailLogsAndLeavesTheRecordFetchFailedWithTheReason()
}//end class
