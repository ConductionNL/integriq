<?php

/**
 * Unit tests for ContractLinks: a core object's outside links, read from its contracts.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2
 *
 * @spec openspec/changes/contract-links-read/specs/contract-links/spec.md
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service;

use OCA\Integriq\Service\ContractLinks;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Service\ObjectService as OrObjectService;
use PHPUnit\Framework\TestCase;

/**
 * One entry per contract with the synchronization's name and source; an empty list for an unlinked object.
 *
 * @spec openspec/changes/contract-links-read/specs/contract-links/spec.md#requirement-the-outside-links-of-a-core-object-are-read-from-its-contracts
 */
final class ContractLinksTest extends TestCase {

	/**
	 * An object entity with a uuid and data.
	 *
	 * @param string               $uuid The uuid.
	 * @param array<string, mixed> $data The data.
	 *
	 * @return ObjectEntity
	 */
	private function entity(string $uuid, array $data): ObjectEntity {
		$entity = $this->createMock(ObjectEntity::class);
		$entity->method('getUuid')->willReturn($uuid);
		$entity->method('getObject')->willReturn($data);
		return $entity;
	}//end entity()

	/**
	 * Scenario: a linked object returns its links.
	 *
	 * @return void
	 */
	public function testALinkedObjectReturnsItsLinks(): void {
		$objects = $this->createMock(OrObjectService::class);
		$objects->expects($this->exactly(2))->method('findAll')
			->willReturnCallback(function (...$args): array {
				$filters = $args[0]['filters'];
				$this->assertSame('synchronization_contract', $filters['schema']);
				if (isset($filters['targetId']) === true) {
					$this->assertSame('case-82', $filters['targetId']);
					return ['results' => [
						$this->entity('contract-1', ['synchronizationId' => 'sync-1', 'originId' => '10007', 'targetId' => 'case-82', 'originKey' => 'JIRA-7', 'originUrl' => 'https://jira.example.org/browse/JIRA-7']),
						$this->entity('contract-2', ['synchronizationId' => 'sync-1', 'originId' => '42', 'targetId' => 'case-82']),
					]];
				}

				$this->assertSame('case-82', $filters['originId']);
				return ['results' => [
					$this->entity('contract-3', ['synchronizationId' => 'sync-1', 'originId' => 'case-82', 'targetId' => 'o/r#5']),
				]];
			});
		$objects->expects($this->exactly(2))->method('find')->willReturnCallback(fn (...$args): ObjectEntity => match ($args[0]) {
			'sync-1' => $this->entity('sync-1', ['name' => 'Jira cases', 'sourceId' => 'src-1']),
			'src-1' => $this->entity('src-1', ['name' => 'Jira']),
		});

		$links = (new ContractLinks(objectService: $objects))->forTarget(targetId: 'case-82');

		$this->assertCount(3, $links);
		$this->assertSame('inbound', $links[0]['direction']);
		$this->assertSame('10007', $links[0]['externalId']);
		$this->assertSame(['id' => 'sync-1', 'name' => 'Jira cases'], $links[0]['synchronization']);
		$this->assertSame(['id' => 'src-1', 'name' => 'Jira'], $links[0]['source']);
		$this->assertSame('10007', $links[0]['originId']);
		$this->assertSame('JIRA-7', $links[0]['originKey']);
		$this->assertSame('https://jira.example.org/browse/JIRA-7', $links[0]['originUrl']);
		$this->assertSame('42', $links[1]['originId']);
		$this->assertNull($links[1]['originKey']);
		$this->assertNull($links[1]['originUrl']);
		$this->assertSame('outbound', $links[2]['direction']);
		$this->assertSame('o/r#5', $links[2]['externalId']);
		$this->assertSame('case-82', $links[2]['originId']);
	}//end testALinkedObjectReturnsItsLinks()

	/**
	 * Scenario: an unlinked object returns an empty list.
	 *
	 * @return void
	 */
	public function testAnUnlinkedObjectReturnsAnEmptyList(): void {
		$objects = $this->createMock(OrObjectService::class);
		$objects->method('findAll')->willReturn(['results' => []]);
		$objects->expects($this->never())->method('find');

		$this->assertSame([], (new ContractLinks(objectService: $objects))->forTarget(targetId: 'case-0'));
	}//end testAnUnlinkedObjectReturnsAnEmptyList()

	/**
	 * A blank uuid reads nothing.
	 *
	 * @return void
	 */
	public function testABlankUuidReadsNothing(): void {
		$objects = $this->createMock(OrObjectService::class);
		$objects->expects($this->never())->method('findAll');

		$this->assertSame([], (new ContractLinks(objectService: $objects))->forTarget(targetId: ' '));
	}//end testABlankUuidReadsNothing()

	/**
	 * Scenario: a core object is found by the outside key its contract holds; both ends are
	 * offered when they read as a uuid, each once.
	 *
	 * @return void
	 */
	public function testAnOutsideKeyFindsTheObjectsItsContractsLink(): void {
		$case = '5f0c2a8e-1b2c-4d3e-8f90-a1b2c3d4e5f6';
		$objects = $this->createMock(OrObjectService::class);
		$objects->expects($this->once())->method('findAll')->willReturnCallback(function (...$args) use ($case): array {
			$this->assertSame(['register' => 'integriq', 'schema' => 'synchronization_contract', 'originKey' => 'CON-1845'], $args[0]['filters']);
			return ['results' => [
				$this->entity('contract-1', ['originId' => '10042', 'targetId' => $case, 'originKey' => 'CON-1845']),
				$this->entity('contract-2', ['originId' => $case, 'targetId' => '412', 'originKey' => 'CON-1845']),
			]];
		});

		$this->assertSame([$case], (new ContractLinks(objectService: $objects))->objectsForKey(key: ' CON-1845 '));
	}//end testAnOutsideKeyFindsTheObjectsItsContractsLink()

	/**
	 * A blank key reads nothing.
	 *
	 * @return void
	 */
	public function testABlankKeyReadsNothing(): void {
		$objects = $this->createMock(OrObjectService::class);
		$objects->expects($this->never())->method('findAll');

		$this->assertSame([], (new ContractLinks(objectService: $objects))->objectsForKey(key: ''));
	}//end testABlankKeyReadsNothing()
}//end class
