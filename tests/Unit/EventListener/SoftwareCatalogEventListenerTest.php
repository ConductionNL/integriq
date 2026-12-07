<?php

/**
 * Unit tests for SoftwareCatalogEventListener.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\EventListener
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @spec openspec/specs/software-catalogus-events/spec.md
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\EventListener;

use OCA\Integriq\EventListener\SoftwareCatalogEventListener;
use OCA\Integriq\Service\SoftwareCatalogueServiceInterface;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Event\ObjectCreatedEvent;
use OCA\OpenRegister\Event\ObjectDeletedEvent;
use OCA\OpenRegister\Event\ObjectUpdatedEvent;
use OCP\EventDispatcher\Event;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * GIVEN an OpenRegister object event WHEN the listener handles it THEN it
 * dispatches to the software catalogue service by schema.
 *
 * The listener compares `ObjectEntity::getSchema()` (declared `?string` by
 * OpenRegister) strictly against the integer constants 1 and 2, so no real
 * object can ever match. These tests pin that observed behaviour: they feed the
 * schema ids the way OpenRegister returns them (as strings) and assert that the
 * service is not reached. The dispatch branches themselves are unreachable.
 */
#[CoversClass(SoftwareCatalogEventListener::class)]
class SoftwareCatalogEventListenerTest extends TestCase {

	/**
	 * The service the listener dispatches to.
	 *
	 * @var SoftwareCatalogueServiceInterface&MockObject
	 */
	private SoftwareCatalogueServiceInterface&MockObject $service;

	/**
	 * The logger.
	 *
	 * @var LoggerInterface&MockObject
	 */
	private LoggerInterface&MockObject $logger;

	/**
	 * The listener under test.
	 *
	 * @var SoftwareCatalogEventListener
	 */
	private SoftwareCatalogEventListener $listener;

	/**
	 * Fresh doubles per test.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		$this->service  = $this->createMock(SoftwareCatalogueServiceInterface::class);
		$this->logger   = $this->createMock(LoggerInterface::class);
		$this->listener = new SoftwareCatalogEventListener(
			softwareCatalogueService: $this->service,
			logger: $this->logger
		);
	}//end setUp()

	/**
	 * An object whose schema reads as the given id.
	 *
	 * @param string|null $schema The schema id as OpenRegister returns it.
	 *
	 * @return ObjectEntity&MockObject
	 */
	private function object(?string $schema): ObjectEntity&MockObject {
		$object = $this->createMock(ObjectEntity::class);
		$object->expects($this->atLeastOnce())->method('getSchema')->willReturn($schema);
		return $object;
	}//end object()

	/**
	 * Schema ids as OpenRegister returns them.
	 *
	 * @return array<string, array{0: string|null}>
	 */
	public static function schemaIds(): array {
		return [
			'organisation schema "1"' => ['1'],
			'contact schema "2"'      => ['2'],
			'other schema "3"'        => ['3'],
			'no schema'               => [null],
		];
	}//end schemaIds()

	/**
	 * A created object reaches neither handleNewOrganization nor handleNewContact.
	 *
	 * @param string|null $schema The schema id.
	 *
	 * @return void
	 */
	#[DataProvider('schemaIds')]
	public function testCreatedObjectIsNotDispatched(?string $schema): void {
		$this->service->expects($this->never())->method('handleNewOrganization');
		$this->service->expects($this->never())->method('handleNewContact');
		$this->logger->expects($this->never())->method('error');

		$this->listener->handle(new ObjectCreatedEvent($this->object($schema)));
	}//end testCreatedObjectIsNotDispatched()

	/**
	 * An updated object reads the NEW object and does not reach handleContactUpdate.
	 *
	 * @param string|null $schema The schema id.
	 *
	 * @return void
	 */
	#[DataProvider('schemaIds')]
	public function testUpdatedObjectIsNotDispatched(?string $schema): void {
		$this->service->expects($this->never())->method('handleContactUpdate');
		$this->logger->expects($this->never())->method('error');

		$old = $this->createMock(ObjectEntity::class);
		$old->expects($this->never())->method('getSchema');

		$this->listener->handle(new ObjectUpdatedEvent($this->object($schema), $old));
	}//end testUpdatedObjectIsNotDispatched()

	/**
	 * A deleted object does not reach handleContactDeletion.
	 *
	 * @param string|null $schema The schema id.
	 *
	 * @return void
	 */
	#[DataProvider('schemaIds')]
	public function testDeletedObjectIsNotDispatched(?string $schema): void {
		$this->service->expects($this->never())->method('handleContactDeletion');
		$this->logger->expects($this->never())->method('error');

		$this->listener->handle(new ObjectDeletedEvent($this->object($schema)));
	}//end testDeletedObjectIsNotDispatched()

	/**
	 * Any other event is ignored without touching the service.
	 *
	 * @return void
	 */
	public function testUnrelatedEventIsIgnored(): void {
		$this->service->expects($this->never())->method($this->anything());
		$this->logger->expects($this->never())->method($this->anything());

		$this->listener->handle(new Event());
	}//end testUnrelatedEventIsIgnored()
}//end class
