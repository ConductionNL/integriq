<?php

/**
 * Unit tests for MappingService (chain-C, OR-direct).
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2024 Conduction B.V.
 * @license   EUPL-1.2
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service;

use OCA\Integriq\Service\CallService;
use OCA\Integriq\Tests\Support\OpenRegisterMappingEngine;
use OCA\Integriq\Service\MappingService;
use OCA\Integriq\Service\ObjectService;
use OCA\Integriq\Service\SynchronizationContractService;
use OCA\OpenRegister\Db\Mapping as OrMapping;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Service\FileService;
use OCA\OpenRegister\Service\ObjectService as OrObjectService;
use OCP\AppFramework\Db\DoesNotExistException;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Twig\Loader\ArrayLoader;
use OCA\Integriq\Tests\Support\LegacyObjectArgs;

/**
 * Tests for the mapping execution service after chain-C cutover.
 *
 * MappingService now consumes OpenRegister's ObjectService directly; the legacy
 * `OCA\Integriq\Db\Mapping*` types are no longer referenced.
 */
class MappingServiceTest extends TestCase {

	/**
	 * @var MappingService
	 */
	private MappingService $service;

	/**
	 * @var OrObjectService&MockObject
	 */
	private OrObjectService $orObjectService;

	/**
	 * Set up test fixtures.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();

		$this->orObjectService = $this->createMock(OrObjectService::class);

		$loader = new ArrayLoader([]);
		$callService = $this->createMock(CallService::class);
		$fileService = $this->createMock(FileService::class);
		$objectService = $this->createMock(ObjectService::class);
		$synchronizationContractService = $this->createMock(SynchronizationContractService::class);

		$this->service = OpenRegisterMappingEngine::mappingService(
			$this,
			$callService,
			$fileService,
			$objectService,
			$this->orObjectService,
			$synchronizationContractService,
		);
	}//end setUp()

	/**
	 * Test that the constructor instantiates MappingService without errors.
	 *
	 * @return void
	 */
	public function testConstructorWiresDependencies(): void {
		$this->assertInstanceOf(MappingService::class, $this->service);
	}//end testConstructorWiresDependencies()

	/**
	 * Test that encodeArrayKeys replaces dots in keys.
	 *
	 * @return void
	 */
	public function testEncodeArrayKeysReplacesDots(): void {
		$array = ['foo.bar' => 'value', 'baz' => 'other'];
		$result = $this->service->encodeArrayKeys($array, '.', '__DOT__');

		$this->assertArrayHasKey('foo__DOT__bar', $result);
		$this->assertArrayNotHasKey('foo.bar', $result);
		$this->assertSame('value', $result['foo__DOT__bar']);
		$this->assertSame('other', $result['baz']);
	}//end testEncodeArrayKeysReplacesDots()

	/**
	 * Test that encodeArrayKeys recurses into nested arrays.
	 *
	 * @return void
	 */
	public function testEncodeArrayKeysRecursesIntoNestedArrays(): void {
		$array = ['parent' => ['child.key' => 'deep-value']];
		$result = $this->service->encodeArrayKeys($array, '.', '_');

		$this->assertArrayHasKey('child_key', $result['parent']);
		$this->assertSame('deep-value', $result['parent']['child_key']);
	}//end testEncodeArrayKeysRecursesIntoNestedArrays()

	/**
	 * Test that getMapping resolves an OpenRegister ObjectEntity into an OrMapping.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/mapping-and-search/spec.md#scenario-resolve-a-single-mapping-by-id
	 */
	public function testGetMappingHydratesOrMappingFromObjectEntity(): void {
		$object = new ObjectEntity();
		$object->setObject(
			[
				'name' => 'demo',
				'mapping' => ['greet' => 'hi'],
				'passThrough' => true,
			]
		);

		$this->orObjectService->expects($this->once())
			->method('find')
			->with(...LegacyObjectArgs::with(method: 'find', expected: [
					'id' => 'map-uuid-42',
					'register' => 'integriq',
					'schema' => 'mapping',
				]))
			->willReturn($object);

		$result = $this->service->getMapping('map-uuid-42');

		$this->assertInstanceOf(OrMapping::class, $result);
		$this->assertSame('demo', $result->getName());
		$this->assertSame(['greet' => 'hi'], $result->getMapping());
	}//end testGetMappingHydratesOrMappingFromObjectEntity()

	/**
	 * Test that getMapping raises DoesNotExistException when OR returns null.
	 *
	 * @return void
	 */
	public function testGetMappingThrowsWhenObjectMissing(): void {
		$this->orObjectService->expects($this->once())
			->method('find')
			->willReturn(null);

		$this->expectException(DoesNotExistException::class);
		$this->service->getMapping('missing-uuid');
	}//end testGetMappingThrowsWhenObjectMissing()

	/**
	 * Test that getMappings delegates to OR findAll and hydrates the results.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/mapping-and-search/spec.md#scenario-list-mappings-unwraps-the-results-envelope
	 */
	public function testGetMappingsHydratesAllResults(): void {
		$first = new ObjectEntity();
		$first->setObject(['name' => 'first', 'mapping' => ['a' => 'b']]);

		$second = new ObjectEntity();
		$second->setObject(['name' => 'second', 'mapping' => ['c' => 'd']]);

		$this->orObjectService->expects($this->once())
			->method('findAll')
			->willReturn(['results' => [$first, $second], 'total' => 2]);

		$result = $this->service->getMappings();

		$this->assertCount(2, $result);
		$this->assertContainsOnlyInstancesOf(OrMapping::class, $result);
		$this->assertSame('first', $result[0]->getName());
		$this->assertSame('second', $result[1]->getName());
	}//end testGetMappingsHydratesAllResults()

	/**
	 * Test that executeMapping accepts an array payload directly.
	 *
	 * @return void
	 */
	public function testExecuteMappingAcceptsArrayPayload(): void {
		$payload = [
			'name' => 'inline',
			'mapping' => ['out' => 'in.value'],
			'passThrough' => false,
		];

		$result = $this->service->executeMapping(
			$payload,
			['in' => ['value' => 'hello']],
			false
		);

		$this->assertSame(['out' => 'hello'], $result);
	}//end testExecuteMappingAcceptsArrayPayload()

	/**
	 * Test that executeMapping accepts a hydrated OrMapping value object.
	 *
	 * @return void
	 */
	public function testExecuteMappingAcceptsHydratedOrMapping(): void {
		$mapping = (new OrMapping())->hydrate(
			[
				'name' => 'hydrated',
				'mapping' => ['copy' => 'src'],
				'passThrough' => false,
			]
		);

		$result = $this->service->executeMapping($mapping, ['src' => 'value']);

		$this->assertSame(['copy' => 'value'], $result);
	}//end testExecuteMappingAcceptsHydratedOrMapping()

	/**
	 * Test that executeMapping accepts an ObjectEntity directly.
	 *
	 * @return void
	 */
	public function testExecuteMappingAcceptsObjectEntity(): void {
		$object = new ObjectEntity();
		$object->setObject(
			[
				'name' => 'entity-form',
				'mapping' => ['x' => 'a.b'],
				'passThrough' => false,
			]
		);

		$result = $this->service->executeMapping($object, ['a' => ['b' => 'deep']]);

		$this->assertSame(['x' => 'deep'], $result);
	}//end testExecuteMappingAcceptsObjectEntity()

	/**
	 * Test that executeMapping resolves a string id through OR.
	 *
	 * @return void
	 */
	public function testExecuteMappingResolvesStringIdThroughOr(): void {
		$object = new ObjectEntity();
		$object->setObject(
			[
				'name' => 'resolved',
				'mapping' => ['out' => 'in'],
				'passThrough' => false,
			]
		);

		$this->orObjectService->expects($this->once())
			->method('find')
			->with(...LegacyObjectArgs::with(method: 'find', expected: [
					'id' => 'lookup-uuid',
					'register' => 'integriq',
					'schema' => 'mapping',
				]))
			->willReturn($object);

		$result = $this->service->executeMapping('lookup-uuid', ['in' => 'value']);

		$this->assertSame(['out' => 'value'], $result);
	}//end testExecuteMappingResolvesStringIdThroughOr()

	/**
	 * Test that executeMapping resolves a string slug through OR.
	 *
	 * @return void
	 */
	public function testExecuteMappingResolvesStringSlugThroughOr(): void {
		$object = new ObjectEntity();
		$object->setObject(
			[
				'name' => 'resolved',
				'mapping' => ['out' => 'in'],
				'passThrough' => false,
			]
		);

		$this->orObjectService->expects($this->once())
			->method('find')
			->with(...LegacyObjectArgs::with(method: 'find', expected: [
					'id' => 'lookup-slug',
					'register' => 'integriq',
					'schema' => 'mapping',
				]))
			->willReturn(null);

		$this->orObjectService->expects($this->once())
			->method('findAll')
			->with(
				config: [
					'filters' => [
						'register' => 'integriq',
						'schema' => 'mapping',
						'slug' => 'lookup-slug',
					],
				]
			)
			->willReturn(['results' => [$object]]);

		$result = $this->service->executeMapping('lookup-slug', ['in' => 'value']);

		$this->assertSame(['out' => 'value'], $result);
	}//end testExecuteMappingResolvesStringSlugThroughOr()

	/**
	 * Test that executeMapping renders Twig template strings.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/mapping-and-search/spec.md#scenario-twig-rendered-field-mapping
	 */
	public function testExecuteMappingRendersTwigTemplate(): void {
		$payload = [
			'name' => 'twig',
			'mapping' => ['rendered' => '{{ name | upper }}'],
			'passThrough' => false,
		];

		$result = $this->service->executeMapping($payload, ['name' => 'world']);

		$this->assertSame(['rendered' => 'WORLD'], $result);
	}//end testExecuteMappingRendersTwigTemplate()

	/**
	 * Test that coordinateStringToArray splits a coordinate pair list.
	 *
	 * @return void
	 */
	public function testCoordinateStringToArraySplitsPairs(): void {
		$result = $this->service->coordinateStringToArray('4.88525 52.37025');

		$this->assertSame(['4.88525', '52.37025'], $result);
	}//end testCoordinateStringToArraySplitsPairs()

	/**
	 * Test that coordinateStringToArray collects multiple pairs.
	 *
	 * @return void
	 */
	public function testCoordinateStringToArrayCollectsMultiplePairs(): void {
		$result = $this->service->coordinateStringToArray('1.0 2.0 3.0 4.0');

		$this->assertSame([['1.0', '2.0'], ['3.0', '4.0']], $result);
	}//end testCoordinateStringToArrayCollectsMultiplePairs()

	/**
	 * A rule reads its mapping unscoped, so a public endpoint's anonymous
	 * caller is served: in the caller's scope OpenRegister's tenancy hides
	 * every integriq object from an anonymous request and the call was a 500.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-11-29-ori-public-serving/specs/ori-public-serving/spec.md
	 */
	public function testARuleReadsItsMappingUnscopedSoAnAnonymousCallerIsServed(): void {
		$mappingEntity = new ObjectEntity();
		$mappingEntity->setUuid('mapping-uuid');
		$mappingEntity->setObject(['name' => 'ORI item fields', 'mapping' => ['id' => 'uuid']]);
		$mappingEntity->setOrganisation('org-a');
		$this->orObjectService->expects($this->once())
			->method('find')
			->with('mapping-uuid', $this->anything(), false, false)
			->willReturn($mappingEntity);

		$rule = new ObjectEntity();
		$rule->setObject(['configuration' => ['mapping' => 'mapping-uuid']]);
		$rule->setOrganisation('org-a');

		$mapping = $this->service->getRuleMapping(mappingId: 'mapping-uuid', rule: $rule);

		$this->assertSame(expected: 'ORI item fields', actual: $mapping->getName());
	}//end testARuleReadsItsMappingUnscopedSoAnAnonymousCallerIsServed()

	/**
	 * Unscoped is bounded by the rule's organisation: a mapping of another
	 * organisation is not found, as if it did not exist.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-11-29-ori-public-serving/specs/ori-public-serving/spec.md
	 */
	public function testAMappingOfAnotherOrganisationIsNotFoundForTheRule(): void {
		$mappingEntity = new ObjectEntity();
		$mappingEntity->setObject(['name' => 'Other tenant mapping']);
		$mappingEntity->setOrganisation('org-b');
		$this->orObjectService->method('find')->willReturn($mappingEntity);

		$rule = new ObjectEntity();
		$rule->setOrganisation('org-a');

		$this->expectException(exception: DoesNotExistException::class);
		$this->service->getRuleMapping(mappingId: 'mapping-uuid', rule: $rule);
	}//end testAMappingOfAnotherOrganisationIsNotFoundForTheRule()

	/**
	 * A missing mapping is not found for the rule either.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-11-29-ori-public-serving/specs/ori-public-serving/spec.md
	 */
	public function testAMissingMappingIsNotFoundForTheRule(): void {
		$this->orObjectService->method('find')->willReturn(null);

		$this->expectException(exception: DoesNotExistException::class);
		$this->service->getRuleMapping(mappingId: 'gone', rule: new ObjectEntity());
	}//end testAMissingMappingIsNotFoundForTheRule()

	/**
	 * Without OpenRegister's engine an evaluation fails naming it.
	 *
	 * @return void
	 */
	public function testExecuteMappingWithoutAnEngineFailsNamingIt(): void {
		$service = new MappingService(orObjectService: $this->orObjectService);

		$this->expectException(\RuntimeException::class);
		$this->expectExceptionMessage('OpenRegister\'s mapping engine is not available');
		$service->executeMapping(mapping: ['name' => 'm', 'mapping' => ['a' => 'b']], input: []);
	}//end testExecuteMappingWithoutAnEngineFailsNamingIt()

	/**
	 * A reference nothing resolves is refused, naming it.
	 *
	 * @return void
	 */
	public function testExecuteMappingRefusesAnUnresolvableReference(): void {
		$this->orObjectService->method('find')->willThrowException(new DoesNotExistException('missing'));
		$this->orObjectService->method('findAll')->willReturn(['results' => [], 'total' => 0]);

		$this->expectException(\InvalidArgumentException::class);
		$this->expectExceptionMessage('Mapping "no-such-mapping" could not be resolved through OpenRegister.');
		$this->service->executeMapping(mapping: 'no-such-mapping', input: []);
	}//end testExecuteMappingRefusesAnUnresolvableReference()

	/**
	 * Rows that come back as plain arrays are hydrated too.
	 *
	 * @return void
	 */
	public function testGetMappingsHydratesPlainRows(): void {
		$this->orObjectService->method('findAll')->willReturn([['name' => 'plain', 'mapping' => []]]);

		$result = $this->service->getMappings();

		$this->assertCount(1, $result);
		$this->assertSame('plain', $result[0]->getName());
	}//end testGetMappingsHydratesPlainRows()

}//end class
