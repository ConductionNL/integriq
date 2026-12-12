<?php

/**
 * Unit tests for ClientCredentialsConsumerLookup: a token subject resolves to
 * its consumer only when that consumer is stored with the client-credentials
 * authorization type; anything else (no subject, unknown id, other flow)
 * resolves to none.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service\Consumer
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\Consumer;

use OCA\Integriq\Service\Consumer\ClientCredentialsConsumerLookup;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindOptions;
use OCA\OpenRegister\Service\ObjectService;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * Looking up a client-credentials consumer by token subject.
 */
#[CoversClass(ClientCredentialsConsumerLookup::class)]
final class ClientCredentialsConsumerLookupTest extends TestCase {

	/**
	 * A consumer entity with the given data.
	 *
	 * @param array<string, mixed> $data Its data.
	 *
	 * @return ObjectEntity
	 */
	private static function consumer(array $data): ObjectEntity {
		$entity = new ObjectEntity();
		$entity->setUuid('c-1');
		$entity->setObject($data);

		return $entity;
	}//end consumer()

	/**
	 * A subject that is not a non-empty string never reaches OpenRegister.
	 *
	 * @param mixed $subject The token subject.
	 *
	 * @return void
	 */
	#[DataProvider('unusableSubjects')]
	public function testUnusableSubjectResolvesToNoneWithoutLookup(mixed $subject): void {
		$objects = $this->createMock(ObjectService::class);
		$objects->expects($this->never())->method('find');

		$this->assertNull((new ClientCredentialsConsumerLookup($objects))->find($subject));
	}//end testUnusableSubjectResolvesToNoneWithoutLookup()

	/**
	 * Subjects that are not usable ids.
	 *
	 * @return array<string, array{0: mixed}>
	 */
	public static function unusableSubjects(): array {
		return [
			'null'         => [null],
			'empty string' => [''],
			'integer'      => [42],
			'array'        => [['c-1']],
		];
	}//end unusableSubjects()

	/**
	 * A client-credentials consumer is found by id in the integriq consumer schema, without RBAC or multitenancy.
	 *
	 * @return void
	 */
	public function testClientCredentialsConsumerIsReturned(): void {
		$consumer = self::consumer(['authorizationType' => 'Client_Credentials']);
		$objects = $this->createMock(ObjectService::class);
		$objects->expects($this->once())
			->method('find')
			->willReturnCallback(
				function ($id, ?ObjectFindOptions $options = null, bool $_rbac = true, bool $_multitenancy = true) use ($consumer): ObjectEntity {
					$this->assertSame('c-1', $id);
					$this->assertSame('integriq', $options?->register);
					$this->assertSame('consumer', $options?->schema);
					$this->assertFalse($_rbac);
					$this->assertFalse($_multitenancy);

					return $consumer;
				}
			);

		$this->assertSame($consumer, (new ClientCredentialsConsumerLookup($objects))->find('c-1'));
	}//end testClientCredentialsConsumerIsReturned()

	/**
	 * A consumer using another flow, or none, is not a client-credentials consumer.
	 *
	 * @param array<string, mixed> $data The stored consumer data.
	 *
	 * @return void
	 */
	#[DataProvider('otherFlows')]
	public function testConsumerOfAnotherFlowResolvesToNone(array $data): void {
		$objects = $this->createMock(ObjectService::class);
		$objects->method('find')->willReturn(self::consumer($data));

		$this->assertNull((new ClientCredentialsConsumerLookup($objects))->find('c-1'));
	}//end testConsumerOfAnotherFlowResolvesToNone()

	/**
	 * Consumer data that is not client credentials.
	 *
	 * @return array<string, array{0: array<string, mixed>}>
	 */
	public static function otherFlows(): array {
		return [
			'no type' => [[]],
			'jwt'     => [['authorizationType' => 'jwt']],
			'basic'   => [['authorizationType' => 'basic']],
		];
	}//end otherFlows()

	/**
	 * An unknown id (OpenRegister throws) and a non-entity answer resolve to none.
	 *
	 * @return void
	 */
	public function testUnknownOrMissingObjectResolvesToNone(): void {
		$throwing = $this->createMock(ObjectService::class);
		$throwing->method('find')->willThrowException(new RuntimeException('not found'));
		$this->assertNull((new ClientCredentialsConsumerLookup($throwing))->find('gone'));

		$empty = $this->createMock(ObjectService::class);
		$empty->method('find')->willReturn(null);
		$this->assertNull((new ClientCredentialsConsumerLookup($empty))->find('gone'));
	}//end testUnknownOrMissingObjectResolvesToNone()
}//end class
