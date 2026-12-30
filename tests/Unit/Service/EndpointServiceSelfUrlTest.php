<?php

/**
 * Unit tests for the object's own url and the endpoint lookup in EndpointService.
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
 * @spec openspec/specs/endpoint-runtime/spec.md
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service;

use OCA\Integriq\Service\EndpointService;
use OCA\Integriq\Service\ObjectService;
use OCA\Integriq\Tests\Helpers\ObjectServiceMockBuilder;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Db\SchemaMapper;
use OCA\OpenRegister\Service\ObjectService as ORObjectService;
use OCP\IURLGenerator;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

/**
 * A served object's own url is built from the register and schema it already
 * carries, and the GET endpoint of a target is read once per service.
 */
#[CoversClass(EndpointService::class)]
class EndpointServiceSelfUrlTest extends TestCase {

	/**
	 * The endpoint lookups the service made.
	 *
	 * @var int
	 */
	private int $endpointReads = 0;

	/**
	 * The object loads the service made to learn a register and schema.
	 *
	 * @var int
	 */
	private int $objectLoads = 0;

	/**
	 * The service over counting collaborators.
	 *
	 * @return EndpointService
	 */
	private function service(): EndpointService {
		$stored = new ObjectEntity();
		$stored->setRegister('7');
		$stored->setSchema('8');
		$mapper = new class (function () use ($stored) {
			$this->objectLoads++;
			return $stored;
		}) {
			public function __construct(private \Closure $load) {
			}

			public function find(mixed ...$arguments): mixed {
				return ($this->load)();
			}
		};
		$openRegisters = $this->createMock(ORObjectService::class);
		$openRegisters->method('getMapper')->willReturn($mapper);
		$objectService = $this->createMock(ObjectService::class);
		$objectService->method('getOpenRegisters')->willReturn($openRegisters);

		$endpoint = ObjectServiceMockBuilder::objectEntity($this, ['endpointArray' => ['zaken', '{{id}}']], 'ep-1');
		$orObjectService = $this->createMock(ORObjectService::class);
		$orObjectService->method('findAll')->willReturnCallback(
			function () use ($endpoint) {
				$this->endpointReads++;
				return ['results' => [$endpoint]];
			}
		);

		$urlGenerator = $this->createMock(IURLGenerator::class);
		$urlGenerator->method('getBaseUrl')->willReturn('https://example.org');

		$args = [];
		foreach ((new ReflectionMethod(EndpointService::class, '__construct'))->getParameters() as $param) {
			$args[$param->getName()] = match ($param->getName()) {
				'objectService' => $objectService,
				'orObjectService' => $orObjectService,
				'urlGenerator' => $urlGenerator,
				'schemaMapper' => $this->schemaMapper(),
				default => $param->isOptional() === true ? $param->getDefaultValue() : $this->createMock((string)$param->getType()),
			};
		}

		return new EndpointService(...$args);
	}//end service()

	/**
	 * A schema mapper answering a schema titled Zaak without properties.
	 *
	 * @return SchemaMapper
	 */
	private function schemaMapper(): SchemaMapper {
		$schema = new class {
			/**
			 * @return string
			 */
			public function getTitle(): string {
				return 'Zaak';
			}

			/**
			 * @return array
			 */
			public function getProperties(): array {
				return [];
			}
		};
		$mapper = $this->createMock(SchemaMapper::class);
		$mapper->method('find')->willReturn($schema);

		return $mapper;
	}//end schemaMapper()

	/**
	 * An ObjectEntity double at https://or/self, whose magic getUri() answers that uri.
	 *
	 * @param array       $data     Its serialized data.
	 * @param string|null $register Its register id.
	 *
	 * @return ObjectEntity
	 */
	private function entity(array $data, ?string $register): ObjectEntity {
		$entity = $this->createMock(ObjectEntity::class);
		$entity->method('jsonSerialize')->willReturn($data);
		$entity->method('getObject')->willReturn($data);
		$entity->method('getUuid')->willReturn('self-uuid');
		$entity->method('getRegister')->willReturn($register);
		$entity->method('getSchema')->willReturn('8');
		$entity->method('__call')->willReturnCallback(
			static fn (string $name): ?string => $name === 'getUri' ? 'https://or/self' : null
		);

		return $entity;
	}//end entity()

	/**
	 * An object with a register and schema gets its own and its download url without being loaded again.
	 *
	 * @return void
	 */
	public function testOwnUrlUsesTheObjectsRegisterAndSchema(): void {
		$object = $this->entity(data: ['zelf' => 'https://or/self', 'bestand' => 'https://or/self/download'], register: '7');

		$result = (new ReflectionMethod(EndpointService::class, 'replaceInternalReferences'))->invokeArgs(
			$this->service(),
			['mapper' => $this->createMock(ORObjectService::class), 'object' => $object]
		);

		$this->assertSame('https://example.org/apps/integriq/api/endpoint/zaken/self-uuid', $result['zelf']);
		$this->assertSame('https://example.org/apps/integriq/api/endpoint/zaken/self-uuid/download', $result['bestand']);
		$this->assertSame(0, $this->objectLoads, 'The object in hand is not loaded again for its register and schema.');
		$this->assertSame(1, $this->endpointReads, 'The own url and the download url share one endpoint lookup.');
	}//end testOwnUrlUsesTheObjectsRegisterAndSchema()

	/**
	 * An object without a numeric register falls back to loading it, as before.
	 *
	 * @return void
	 */
	public function testOwnUrlLoadsTheObjectWhenItsRegisterIsUnknown(): void {
		$object = $this->entity(data: ['zelf' => 'https://or/self'], register: null);

		$result = (new ReflectionMethod(EndpointService::class, 'replaceInternalReferences'))->invokeArgs(
			$this->service(),
			['mapper' => $this->createMock(ORObjectService::class), 'object' => $object]
		);

		$this->assertSame('https://example.org/apps/integriq/api/endpoint/zaken/self-uuid', $result['zelf']);
		$this->assertSame(1, $this->objectLoads);
	}//end testOwnUrlLoadsTheObjectWhenItsRegisterIsUnknown()

	/**
	 * Urls for many objects of one target read that target's GET endpoint once.
	 *
	 * @return void
	 */
	public function testTheEndpointOfATargetIsReadOnce(): void {
		$service = $this->service();
		$mapper = $this->schemaMapper();

		$first = $service->generateEndpointUrl(id: 'a', schemaMapper: $mapper, register: 7, schema: 8);
		$second = $service->generateEndpointUrl(id: 'b', schemaMapper: $mapper, register: 7, schema: 8);

		$this->assertSame('https://example.org/apps/integriq/api/endpoint/zaken/a', $first);
		$this->assertSame('https://example.org/apps/integriq/api/endpoint/zaken/b', $second);
		$this->assertSame(1, $this->endpointReads);
	}//end testTheEndpointOfATargetIsReadOnce()
}//end class
