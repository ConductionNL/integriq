<?php

/**
 * Unit tests for DeferredObjectSyncJob.
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\BackgroundJob
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://www.integriq.nl
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\BackgroundJob;

use OCA\Integriq\BackgroundJob\DeferredObjectSyncJob;
use OCA\OpenRegister\BackgroundJob\Support\ActorForwardingServices;
use OCA\Integriq\Service\SynchronizationServiceInterface;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Service\Deferral\DeferredListenerContext;
use OCA\OpenRegister\Service\OrganisationServiceInterface;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IUserManager;
use OCP\IUserSession;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * Each deferred entry is synchronised with the object it carries; a malformed entry is skipped.
 */
#[CoversClass(DeferredObjectSyncJob::class)]
class DeferredObjectSyncJobTest extends TestCase {

	/**
	 * Run the job's deferred work over the given entries.
	 *
	 * @param SynchronizationServiceInterface $sync    The synchronization service to watch.
	 * @param LoggerInterface                 $logger  The logger to watch.
	 * @param array<int, mixed>               $entries The entries.
	 *
	 * @return void
	 */
	private function runEntries(SynchronizationServiceInterface $sync, LoggerInterface $logger, array $entries): void {
		$job = new DeferredObjectSyncJob(
			$this->createMock(ITimeFactory::class),
			new ActorForwardingServices($this->createMock(IUserSession::class), $this->createMock(IUserManager::class), $this->createMock(OrganisationServiceInterface::class), $logger),
			$sync
		);
		$runDeferred = new \ReflectionMethod($job, 'runDeferred');
		$runDeferred->invoke($job, new DeferredListenerContext(userId: 'alice', orgUuid: null, entries: $entries));
	}//end runEntries()

	/**
	 * A deleted object is synchronised from the copy the entry carries, with its mutation.
	 *
	 * @return void
	 */
	public function testAnEntryIsSynchronisedWithTheObjectItCarries(): void {
		$sync = $this->createMock(SynchronizationServiceInterface::class);
		$sync->expects($this->once())->method('handleObjectEventSynchronization')->with(
			$this->callback(static fn (ObjectEntity $object): bool => $object->getUuid() === 'obj-1'
				&& $object->getRegister() === '7'
				&& $object->getSchema() === '9'
				&& $object->getObject() === ['title' => 'A']),
			'delete'
		);

		$this->runEntries(sync: $sync, logger: $this->createMock(LoggerInterface::class), entries: [[
			'uuid' => 'obj-1',
			'mutation' => 'delete',
			'object' => ['@self' => ['id' => 'obj-1', 'register' => '7', 'schema' => '9'], 'title' => 'A'],
		]]);
	}//end testAnEntryIsSynchronisedWithTheObjectItCarries()

	/**
	 * Malformed entries are logged and skipped; the valid one after them still runs.
	 *
	 * @return void
	 */
	public function testAMalformedEntryIsSkippedAndLogged(): void {
		$sync = $this->createMock(SynchronizationServiceInterface::class);
		$sync->expects($this->once())->method('handleObjectEventSynchronization')->with($this->anything(), 'create');
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects($this->exactly(3))->method('warning');

		$this->runEntries(sync: $sync, logger: $logger, entries: [
			'not an array',
			['uuid' => 'x', 'mutation' => 'rename', 'object' => ['@self' => []]],
			['uuid' => 'y', 'mutation' => 'update', 'object' => ['title' => 'no metadata']],
			['uuid' => 'z', 'mutation' => 'create', 'object' => ['@self' => ['id' => 'z']]],
		]);
	}//end testAMalformedEntryIsSkippedAndLogged()
}//end class
