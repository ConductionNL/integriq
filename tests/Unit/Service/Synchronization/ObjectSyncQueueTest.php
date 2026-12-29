<?php

/**
 * Unit tests for ObjectSyncQueue.
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service\Synchronization
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://www.integriq.nl
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\Synchronization;

use OCA\Integriq\BackgroundJob\DeferredObjectSyncJob;
use OCA\Integriq\Service\Synchronization\ObjectSyncQueue;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Service\Deferral\ListenerDeferralService;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * An object event becomes one deferred entry that carries the whole object.
 */
#[CoversClass(ObjectSyncQueue::class)]
class ObjectSyncQueueTest extends TestCase {

	/**
	 * The entry names the job, the mutation and the serialised object, deduplicated per object and mutation.
	 *
	 * @return void
	 */
	public function testAnEventIsDeferredWithTheWholeObject(): void {
		$object = new ObjectEntity();
		$object->setUuid('obj-1');
		$object->setObject(['title' => 'A']);

		$deferral = $this->createMock(ListenerDeferralService::class);
		$deferral->expects($this->once())->method('defer')->with(
			DeferredObjectSyncJob::class,
			['uuid' => 'obj-1', 'mutation' => 'delete', 'object' => $object->jsonSerialize()],
			$this->anything(),
			'delete|obj-1'
		);

		(new ObjectSyncQueue($deferral))->queue(object: $object, mutation: 'delete');
	}//end testAnEventIsDeferredWithTheWholeObject()
}//end class
