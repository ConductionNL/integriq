<?php

/**
 * Unit tests for VngQuery.
 *
 * SPDX-FileCopyrightText: 2024 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2024 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service;

use OCA\Integriq\Service\VngQuery;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Service\ObjectService as OrObjectService;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/**
 * VNG filter operators and `expand=` for an endpoint, outside the mapping engine.
 */
class VngQueryTest extends TestCase {

	/**
	 * The OpenRegister object service that resolves expanded relations.
	 *
	 * @var OrObjectService&MockObject
	 */
	private OrObjectService $orObjectService;

	/**
	 * The service under test.
	 *
	 * @var VngQuery
	 */
	private VngQuery $service;

	/**
	 * Set up the service with a mocked object service.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();

		$this->orObjectService = $this->createMock(OrObjectService::class);
		$this->service         = new VngQuery(objectService: $this->orObjectService);
	}//end setUp()

	/**
	 * A double-underscore icontains operator translates to a nested OpenRegister filter fragment.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/mapping-and-search/spec.md#scenario-double-underscore-operator-maps-to-a-search-filter
	 */
	public function testTranslateVngFilterOperatorsHandlesIcontains(): void {
		$result = $this->service->translateVngFilterOperators(['achternaam__icontains' => 'moulin']);

		$this->assertSame(['achternaam' => ['icontains' => 'moulin']], $result);
	}//end testTranslateVngFilterOperatorsHandlesIcontains()

	/**
	 * A key without a `__` suffix passes through as a plain equality filter.
	 *
	 * @return void
	 */
	public function testTranslateVngFilterOperatorsPassesThroughEquality(): void {
		$result = $this->service->translateVngFilterOperators(['status' => 'actief']);

		$this->assertSame(['status' => 'actief'], $result);
	}//end testTranslateVngFilterOperatorsPassesThroughEquality()

	/**
	 * An unsupported lookup operator is rejected rather than silently dropped.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/mapping-and-search/spec.md#scenario-unknown-operator-is-rejected-not-silently-ignored
	 */
	public function testTranslateVngFilterOperatorsRejectsUnknownOperator(): void {
		$this->expectException(\Exception::class);
		$this->expectExceptionMessageMatches('/Unsupported VNG filter operator/');

		$this->service->translateVngFilterOperators(['achternaam__bogus' => 'x']);
	}//end testTranslateVngFilterOperatorsRejectsUnknownOperator()

	/**
	 * A partijIdentificator codeSoortObjectId/objectId pair for BSN resolves against the stored hash.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/mapping-and-search/spec.md#scenario-partijidentificator-filter-resolves-against-hashed-identity
	 */
	public function testTranslateVngFilterOperatorsHashesBsnIdentityFilter(): void {
		$result = $this->service->translateVngFilterOperators(
			[
				'partijIdentificator__codeSoortObjectId' => 'bsn',
				'partijIdentificator__objectId' => '999993653',
			]
		);

		$this->assertSame('bsn', $result['partijIdentificator']['codeSoortObjectId']);
		$this->assertSame(hash('sha256', '999993653'), $result['partijIdentificator']['objectId']);
		$this->assertNotSame('999993653', $result['partijIdentificator']['objectId']);
	}//end testTranslateVngFilterOperatorsHashesBsnIdentityFilter()

	/**
	 * A non-BSN identity filter pair folds without hashing.
	 *
	 * @return void
	 */
	public function testTranslatePartijIdentificatorFilterPassesThroughNonBsn(): void {
		$result = $this->service->translatePartyIdentifierFilter('rsin', '123456782');

		$this->assertSame(['codeSoortObjectId' => 'rsin', 'objectId' => '123456782'], $result);
	}//end testTranslatePartijIdentificatorFilterPassesThroughNonBsn()

	/**
	 * expand= embeds a named relation inline by resolving it through OpenRegister.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/mapping-and-search/spec.md#scenario-expand-embeds-a-named-relation-inline
	 */
	public function testExpandRelationsEmbedsNamedRelationInline(): void {
		$related = new ObjectEntity();
		$related->setUuid('related-uuid');
		$related->setObject(['adres' => '0612345678']);

		$this->orObjectService->expects($this->once())
			->method('find')
			->willReturnCallback(fn ($id) => ($id === 'related-uuid') ? $related : null);

		$result = $this->service->expandRelations(
			data: ['id' => 'partij-1', 'digitaleAdressen' => 'related-uuid'],
			expand: ['digitaleAdressen']
		);

		$this->assertSame(['adres' => '0612345678'], $result['digitaleAdressen']);
	}//end testExpandRelationsEmbedsNamedRelationInline()

	/**
	 * expand= resolves every item of a list-valued relation.
	 *
	 * @return void
	 */
	public function testExpandRelationsResolvesListOfRelations(): void {
		$first = new ObjectEntity();
		$first->setUuid('a');
		$first->setObject(['adres' => '1']);
		$second = new ObjectEntity();
		$second->setUuid('b');
		$second->setObject(['adres' => '2']);

		$this->orObjectService->method('find')->willReturnCallback(
			fn ($id) => ($id === 'a') ? $first : $second
		);

		$result = $this->service->expandRelations(
			data: ['digitaleAdressen' => ['a', 'b']],
			expand: ['digitaleAdressen']
		);

		$this->assertCount(2, $result['digitaleAdressen']);
		$this->assertSame('1', $result['digitaleAdressen'][0]['adres']);
		$this->assertSame('2', $result['digitaleAdressen'][1]['adres']);
	}//end testExpandRelationsResolvesListOfRelations()

	/**
	 * Expansion beyond the depth cap stops and documents the truncation.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/mapping-and-search/spec.md#scenario-expand-depth-is-bounded
	 */
	public function testExpandRelationsStopsAtDepthCap(): void {
		$result = $this->service->expandRelations(
			data: ['digitaleAdressen' => 'some-uuid'],
			expand: ['digitaleAdressen'],
			maxDepth: 0
		);

		$this->assertSame(['digitaleAdressen'], $result['_truncatedExpand']);
	}//end testExpandRelationsStopsAtDepthCap()

	/**
	 * A relation key absent from the data is left untouched (no-op).
	 *
	 * @return void
	 */
	public function testExpandRelationsIgnoresAbsentKey(): void {
		$data = ['id' => 'partij-1'];
		$result = $this->service->expandRelations(data: $data, expand: ['digitaleAdressen']);

		$this->assertSame($data, $result);
	}//end testExpandRelationsIgnoresAbsentKey()

	/**
	 * A codeSoortObjectId filter without a paired objectId stands alone.
	 *
	 * @return void
	 */
	public function testStandaloneCodeSoortObjectIdIsKept(): void {
		$result = $this->service->translateVngFilterOperators(['partij__codeSoortObjectId' => 'rsin']);

		$this->assertSame(['partij' => ['codeSoortObjectId' => 'rsin']], $result);
	}//end testStandaloneCodeSoortObjectIdIsKept()

	/**
	 * An empty expand list returns the data untouched without lookups.
	 *
	 * @return void
	 */
	public function testExpandRelationsWithoutExpandIsANoOp(): void {
		$this->orObjectService->expects($this->never())->method('find');

		$this->assertSame(['a' => 'uuid'], $this->service->expandRelations(data: ['a' => 'uuid'], expand: []));
	}//end testExpandRelationsWithoutExpandIsANoOp()

	/**
	 * Empty and unresolvable relation values are kept as they are.
	 *
	 * @return void
	 */
	public function testUnresolvableRelationValuesAreKept(): void {
		$this->orObjectService->expects($this->once())->method('find')->with(id: 'missing')->willReturn(null);

		$result = $this->service->expandRelations(
			data: ['empty' => '', 'gone' => 'missing'],
			expand: ['empty', 'gone']
		);

		$this->assertSame(['empty' => '', 'gone' => 'missing'], $result);
	}//end testUnresolvableRelationValuesAreKept()

	/**
	 * A dotted expand path recurses into the resolved object while depth remains.
	 *
	 * @return void
	 */
	public function testNestedExpandRecursesWithinDepth(): void {
		$partij = new ObjectEntity();
		$partij->setObject(['digitaleAdressen' => 'adres-uuid']);
		$adres = new ObjectEntity();
		$adres->setObject(['adres' => 'x@example.nl']);

		$this->orObjectService->method('find')->willReturnCallback(
			fn ($id) => ($id === 'partij-uuid') ? $partij : $adres
		);

		$result = $this->service->expandRelations(
			data: ['betrokkene' => 'partij-uuid'],
			expand: ['betrokkene.digitaleAdressen']
		);

		$this->assertSame(['adres' => 'x@example.nl'], $result['betrokkene']['digitaleAdressen']);
	}//end testNestedExpandRecursesWithinDepth()

	/**
	 * A dotted expand path at the last depth level documents the truncation.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/mapping-and-search/spec.md#scenario-expand-depth-is-bounded
	 */
	public function testNestedExpandAtDepthOneIsTruncated(): void {
		$partij = new ObjectEntity();
		$partij->setObject(['digitaleAdressen' => 'adres-uuid']);
		$this->orObjectService->expects($this->once())->method('find')->willReturn($partij);

		$result = $this->service->expandRelations(
			data: ['betrokkene' => 'partij-uuid'],
			expand: ['betrokkene.digitaleAdressen'],
			maxDepth: 1
		);

		$this->assertSame(
			['digitaleAdressen' => 'adres-uuid', '_truncatedExpand' => ['digitaleAdressen']],
			$result['betrokkene']
		);
	}//end testNestedExpandAtDepthOneIsTruncated()
}//end class
