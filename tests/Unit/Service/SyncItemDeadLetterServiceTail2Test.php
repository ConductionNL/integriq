<?php

/**
 * Replay of a sync item dead letter when SynchronizationService cannot be resolved.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @spec openspec/specs/dead-letter-replay/spec.md#requirement-audited-manual-replay-of-a-dead-lettered-sync-item-req-dlr-009
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service;

use OCA\Integriq\Service\SyncItemDeadLetterService;
use OCA\Integriq\Tests\Helpers\ObjectServiceMockBuilder;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectSaveOptions;
use OCA\OpenRegister\Service\ObjectService as ORObjectService;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use RuntimeException;
use stdClass;

/**
 * A replay that cannot reach SynchronizationService is recorded as a renewed failure.
 */
#[CoversClass(\OCA\Integriq\Service\SyncItemDeadLetterService::class)]
#[UsesClass(\OCA\Integriq\Service\DeadLetterReplayDispatch::class)]
class SyncItemDeadLetterServiceTail2Test extends TestCase {

	/**
	 * Replays a failed entry with the given container behaviour and returns the saved data.
	 *
	 * @param ContainerInterface $container The container the service resolves from.
	 * @param array              $data      The stored dead-letter data.
	 *
	 * @return array The data written back.
	 */
	private function replayWith(ContainerInterface $container, array $data): array {
		$objectService = $this->createMock(ORObjectService::class);
		$objectService->method('find')->willReturn(ObjectServiceMockBuilder::objectEntity($this, $data, 'dl-9'));
		$saved = [];
		$objectService->expects($this->once())->method('saveObject')->willReturnCallback(
			function ($object = [], ObjectSaveOptions $options = new ObjectSaveOptions(), bool $_rbac = true) use (&$saved) {
				$saved = ['object' => $object, 'uuid' => $options->uuid, 'rbac' => $_rbac];
				$entity = new ObjectEntity();
				$entity->setObject($object);
				return $entity;
			}
		);

		$service = new SyncItemDeadLetterService($objectService, $container, $this->createMock(LoggerInterface::class));
		$service->replayMessage(id: 'dl-9', actorUid: 'bob');

		$this->assertSame('dl-9', $saved['uuid']);
		$this->assertFalse($saved['rbac']);

		return $saved['object'];
	}//end replayWith()

	/**
	 * A container that throws leaves the entry failed with an "unavailable" attempt.
	 *
	 * @return void
	 */
	public function testAContainerThatThrowsRecordsReplayUnavailable(): void {
		$container = $this->createMock(ContainerInterface::class);
		$container->method('get')->willThrowException(new RuntimeException('no such service'));

		$data = $this->replayWith(
			$container,
			['synchronization' => 'sync-1', 'status' => 'failed', 'retryCount' => 2, 'attempts' => [['at' => 'x', 'error' => 'first']]]
		);

		$this->assertSame('failed', $data['status']);
		$this->assertSame(3, $data['retryCount']);
		$this->assertCount(2, $data['attempts']);
		$this->assertSame('Replay unavailable: SynchronizationService could not be resolved.', $data['attempts'][1]['error']);
		$this->assertArrayNotHasKey('replayedBy', $data);
	}//end testAContainerThatThrowsRecordsReplayUnavailable()

	/**
	 * A container returning something other than SynchronizationService is treated as unresolved.
	 *
	 * @return void
	 */
	public function testAContainerReturningAnotherTypeRecordsReplayUnavailable(): void {
		$container = $this->createMock(ContainerInterface::class);
		$container->method('get')->willReturn(new stdClass());

		$data = $this->replayWith($container, ['synchronization' => 'sync-1', 'status' => 'failed']);

		$this->assertSame(1, $data['retryCount']);
		$this->assertSame('Replay unavailable: SynchronizationService could not be resolved.', $data['attempts'][0]['error']);
	}//end testAContainerReturningAnotherTypeRecordsReplayUnavailable()

	/**
	 * An entry without a synchronization id is not replayed even when the service resolves.
	 *
	 * @return void
	 */
	public function testAnEntryWithoutSynchronizationIdIsNotReplayed(): void {
		$sync = $this->createMock(\OCA\Integriq\Service\SynchronizationService::class);
		$sync->expects($this->never())->method('replaySynchronizationItem');
		$container = $this->createMock(ContainerInterface::class);
		$container->method('get')->willReturn($sync);

		$data = $this->replayWith($container, ['status' => 'failed', 'exchangeJob' => '']);

		$this->assertSame('failed', $data['status']);
		$this->assertSame('Replay unavailable: SynchronizationService could not be resolved.', $data['attempts'][0]['error']);
	}//end testAnEntryWithoutSynchronizationIdIsNotReplayed()
}//end class
