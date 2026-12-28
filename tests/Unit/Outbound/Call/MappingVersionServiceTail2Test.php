<?php

/**
 * Tail coverage tests for MappingVersionService.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Outbound\Call
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Outbound\Call;

use OCA\Integriq\Outbound\Call\MappingVersionService;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Service\ObjectService;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * Covers an unversioned snapshot, a malformed stored snapshot, a mapping
 * row of another slug and a findAll answer whose results are not a list.
 */
#[CoversClass(\OCA\Integriq\Outbound\Call\MappingVersionService::class)]
final class MappingVersionServiceTail2Test extends TestCase {

	/**
	 * An entity holding this data.
	 *
	 * @param array $data The object data.
	 *
	 * @return ObjectEntity
	 */
	private function entity(array $data): ObjectEntity {
		$entity = new ObjectEntity();
		$entity->setObject($data);
		return $entity;
	}//end entity()

	/**
	 * A mapping without a version is never snapshotted and nothing is read or written.
	 *
	 * @return void
	 */
	public function testUnversionedMappingIsNotSnapshotted(): void {
		$objects = $this->createMock(ObjectService::class);
		$objects->expects($this->never())->method('findAll');
		$objects->expects($this->never())->method('saveObject');

		$this->assertSame('', (new MappingVersionService($objects))->snapshot(['slug' => 'zaak-in', 'version' => '  ']));
	}//end testUnversionedMappingIsNotSnapshotted()

	/**
	 * A stored snapshot whose body is not a map resolves to an empty mapping at that version.
	 *
	 * @return void
	 */
	public function testMalformedStoredSnapshotResolvesToEmptyMapping(): void {
		$objects = $this->createMock(ObjectService::class);
		$objects->method('findAll')->willReturn(
			['results' => [$this->entity(['mapping' => 'zaak-in', 'version' => '1.0.0', 'snapshot' => 'corrupt'])]]
		);

		$this->assertSame(
			['version' => '1.0.0', 'mapping' => []],
			(new MappingVersionService($objects))->resolve('zaak-in', '1.0.0')
		);
	}//end testMalformedStoredSnapshotResolvesToEmptyMapping()

	/**
	 * A mapping row of another slug is not the current mapping.
	 *
	 * @return void
	 */
	public function testMappingRowOfAnotherSlugIsIgnored(): void {
		$objects = $this->createMock(ObjectService::class);
		$objects->method('findAll')->willReturn([$this->entity(['slug' => 'zaak-out', 'version' => '2.0.0'])]);

		$this->assertSame(
			['recorded' => '1.0.0', 'current' => '', 'differ' => false],
			(new MappingVersionService($objects))->choices('zaak-in', '1.0.0')
		);
	}//end testMappingRowOfAnotherSlugIsIgnored()

	/**
	 * Results that are not a list are read as no rows.
	 *
	 * @return void
	 */
	public function testNonListResultsAreNoRows(): void {
		$objects = $this->createMock(ObjectService::class);
		$objects->method('findAll')->willReturn(['results' => 'unavailable']);

		$this->assertSame(
			['version' => '3.0.0', 'mapping' => []],
			(new MappingVersionService($objects))->resolve('zaak-in', '1.0.0', ' 3.0.0 ')
		);
	}//end testNonListResultsAreNoRows()
}//end class
