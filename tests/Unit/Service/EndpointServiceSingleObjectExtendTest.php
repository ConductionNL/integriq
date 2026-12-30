<?php

/**
 * EndpointService::getSingleObject: how the extend list reaches OpenRegister's find call.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @spec openspec/specs/endpoint-runtime/spec.md
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

// phpcs:disable CustomSniffs.Functions.NamedParameters.RequireNamedParameters -- PHPUnit assertion helpers use positional args.

namespace OCA\Integriq\Tests\Unit\Service;

use OCA\Integriq\Service\EndpointService;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindOptions;
use OCA\OpenRegister\Service\ObjectService;
use OCA\OpenRegister\Service\ObjectServiceMapperAdapter;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;

/**
 * Pins the extend hand-over of a single-object read for both mapper kinds.
 */
class EndpointServiceSingleObjectExtendTest extends TestCase
{
	/**
	 * Read one object through getSingleObject; its fixed filter refuses the object, so only the find call is exercised.
	 *
	 * @param object $mapper     The mapper or service the read goes through.
	 * @param array  $parameters The request parameters.
	 *
	 * @return array The answer.
	 */
	private function read(object $mapper, array $parameters): array {
		$service = (new ReflectionClass(EndpointService::class))->newInstanceWithoutConstructor();
		$method  = new ReflectionMethod(EndpointService::class, 'getSingleObject');
		$status  = 200;

		return $method->invokeArgs($service, [$mapper, ['id' => 'abc', 'parameters' => $parameters], &$status, ['status' => 'open']]);
	}//end read()

	/**
	 * An entity whose serialisation fails the fixed filter.
	 *
	 * @return ObjectEntity
	 */
	private function refusedEntity(): ObjectEntity {
		$entity = $this->createMock(ObjectEntity::class);
		$entity->method('jsonSerialize')->willReturn(['id' => 'abc', 'status' => 'closed']);

		return $entity;
	}//end refusedEntity()

	/**
	 * OpenRegister's service gets the extend list in its find options.
	 *
	 * @return void
	 */
	public function testTheServiceReceivesTheExtendListInItsFindOptions(): void {
		$service = $this->createMock(ObjectService::class);
		$service->expects($this->once())
			->method('find')
			->with(
				'abc',
				$this->callback(static fn (ObjectFindOptions $options): bool => $options->extend === ['owner'])
			)
			->willReturn($this->refusedEntity());

		$answer = $this->read(mapper: $service, parameters: ['extend' => ['owner']]);

		$this->assertSame('not found', $answer['error']);
	}//end testTheServiceReceivesTheExtendListInItsFindOptions()

	/**
	 * The mapper adapter gets the list straight, and `_extend` is read when `extend` is absent.
	 *
	 * @return void
	 */
	public function testTheAdapterReceivesTheExtendListDirectly(): void {
		$adapter = $this->createMock(ObjectServiceMapperAdapter::class);
		$adapter->expects($this->once())
			->method('find')
			->with('abc', ['owner'])
			->willReturn($this->refusedEntity());

		$answer = $this->read(mapper: $adapter, parameters: ['_extend' => ['owner']]);

		$this->assertSame('not found', $answer['error']);
	}//end testTheAdapterReceivesTheExtendListDirectly()
}//end class
