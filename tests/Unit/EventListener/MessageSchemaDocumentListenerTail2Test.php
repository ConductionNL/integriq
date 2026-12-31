<?php

/**
 * Tail coverage tests for MessageSchemaDocumentListener.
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
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\EventListener;

use OCA\Integriq\EventListener\MessageSchemaDocumentListener;
use OCA\Integriq\Service\MessageValidationServiceInterface;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Db\RegisterMapper;
use OCA\OpenRegister\Db\SchemaMapper;
use OCA\OpenRegister\Event\ObjectCreatingEvent;
use OCP\EventDispatcher\Event;
use OCP\IL10N;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;

/**
 * Covers an unrelated event and a register lookup that throws.
 */
#[CoversClass(\OCA\Integriq\EventListener\MessageSchemaDocumentListener::class)]
class MessageSchemaDocumentListenerTail2Test extends TestCase {

	/**
	 * An event that is neither a create nor an update is ignored without any lookup.
	 *
	 * @return void
	 */
	public function testAnUnrelatedEventIsIgnored(): void {
		$registerMapper = $this->createMock(RegisterMapper::class);
		$registerMapper->expects($this->never())->method('find');
		$validator = $this->createMock(MessageValidationServiceInterface::class);
		$validator->expects($this->never())->method('documentProblem');

		$listener = new MessageSchemaDocumentListener(
			validator: $validator,
			registerMapper: $registerMapper,
			schemaMapper: $this->createMock(SchemaMapper::class),
			l10n: $this->createMock(IL10N::class),
			logger: $this->createMock(LoggerInterface::class),
		);

		$event = new Event();
		$listener->handle($event);

		$this->assertFalse($event->isPropagationStopped());
	}//end testAnUnrelatedEventIsIgnored()

	/**
	 * A register that cannot be resolved means "not a message schema": the save proceeds, debug-logged.
	 *
	 * @return void
	 */
	public function testAnUnresolvableRegisterLetsTheSaveThrough(): void {
		$registerMapper = $this->createMock(RegisterMapper::class);
		$registerMapper->method('find')->willThrowException(new RuntimeException('register 9 gone'));
		$validator = $this->createMock(MessageValidationServiceInterface::class);
		$validator->expects($this->never())->method('documentProblem');
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects($this->once())->method('debug')
			->with('[integriq] message schema check: could not resolve register/schema: register 9 gone');

		$listener = new MessageSchemaDocumentListener(
			validator: $validator,
			registerMapper: $registerMapper,
			schemaMapper: $this->createMock(SchemaMapper::class),
			l10n: $this->createMock(IL10N::class),
			logger: $logger,
		);

		$entity = new ObjectEntity();
		$entity->setRegister(9);
		$entity->setSchema(2);
		$entity->setObject(['kind' => 'xsd', 'document' => '<broken']);
		$event = new ObjectCreatingEvent($entity);
		$listener->handle($event);

		$this->assertFalse($event->isPropagationStopped());
	}//end testAnUnresolvableRegisterLetsTheSaveThrough()
}//end class
