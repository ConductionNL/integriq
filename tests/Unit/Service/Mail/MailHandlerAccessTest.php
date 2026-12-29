<?php

/**
 * Tests for MailHandlerAccess: a mailbox's handler group reads that mailbox's mail.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service\Mail
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @link https://www.Integriq.nl
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\Mail;

use OCA\Integriq\Service\Mail\MailHandlerAccess;
use OCA\OpenRegister\Db\ObjectEntity;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use RuntimeException;

/**
 *
 * @spec openspec/specs/mail-intake/spec.md#requirement-a-mailbox-s-handler-group-reads-that-mailbox-s-mail-req-mail-011
 */
#[CoversClass(\OCA\Integriq\Service\Mail\MailHandlerAccess::class)]
class MailHandlerAccessTest extends TestCase {

	/**
	 * The lockdown block as the register import writes it.
	 *
	 * @var array<string, array<int, mixed>>
	 */
	private const LOCKED = ['create' => [], 'read' => [], 'update' => [], 'delete' => []];

	/**
	 * Each source with a handler group gets one read rule matched on its uuid; writes stay closed.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/mail-intake/spec.md#scenario-the-handler-group-reads-its-own-mailbox
	 */
	public function testHandlerGroupReadsOnlyItsOwnMailbox(): void {
		$block = MailHandlerAccess::authorizationFor(
			current: self::LOCKED,
			sources: [
				['uuid' => 'src-b', 'configuration' => ['handlerGroup' => 'post-burgerzaken']],
				['uuid' => 'src-a', 'configuration' => ['handlerGroup' => ' post-vergunningen ']],
			]
		);

		$this->assertSame(
			[
				['group' => 'post-burgerzaken', 'match' => ['sourceId' => 'src-b']],
				['group' => 'post-vergunningen', 'match' => ['sourceId' => 'src-a']],
			],
			$block['read']
		);
		$this->assertSame([], $block['create']);
		$this->assertSame([], $block['update']);
		$this->assertSame([], $block['delete']);
	}//end testHandlerGroupReadsOnlyItsOwnMailbox()

	/**
	 * A mailbox without a usable handler group adds no rule; reserved groups never open a mailbox.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/mail-intake/spec.md#scenario-a-mailbox-without-a-handler-group-stays-administrator-only
	 */
	public function testNoGroupOrReservedGroupAddsNoRule(): void {
		$block = MailHandlerAccess::authorizationFor(
			current: self::LOCKED,
			sources: [
				['uuid' => 'src-1', 'configuration' => []],
				['uuid' => 'src-2', 'configuration' => ['handlerGroup' => '']],
				['uuid' => 'src-3', 'configuration' => ['handlerGroup' => 'authenticated']],
				['uuid' => 'src-4', 'configuration' => ['handlerGroup' => 'public']],
				['uuid' => '', 'configuration' => ['handlerGroup' => 'x']],
				['uuid' => 'src-5', 'configuration' => ['handlerGroup' => ['not', 'a', 'string']]],
			]
		);

		$this->assertSame(self::LOCKED, $block);
	}//end testNoGroupOrReservedGroupAddsNoRule()

	/**
	 * Keys other than the four verbs are kept, and a rewritten block is stable.
	 *
	 * @return void
	 */
	public function testOtherKeysAreKeptAndTheResultIsStable(): void {
		$current = self::LOCKED + ['publish' => ['admin']];
		$sources = [['uuid' => 'src-a', 'configuration' => ['handlerGroup' => 'g']]];

		$once = MailHandlerAccess::authorizationFor(current: $current, sources: $sources);
		$twice = MailHandlerAccess::authorizationFor(current: $once, sources: $sources);

		$this->assertSame(['admin'], $once['publish']);
		$this->assertSame($once, $twice);
	}//end testOtherKeysAreKeptAndTheResultIsStable()

	/**
	 * Only a source of type mailbox triggers a rewrite.
	 *
	 * @return void
	 */
	public function testIsMailboxSource(): void {
		$this->assertTrue(MailHandlerAccess::isMailboxSource(object: ['type' => 'mailbox']));
		$this->assertFalse(MailHandlerAccess::isMailboxSource(object: ['type' => 'api']));
		$this->assertFalse(MailHandlerAccess::isMailboxSource(object: []));
	}//end testIsMailboxSource()

	/**
	 * A caller holding the service gets the same answer as the static check.
	 *
	 * @return void
	 */
	public function testConcernsMailbox(): void {
		$service = $this->service(mapper: null, objects: null);

		$this->assertTrue($service->concernsMailbox(object: ['type' => 'mailbox']));
		$this->assertFalse($service->concernsMailbox(object: ['type' => 'api']));
	}//end testConcernsMailbox()

	/**
	 * Build a service whose container serves the given schema mapper and object service.
	 *
	 * @param object|null $mapper  The schema mapper (or null to throw on lookup).
	 * @param object|null $objects The object service.
	 * @param LoggerInterface|null $logger The logger.
	 *
	 * @return MailHandlerAccess
	 */
	private function service(?object $mapper, ?object $objects, ?LoggerInterface $logger=null): MailHandlerAccess {
		$container = $this->createMock(ContainerInterface::class);
		$container->method('get')->willReturnCallback(
			static function (string $id) use ($mapper, $objects): object {
				if ($id === 'OCA\\OpenRegister\\Db\\SchemaMapper' && $mapper !== null) {
					return $mapper;
				}

				if ($id === 'OCA\\OpenRegister\\Service\\ObjectService' && $objects !== null) {
					return $objects;
				}

				throw new RuntimeException('no service ' . $id);
			}
		);

		return new MailHandlerAccess(container: $container, logger: ($logger ?? $this->createMock(LoggerInterface::class)));
	}//end service()

	/**
	 * A schema stand-in recording the stored authorization.
	 *
	 * @param mixed $authorization The block as stored.
	 *
	 * @return object
	 */
	private function schema(mixed $authorization): object {
		return new class ($authorization) {
			/** @var mixed */
			public mixed $authorization;

			/** @param mixed $authorization The block. */
			public function __construct(mixed $authorization) {
				$this->authorization = $authorization;
			}

			/** @return mixed */
			public function getAuthorization(): mixed {
				return $this->authorization;
			}

			/** @param array $authorization The block. */
			public function setAuthorization(array $authorization): void {
				$this->authorization = $authorization;
			}
		};
	}//end schema()

	/**
	 * A schema mapper stand-in serving one schema (or none) and counting updates.
	 *
	 * @param object|null $schema The schema to serve.
	 *
	 * @return object
	 */
	private function mapper(?object $schema): object {
		return new class ($schema) {
			/** @var int */
			public int $updates = 0;

			/** @var array<int, string> */
			public array $lookups = [];

			/** @param object|null $schema The schema. */
			public function __construct(private ?object $schema) {
			}

			/**
			 * @param string $slug        The slug.
			 * @param string $application The application.
			 *
			 * @return object|null
			 */
			public function findByApplicationAndSlug(string $slug, string $application): ?object {
				$this->lookups[] = $slug . '@' . $application;
				return $this->schema;
			}

			/**
			 * @param object $schema The schema.
			 *
			 * @return object
			 */
			public function update(object $schema): object {
				$this->updates++;
				return $schema;
			}
		};
	}//end mapper()

	/**
	 * An object service stand-in returning the given result and recording the call.
	 *
	 * @param mixed $result What findAll returns.
	 *
	 * @return object
	 */
	private function objects(mixed $result): object {
		return new class ($result) {
			/** @var array<string, mixed> */
			public array $call = [];

			/** @param mixed $result The result. */
			public function __construct(private mixed $result) {
			}

			/**
			 * @param array $config        The query.
			 * @param bool  $_rbac         RBAC.
			 * @param bool  $_multitenancy Multitenancy.
			 *
			 * @return mixed
			 */
			public function findAll(array $config, bool $_rbac=true, bool $_multitenancy=true): mixed {
				$this->call = ['config' => $config, 'rbac' => $_rbac, 'multitenancy' => $_multitenancy];
				return $this->result;
			}
		};
	}//end objects()

	/**
	 * A mailbox source object.
	 *
	 * @param string               $uuid          The uuid.
	 * @param array<string, mixed> $configuration The configuration.
	 *
	 * @return ObjectEntity
	 */
	private function source(string $uuid, array $configuration): ObjectEntity {
		$entity = new ObjectEntity();
		$entity->setUuid($uuid);
		$entity->setObject(['type' => 'mailbox', 'configuration' => $configuration]);
		return $entity;
	}//end source()

	/**
	 * apply() writes one rule per mailbox source, read unscoped, and saves the schema.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/mail-intake/spec.md#scenario-an-import-does-not-take-the-access-away
	 */
	public function testApplyWritesTheRulesOntoTheSchema(): void {
		$schema = $this->schema(self::LOCKED);
		$mapper = $this->mapper($schema);
		$objects = $this->objects(
			[
				'results' => [
					$this->source('src-a', ['handlerGroup' => 'g-a']),
					'not an entity',
					$this->source('src-b', []),
				],
			]
		);

		$this->assertTrue($this->service($mapper, $objects)->apply());

		$this->assertSame(['mail_message@integriq'], $mapper->lookups);
		$this->assertSame(1, $mapper->updates);
		$this->assertSame([['group' => 'g-a', 'match' => ['sourceId' => 'src-a']]], $schema->authorization['read']);
		$this->assertSame(
			[
				'config' => [
					'filters' => ['register' => 'integriq', 'schema' => 'source', 'type' => 'mailbox'],
					'limit' => 1000,
				],
				'rbac' => false,
				'multitenancy' => false,
			],
			$objects->call
		);
	}//end testApplyWritesTheRulesOntoTheSchema()

	/**
	 * An unchanged block is not saved again; a plain list result is read too.
	 *
	 * @return void
	 */
	public function testApplyLeavesAnUnchangedBlockAlone(): void {
		$current = ['create' => [], 'read' => [['group' => 'g', 'match' => ['sourceId' => 's']]], 'update' => [], 'delete' => []];
		$schema = $this->schema($current);
		$mapper = $this->mapper($schema);

		$this->assertTrue($this->service($mapper, $this->objects([$this->source('s', ['handlerGroup' => 'g'])]))->apply());

		$this->assertSame(0, $mapper->updates);
		$this->assertSame($current, $schema->authorization);
	}//end testApplyLeavesAnUnchangedBlockAlone()

	/**
	 * A non-array stored block is treated as empty and replaced by the closed block.
	 *
	 * @return void
	 */
	public function testApplyTreatsANonArrayBlockAsEmpty(): void {
		$schema = $this->schema(null);
		$mapper = $this->mapper($schema);

		$this->assertTrue($this->service($mapper, $this->objects(['results' => []]))->apply());

		$this->assertSame(1, $mapper->updates);
		$this->assertSame(self::LOCKED, $schema->authorization);
	}//end testApplyTreatsANonArrayBlockAsEmpty()

	/**
	 * A missing mail_message schema is logged and reported as false.
	 *
	 * @return void
	 */
	public function testApplyReportsAMissingSchema(): void {
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects($this->once())->method('warning')->with('[MailHandlerAccess] schema mail_message not found; the mailbox handler groups are not applied');

		$this->assertFalse($this->service($this->mapper(null), null, $logger)->apply());
	}//end testApplyReportsAMissingSchema()

	/**
	 * A failure is logged and reported as false, never thrown.
	 *
	 * @return void
	 */
	public function testApplyNeverThrows(): void {
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects($this->once())->method('warning')->with('[MailHandlerAccess] the mailbox handler groups could not be applied: no service OCA\\OpenRegister\\Db\\SchemaMapper');

		$this->assertFalse($this->service(null, null, $logger)->apply());
	}//end testApplyNeverThrows()
}//end class
