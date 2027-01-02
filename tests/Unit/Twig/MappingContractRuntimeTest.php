<?php

/**
 * Unit tests for MappingContractRuntime: an object's outside id and an outside id's object, in either direction.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Twig
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Twig;

use OCA\Integriq\Service\SynchronizationContractServiceInterface;
use OCA\Integriq\Twig\MappingContractRuntime;
use OCA\OpenRegister\Db\ObjectEntity;
use PHPUnit\Framework\TestCase;

/**
 * Inbound the object is the target, outbound the origin; another synchronization's contract is never read.
 *
 * @spec openspec/changes/github-ids-on-contracts/specs/issue-tracker-sync/spec.md#requirement-github-cases-hold-no-github-ids
 */
final class MappingContractRuntimeTest extends TestCase {

	/**
	 * The runtime over these contracts; the store applies the filters it is given, except the synchronization.
	 *
	 * @param list<array<string, string>> $contracts The contracts.
	 *
	 * @return MappingContractRuntime
	 */
	private function runtime(array $contracts): MappingContractRuntime {
		return $this->runtimeResolving(contracts: $contracts, synchronization: null);
	}//end runtime()

	/**
	 * The runtime over these contracts, with the synchronization filter applied and a slug resolver.
	 *
	 * @param list<array<string, string>>   $contracts       The contracts.
	 * @param (\Closure(string): string)|null $synchronization The slug resolver.
	 * @param bool                          $bySync          Whether the store applies the synchronization filter.
	 *
	 * @return MappingContractRuntime
	 */
	private function runtimeResolving(array $contracts, ?\Closure $synchronization, bool $bySync=false): MappingContractRuntime {
		$store = $this->createMock(SynchronizationContractServiceInterface::class);
		$store->method('findAllObjects')->willReturnCallback(
			function (array $filters = []) use ($contracts, $bySync): array {
				if ($bySync === false) {
					unset($filters['synchronizationId']);
				}

				$found = array_filter($contracts, static fn (array $c): bool => array_intersect_assoc($filters, $c) === $filters);
				return array_map(
					function (array $data): ObjectEntity {
						$entity = $this->createMock(ObjectEntity::class);
						$entity->method('jsonSerialize')->willReturn($data);
						return $entity;
					},
					array_values($found)
				);
			}
		);

		return new MappingContractRuntime(contracts: $store, synchronization: $synchronization);
	}//end runtimeResolving()

	/**
	 * Both directions give the counterpart; another synchronization and a blank id give ''.
	 *
	 * @return void
	 */
	public function testBothDirections(): void {
		$runtime = $this->runtime(
			[
				['synchronizationId' => 'jira-issues', 'originId' => '10082', 'targetId' => 'case-a'],
				['synchronizationId' => 'github-issues', 'originId' => 'github:o/r#1', 'targetId' => 'case-a'],
				['synchronizationId' => 'github-issues', 'originId' => 'case-b', 'targetId' => 'github:o/r#2'],
			]
		);

		$this->assertSame('github:o/r#1', $runtime->contractExternalId(objectId: 'case-a', synchronizationId: 'github-issues'));
		$this->assertSame('10082', $runtime->contractExternalId(objectId: 'case-a', synchronizationId: 'jira-issues'));
		$this->assertSame('github:o/r#2', $runtime->contractExternalId(objectId: 'case-b', synchronizationId: 'github-issues'));
		$this->assertSame('case-a', $runtime->contractObjectId(externalId: 'github:o/r#1', synchronizationId: 'github-issues'));
		$this->assertSame('case-b', $runtime->contractObjectId(externalId: 'github:o/r#2', synchronizationId: 'github-issues'));
		$this->assertSame('', $runtime->contractObjectId(externalId: '10082', synchronizationId: 'github-issues'));
		$this->assertSame('', $runtime->contractExternalId(objectId: ' ', synchronizationId: 'github-issues'));
		$this->assertSame('', $runtime->contractExternalId(objectId: 'case-a', synchronizationId: ''));
		$this->assertSame(['contractLinks', 'contractExternalId', 'contractObjectId'], MappingContractRuntime::FUNCTIONS);
	}//end testBothDirections()

	/**
	 * A contract stores its synchronization by uuid; a template that names it by slug still finds it, and the slug is resolved once.
	 *
	 * @return void
	 */
	public function testSlugResolvesToTheStoredUuid(): void {
		$calls = 0;
		$runtime = $this->runtimeResolving(
			contracts: [
				['synchronizationId' => 'uuid-github', 'originId' => 'github:o/r#7', 'targetId' => 'case-7'],
				['synchronizationId' => 'uuid-jira', 'originId' => 'github:o/r#8', 'targetId' => 'case-8'],
			],
			synchronization: function (string $reference) use (&$calls): string {
				$calls++;
				return ['github-issues' => 'uuid-github', 'jira-issues' => 'uuid-jira'][$reference] ?? '';
			},
			bySync: true
		);

		$this->assertSame('case-7', $runtime->contractObjectId(externalId: 'github:o/r#7', synchronizationId: 'github-issues'));
		$this->assertSame('github:o/r#7', $runtime->contractExternalId(objectId: 'case-7', synchronizationId: 'github-issues'));
		$this->assertSame('', $runtime->contractObjectId(externalId: 'github:o/r#8', synchronizationId: 'github-issues'));
		$this->assertSame('case-7', $runtime->contractObjectId(externalId: 'github:o/r#7', synchronizationId: 'uuid-github'));
		$this->assertSame('', $runtime->contractObjectId(externalId: 'github:o/r#7', synchronizationId: 'unknown'));
		$this->assertSame(3, $calls);
	}//end testSlugResolvesToTheStoredUuid()
}//end class
