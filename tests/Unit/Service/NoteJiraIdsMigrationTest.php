<?php

/**
 * Unit tests for NoteJiraIdsMigration: existing synced notes hand their Jira comment ids to contracts.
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

use OCA\Integriq\Service\NoteJiraIdLinks;
use OCA\Integriq\Service\NoteJiraIdsMigration;
use OCA\Integriq\Service\SynchronizationContractServiceInterface;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Kernel\Contracts\Notes\NoteReaderInterface;
use OCA\OpenRegister\Service\ObjectService as OrObjectService;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use RuntimeException;

/**
 * A dry run only counts; an apply creates the missing contracts once; a contract without a target gets the note.
 *
 * @spec openspec/changes/jira-ids-on-contracts/specs/jira-tempo-sync/spec.md#requirement-existing-synced-notes-hand-their-jira-comment-ids-to-contracts
 */
final class NoteJiraIdsMigrationTest extends TestCase {

	/**
	 * Contracts the stub store holds, each with `uuid`, `synchronizationId`, `originId` and `targetId`.
	 *
	 * @var list<array<string, mixed>>
	 */
	private array $stored = [];

	/**
	 * Contracts created through the store.
	 *
	 * @var list<array<string, mixed>>
	 */
	private array $created = [];

	/**
	 * Updates made through the store, as [uuid, data].
	 *
	 * @var list<array{0: string, 1: array<string, mixed>}>
	 */
	private array $updated = [];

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
	 * A note synced from a Jira comment.
	 *
	 * @param integer $id        The note id.
	 * @param string  $commentId The Jira comment id.
	 *
	 * @return array<string, mixed>
	 */
	private static function jiraNote(int $id, string $commentId): array {
		return [
			'id'         => $id,
			'message'    => 'Synthetic comment',
			'sourceLink' => [
				'system'     => 'jira',
				'externalId' => $commentId,
				'version'    => '2026-12-01T10:00:00.000+0000',
				'metadata'   => ['originalAuthorId' => 'acc-1'],
			],
		];
	}//end jiraNote()

	/**
	 * The migration over cases (uuid => notes) with the stub contract store.
	 *
	 * @param array<string, list<array<string, mixed>>> $cases     Notes by case uuid.
	 * @param boolean                                   $failWrite Whether a create throws.
	 *
	 * @return NoteJiraIdsMigration
	 */
	private function migration(array $cases, bool $failWrite = false): NoteJiraIdsMigration {
		$objects = $this->createMock(OrObjectService::class);
		$entities = [];
		foreach (array_keys($cases) as $uuid) {
			$entities[] = $this->entity(uuid: $uuid, data: ['title' => 'Case ' . $uuid]);
		}

		$objects->method('findAll')->willReturn(['results' => $entities]);
		$objects->method('find')->willReturn(null);

		$notes = $this->createMock(NoteReaderInterface::class);
		$notes->method('getNotesForObject')->willReturnCallback(static fn (string $objectUuid): array => ($cases[$objectUuid] ?? []));

		$store = $this->createMock(SynchronizationContractServiceInterface::class);
		$store->method('findAllObjects')->willReturnCallback(
			function (array $filters): array {
				$matches = [];
				foreach ($this->stored as $contract) {
					$hit = true;
					foreach ($filters as $key => $value) {
						$hit = ($hit === true && (string) ($contract[$key] ?? '') === (string) $value);
					}

					if ($hit === true) {
						$data = $contract;
						unset($data['uuid']);
						$matches[] = $this->entity(uuid: (string) $contract['uuid'], data: $data);
					}
				}

				return $matches;
			}
		);
		$store->method('createFromArray')->willReturnCallback(
			function (array $object) use ($failWrite): array {
				if ($failWrite === true) {
					throw new RuntimeException('store down');
				}

				$this->created[] = $object;
				$this->stored[]  = array_merge($object, ['uuid' => 'new-' . count($this->created)]);
				return $object;
			}
		);
		$store->method('updateFromArray')->willReturnCallback(
			function (string|int $id, array $object): array {
				$this->updated[] = [(string) $id, $object];
				return $object;
			}
		);

		return new NoteJiraIdsMigration(
			objects: $objects,
			contracts: $store,
			notes: $notes,
			links: new NoteJiraIdLinks(),
			logger: new NullLogger()
		);
	}//end migration()

	/**
	 * The case-c1 jira-issues contract, and a jira-comments contract for comment 10041.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		$this->stored  = [
			['uuid' => 'k1', 'synchronizationId' => 'jira-issues', 'originId' => '10000', 'targetId' => 'c1'],
			['uuid' => 'k2', 'synchronizationId' => 'jira-comments', 'originId' => '10041', 'targetId' => '7'],
		];
		$this->created = [];
		$this->updated = [];
	}//end setUp()

	/**
	 * Scenario: A dry run changes nothing.
	 *
	 * @return void
	 */
	public function testADryRunOnlyCounts(): void {
		$counts = $this->migration(
			cases: [
				'c1' => [
					self::jiraNote(id: 7, commentId: '10041'),
					self::jiraNote(id: 8, commentId: '10042'),
					['id' => 9, 'message' => 'Written in dossiq'],
				],
			]
		)->run(apply: false);

		self::assertSame(3, $counts['scanned']);
		self::assertSame(2, $counts['jiraNotes']);
		self::assertSame(1, $counts['contractsCreated']);
		self::assertSame(0, $counts['failed']);
		self::assertSame([], $this->created);
		self::assertSame([], $this->updated);
	}//end testADryRunOnlyCounts()

	/**
	 * Scenario: An apply links the notes, and a second run creates none.
	 *
	 * @return void
	 */
	public function testAnApplyLinksTheNotesOnce(): void {
		$migration = $this->migration(cases: ['c1' => [self::jiraNote(id: 8, commentId: '10042')]]);
		$migration->run(apply: true);

		self::assertCount(1, $this->created);
		self::assertSame('jira-comments', $this->created[0]['synchronizationId']);
		self::assertSame('10042', $this->created[0]['originId']);
		self::assertSame('8', $this->created[0]['targetId']);
		self::assertSame('acc-1', $this->created[0]['originKey']);
		self::assertSame(md5(serialize('2026-12-01T10:00:00.000+0000')), $this->created[0]['originHash']);

		$again = $migration->run(apply: true);
		self::assertSame(0, $again['contractsCreated']);
		self::assertCount(1, $this->created);
	}//end testAnApplyLinksTheNotesOnce()

	/**
	 * A contract that holds the comment id but no target gets the note as its target.
	 *
	 * @return void
	 */
	public function testAContractWithoutATargetGetsTheNote(): void {
		$this->stored[] = ['uuid' => 'k3', 'synchronizationId' => 'jira-comments', 'originId' => '10043', 'targetId' => ''];
		$counts = $this->migration(cases: ['c1' => [self::jiraNote(id: 11, commentId: '10043')]])->run(apply: true);

		self::assertSame(1, $counts['targetsFilled']);
		self::assertSame(0, $counts['contractsCreated']);
		self::assertSame([['k3', ['targetId' => '11']]], $this->updated);
	}//end testAContractWithoutATargetGetsTheNote()

	/**
	 * A case no jira-issues contract targets is not read.
	 *
	 * @return void
	 */
	public function testACaseWithoutAJiraContractIsSkipped(): void {
		$counts = $this->migration(cases: ['c2' => [self::jiraNote(id: 12, commentId: '10050')]])->run(apply: true);

		self::assertSame(0, $counts['cases']);
		self::assertSame(0, $counts['scanned']);
		self::assertSame([], $this->created);
	}//end testACaseWithoutAJiraContractIsSkipped()

	/**
	 * A note whose contract cannot be written is counted as failed, and the run goes on.
	 *
	 * @return void
	 */
	public function testAFailedWriteIsCounted(): void {
		$counts = $this->migration(
			cases: ['c1' => [self::jiraNote(id: 8, commentId: '10042'), self::jiraNote(id: 13, commentId: '10044')]],
			failWrite: true
		)->run(apply: true);

		self::assertSame(2, $counts['failed']);
		self::assertSame(2, $counts['jiraNotes']);
		self::assertSame(0, $counts['contractsCreated']);
	}//end testAFailedWriteIsCounted()
}//end class
