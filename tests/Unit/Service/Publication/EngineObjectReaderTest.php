<?php

/**
 * The engine object reader pages through a schema's objects and finds one by uuid.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service\Publication
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2
 *
 * @spec openspec/changes/publication-regime-mappings-from-decidiq/specs/woo-index-mapping/spec.md#requirement-an-object-type-is-bound-to-a-publication-category-req-woom-004
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\Publication;

use OCA\Integriq\Service\Publication\EngineObjectReader;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Service\ObjectService as ORObjectService;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/**
 * Paging, merging of the uuid into the row and the failure paths of the reader.
 */
#[CoversClass(EngineObjectReader::class)]
final class EngineObjectReaderTest extends TestCase {

	// phpcs:disable PEAR.Commenting.FunctionComment.Missing -- arrange/act/assert PHPUnit conventions.

	/**
	 * The object service double.
	 *
	 * @var ORObjectService&MockObject
	 */
	private ORObjectService&MockObject $objectService;

	protected function setUp(): void {
		$this->objectService = $this->getMockBuilder(className: ORObjectService::class)->disableOriginalConstructor()->getMock();
	}//end setUp()

	private function entity(string $uuid, array $object): ObjectEntity {
		$entity = new ObjectEntity();
		$entity->setUuid($uuid);
		$entity->setObject($object);

		return $entity;
	}//end entity()

	public function testAShortFirstPageEndsTheReadAndEachRowCarriesItsUuid(): void {
		$this->objectService->expects($this->once())->method('findAll')->willReturn(
			['results' => [$this->entity(uuid: 'u-1', object: ['title' => 'A']), $this->entity(uuid: 'u-2', object: ['title' => 'B'])]]
		);

		$rows = (new EngineObjectReader(objectService: $this->objectService))->rows(register: 'r', schema: 's');

		$this->assertSame(expected: [['title' => 'A', 'id' => 'u-1'], ['title' => 'B', 'id' => 'u-2']], actual: $rows);
	}//end testAShortFirstPageEndsTheReadAndEachRowCarriesItsUuid()

	public function testAFullPageMakesTheReaderAskForTheNextOne(): void {
		$full = array_fill(0, EngineObjectReader::PAGE_SIZE, $this->entity(uuid: 'u-x', object: []));
		$offsets = [];
		$this->objectService->method('findAll')->willReturnCallback(
			function (array $config) use (&$offsets, $full): array {
				$offsets[] = $config['offset'];
				if (count($offsets) === 1) {
					return ['results' => $full];
				}

				return ['results' => [$this->entity(uuid: 'u-last', object: [])]];
			}
		);

		$rows = (new EngineObjectReader(objectService: $this->objectService))->rows(register: 'r', schema: 's');

		$this->assertSame(expected: [0, 500], actual: $offsets);
		$this->assertCount(expectedCount: (EngineObjectReader::PAGE_SIZE + 1), haystack: $rows);
	}//end testAFullPageMakesTheReaderAskForTheNextOne()

	public function testTheReadStopsAtTheMaximumNumberOfPages(): void {
		$full = array_fill(0, EngineObjectReader::PAGE_SIZE, $this->entity(uuid: 'u-x', object: []));
		$this->objectService->expects($this->exactly(count: EngineObjectReader::MAX_PAGES))->method('findAll')->willReturn(['results' => $full]);

		(new EngineObjectReader(objectService: $this->objectService))->rows(register: 'r', schema: 's');
	}//end testTheReadStopsAtTheMaximumNumberOfPages()

	public function testAnythingThatIsNotAnObjectEntityIsSkipped(): void {
		$this->objectService->method('findAll')->willReturn(['results' => ['junk', $this->entity(uuid: 'u-1', object: ['a' => 1])]]);

		$rows = (new EngineObjectReader(objectService: $this->objectService))->rows(register: 'r', schema: 's');

		$this->assertSame(expected: [['a' => 1, 'id' => 'u-1']], actual: $rows);
	}//end testAnythingThatIsNotAnObjectEntityIsSkipped()

	public function testOneReturnsTheObjectWithItsUuid(): void {
		$this->objectService->method('find')->willReturn($this->entity(uuid: 'u-1', object: ['a' => 1]));

		$row = (new EngineObjectReader(objectService: $this->objectService))->one(register: 'r', schema: 's', uuid: 'u-1');

		$this->assertSame(expected: ['a' => 1, 'id' => 'u-1'], actual: $row);
	}//end testOneReturnsTheObjectWithItsUuid()

	public function testOneAnswersNullWhenTheFoundObjectIsAnotherOne(): void {
		$this->objectService->method('find')->willReturn($this->entity(uuid: 'u-other', object: ['a' => 1]));

		$this->assertNull(actual: (new EngineObjectReader(objectService: $this->objectService))->one(register: 'r', schema: 's', uuid: 'u-1'));
	}//end testOneAnswersNullWhenTheFoundObjectIsAnotherOne()

	public function testOneAnswersNullWhenTheLookupThrows(): void {
		$this->objectService->method('find')->willThrowException(new \RuntimeException(message: 'not found'));

		$this->assertNull(actual: (new EngineObjectReader(objectService: $this->objectService))->one(register: 'r', schema: 's', uuid: 'u-1'));
	}//end testOneAnswersNullWhenTheLookupThrows()
}//end class
