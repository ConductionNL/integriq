<?php

/**
 * Unit tests for CaseJiraIds and CaseJiraIdsMigration: existing cases hand their Jira ids to their contracts.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service;

use OCA\Integriq\Service\CaseJiraIds;
use OCA\Integriq\Service\CaseJiraIdsMigration;
use OCA\Integriq\Service\SynchronizationContractServiceInterface;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Service\ObjectService as OrObjectService;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * A dry run only counts; an apply fills the contract and clears the case silently; a case without a contract is left alone.
 *
 * @spec openspec/changes/jira-ids-on-contracts/specs/jira-tempo-sync/spec.md#requirement-existing-cases-hand-their-jira-ids-to-their-contracts
 */
final class CaseJiraIdsMigrationTest extends TestCase {

	/**
	 * An entity with a uuid and data.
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
	 * A Jira case as the package wrote it before the move.
	 *
	 * @return array<string, mixed>
	 */
	private static function jiraCase(): array {
		return [
			'title'            => 'Synthetic issue',
			'identifier'       => 'CON-42',
			'originSystem'     => 'jira-cloud',
			'originIdentifier' => 'CON-42',
			'properties'       => [
				['name' => 'externeSleutel', 'value' => 'CON-42'],
				['name' => 'issueUrl', 'value' => 'https://example.atlassian.net/browse/CON-42'],
				['name' => 'trackerStatus', 'value' => 'open'],
			],
		];
	}//end jiraCase()

	/**
	 * The migration over these cases and contracts (by target uuid).
	 *
	 * @param array<string, array<string, mixed>>            $cases     Case data by uuid.
	 * @param array<string, list<array<string, mixed>>>       $contracts Contract data by target uuid, each with a `uuid`.
	 * @param OrObjectService|null                           $objects   The object service, a stub over the cases when null.
	 * @param SynchronizationContractServiceInterface|null   $store     The contract service, a stub over the contracts when null.
	 *
	 * @return CaseJiraIdsMigration
	 */
	private function migration(array $cases, array $contracts, ?OrObjectService $objects = null, ?SynchronizationContractServiceInterface $store = null): CaseJiraIdsMigration {
		$entities = [];
		foreach ($cases as $uuid => $data) {
			$entities[] = $this->entity(uuid: $uuid, data: $data);
		}

		$objects ??= $this->createMock(OrObjectService::class);
		$objects->method('findAll')->willReturnCallback(fn (...$args): array => ['results' => array_slice($entities, (int)($args[0]['offset'] ?? 0), 200)]);
		$objects->method('find')->willReturn($this->entity(uuid: 'sync-uuid', data: []));

		$store ??= $this->createMock(SynchronizationContractServiceInterface::class);
		$store->method('findAllObjects')->willReturnCallback(
			fn (array $filters = []): array => array_map(
				fn (array $data): ObjectEntity => $this->entity(uuid: (string)$data['uuid'], data: $data),
				($contracts[(string)($filters['targetId'] ?? '')] ?? [])
			)
		);

		return new CaseJiraIdsMigration(objects: $objects, contracts: $store, logger: new NullLogger(), jiraIds: new CaseJiraIds());
	}//end migration()

	/**
	 * A Jira case is recognised by its origin or by a Jira key in `externeSleutel`; a GitHub case is not.
	 *
	 * @return void
	 */
	public function testOnlyJiraCasesAreRead(): void {
		$this->assertSame(['key' => 'CON-42', 'url' => 'https://example.atlassian.net/browse/CON-42'], (new CaseJiraIds())->idsOf(case: self::jiraCase()));

		$beforeTheMarker = self::jiraCase();
		unset($beforeTheMarker['originSystem'], $beforeTheMarker['originIdentifier']);
		$this->assertSame('CON-42', (new CaseJiraIds())->idsOf(case: $beforeTheMarker)['key']);

		$github = ['externalReference' => 'github:o/r#5', 'properties' => [['name' => 'externeSleutel', 'value' => 'o/r#5'], ['name' => 'issueUrl', 'value' => 'https://github.com/o/r/issues/5']]];
		$this->assertNull((new CaseJiraIds())->idsOf(case: $github));
		$this->assertNull((new CaseJiraIds())->idsOf(case: ['title' => 'A case of our own']));
	}//end testOnlyJiraCasesAreRead()

	/**
	 * Clearing removes the four Jira values and nothing else.
	 *
	 * @return void
	 */
	public function testClearingRemovesOnlyTheJiraIds(): void {
		$cleared = (new CaseJiraIds())->cleared(case: self::jiraCase());

		$this->assertSame(
			[
				'title'      => 'Synthetic issue',
				'identifier' => 'CON-42',
				'properties' => [['name' => 'trackerStatus', 'value' => 'open']],
			],
			$cleared
		);
	}//end testClearingRemovesOnlyTheJiraIds()

	/**
	 * A contract keeps a key or address it already holds.
	 *
	 * @return void
	 */
	public function testAContractKeepsWhatItHolds(): void {
		$ids = ['key' => 'CON-42', 'url' => 'https://example.atlassian.net/browse/CON-42'];

		$this->assertSame(['originKey' => 'CON-42', 'originUrl' => $ids['url']], (new CaseJiraIds())->contractUpdate(contract: ['originId' => '10082'], ids: $ids));
		$this->assertSame([], (new CaseJiraIds())->contractUpdate(contract: ['originKey' => 'CON-41', 'originUrl' => 'https://x/browse/CON-41'], ids: $ids));
	}//end testAContractKeepsWhatItHolds()

	/**
	 * A dry run saves nothing and counts what an apply would do.
	 *
	 * @return void
	 */
	public function testADryRunOnlyCounts(): void {
		$objects = $this->createMock(OrObjectService::class);
		$objects->expects($this->never())->method('saveObject');
		$store = $this->createMock(SynchronizationContractServiceInterface::class);
		$store->expects($this->never())->method('updateFromArray');

		$counts = $this->migration(
			cases: ['case-1' => self::jiraCase(), 'case-2' => self::jiraCase(), 'case-3' => ['title' => 'Own']],
			contracts: ['case-1' => [['uuid' => 'contract-1', 'synchronizationId' => 'jira-issues', 'originId' => '10082', 'targetId' => 'case-1']]],
			objects: $objects,
			store: $store
		)->run(apply: false);

		$this->assertSame(['scanned' => 3, 'jiraCases' => 2, 'noContract' => 1, 'contractsUpdated' => 1, 'casesCleared' => 1, 'failed' => 0], $counts);
	}//end testADryRunOnlyCounts()

	/**
	 * An apply fills the contract, then saves the case silently without its Jira ids; a case without a contract keeps them.
	 *
	 * @return void
	 */
	public function testAnApplyMovesTheIds(): void {
		$objects = $this->createMock(OrObjectService::class);
		$objects->expects($this->once())->method('saveObject')->willReturnCallback(
			function (...$args): ObjectEntity {
				$this->assertSame((new CaseJiraIds())->cleared(case: self::jiraCase()), $args[0]);
				$this->assertSame('case-1', $args[1]->uuid);
				$this->assertTrue($args[1]->policy->silent);
				return $this->createMock(ObjectEntity::class);
			}
		);
		$store = $this->createMock(SynchronizationContractServiceInterface::class);
		$store->expects($this->once())->method('updateFromArray')
			->with('contract-1', ['originKey' => 'CON-42', 'originUrl' => 'https://example.atlassian.net/browse/CON-42'])
			->willReturn([]);

		$counts = $this->migration(
			cases: ['case-1' => self::jiraCase(), 'case-2' => self::jiraCase()],
			contracts: [
				'case-1' => [['uuid' => 'contract-1', 'synchronizationId' => 'sync-uuid', 'originId' => '10082', 'targetId' => 'case-1']],
				'case-2' => [['uuid' => 'contract-9', 'synchronizationId' => 'github-issues', 'originId' => 'github:o/r#5', 'targetId' => 'case-2']],
			],
			objects: $objects,
			store: $store
		)->run(apply: true);

		$this->assertSame(1, $counts['casesCleared']);
		$this->assertSame(1, $counts['noContract'], 'a contract of another synchronization is not the Jira contract');
	}//end testAnApplyMovesTheIds()

	/**
	 * The combined adopt-external-refs command reads the label, the changed count and the count without a contract from this migration.
	 *
	 * @return void
	 */
	public function testItReportsToTheCombinedCommand(): void {
		$migration = new CaseJiraIdsMigration(objects: $this->createMock(OrObjectService::class), contracts: $this->createMock(SynchronizationContractServiceInterface::class), logger: new NullLogger(), jiraIds: new CaseJiraIds());
		$counts    = ['casesCleared' => 5, 'noContract' => 2, 'failed' => 0];

		$this->assertSame('dossiq case (Jira)', $migration->label());
		$this->assertSame(5, $migration->changed(counts: $counts));
		$this->assertSame(2, $migration->withoutContract(counts: $counts));
		$this->assertSame(0, $migration->changed(counts: []));
	}//end testItReportsToTheCombinedCommand()
}//end class
