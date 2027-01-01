<?php

/**
 * Unit tests for RecordProvenanceService: where a record was synchronized from.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2
 *
 * @spec openspec/specs/synced-from-tab/spec.md
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service;

use OCA\Integriq\Service\RecordProvenanceService;
use OCA\Integriq\Tests\Helpers\ObjectServiceMockBuilder;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Service\ObjectService as OrObjectService;
use OCP\IGroupManager;
use OCP\IL10N;
use OCP\IUser;
use OCP\IUserSession;
use PHPUnit\Framework\TestCase;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindOptions;

/**
 * The contract that targets a record, its synchronization and source, and its newest log entries.
 *
 * @spec openspec/specs/synced-from-tab/spec.md#requirement-a-record-says-where-it-was-synchronized-from
 */
final class RecordProvenanceServiceTest extends TestCase {

	/**
	 * Objects per schema.
	 *
	 * @var array<string, array<int, ObjectEntity>>
	 */
	private array $store = [];

	/**
	 * Whether the object service's find() fails.
	 *
	 * @var boolean
	 */
	private bool $findThrows = false;

	/**
	 * Build the service over the fake store.
	 *
	 * @return RecordProvenanceService
	 */
	private function makeService(?bool $admin = null): RecordProvenanceService {
		$objects = $this->createMock(OrObjectService::class);
		$objects->method('find')->willReturnCallback(
			function (string|int $id, ?ObjectFindOptions $options = null): ?ObjectEntity {
				$register = $options?->register;
				$schema = $options?->schema;
				if ($this->findThrows === true) {
					throw new \RuntimeException('OpenRegister refused the read');
				}

				foreach (($this->store[$schema] ?? []) as $entity) {
					if ($entity->getUuid() === $id) {
						return $entity;
					}
				}

				return null;
			}
		);
		$objects->method('findAll')->willReturnCallback(
			function (array $config): array {
				$filters = $config['filters'];
				$rows = [];
				foreach (($this->store[$filters['schema']] ?? []) as $entity) {
					$body = $entity->getObject();
					$match = true;
					foreach ($filters as $key => $value) {
						if (in_array($key, ['register', 'schema'], true) === false && ($body[$key] ?? null) !== $value) {
							$match = false;
						}
					}

					if ($match === true) {
						$rows[] = $entity;
					}
				}

				return array_slice($rows, 0, (int)($config['limit'] ?? 1000));
			}
		);

		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnCallback(fn (string $text, array $params = []): string => vsprintf($text, $params));

		if ($admin === null) {
			return new RecordProvenanceService($objects, $l10n);
		}

		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('caller');
		$session = $this->createMock(IUserSession::class);
		$session->method('getUser')->willReturn($user);
		$groups = $this->createMock(IGroupManager::class);
		$groups->method('isAdmin')->with('caller')->willReturn($admin);

		return new RecordProvenanceService($objects, $l10n, $session, $groups);
	}//end makeService()

	/**
	 * A record reader sees when each log entry ran and its result; only an admin also sees the
	 * message, which can carry upstream error text (#2847). Without a session nobody does.
	 *
	 * @return void
	 */
	public function testOnlyAnAdminSeesTheLogMessage(): void {
		$this->store['source'] = [ObjectServiceMockBuilder::objectEntity($this, ['name' => 'BRP'], 'src-1')];
		$this->store['synchronization'] = [ObjectServiceMockBuilder::objectEntity($this, ['name' => 'Personen', 'sourceId' => 'src-1'], 'sync-1')];
		$this->store['synchronization_contract'] = [ObjectServiceMockBuilder::objectEntity($this, ['targetId' => 'person-7', 'synchronization' => 'sync-1'], 'contract-7')];
		$this->store['synchronization_contract_log'] = [
			ObjectServiceMockBuilder::objectEntity($this, ['synchronizationContractId' => 'contract-7', 'targetResult' => 'error', 'created' => '2026-12-08T10:00:00+00:00', 'message' => 'GET https://brp.internal/x failed: 500 <html>'], 'log-1'),
		];

		$reader = $this->makeService(admin: false)->provenance(recordId: 'person-7')['recent'][0];
		$this->assertSame(['id' => 'log-1', 'created' => '2026-12-08T10:00:00+00:00', 'result' => 'error'], $reader);

		$this->assertArrayNotHasKey('message', $this->makeService()->provenance(recordId: 'person-7')['recent'][0]);

		$admin = $this->makeService(admin: true)->provenance(recordId: 'person-7')['recent'][0];
		$this->assertSame('GET https://brp.internal/x failed: 500 <html>', $admin['message']);
	}//end testOnlyAnAdminSeesTheLogMessage()

	/**
	 * A case written by a synchronization names its source, origin id and five newest log entries.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/synced-from-tab/spec.md#scenario-a-case-synchronized-from-the-case-system
	 */
	public function testASynchronizedRecordNamesItsSource(): void {
		$this->store['source'] = [ObjectServiceMockBuilder::objectEntity($this, ['name' => 'Zaaksysteem Centric (StUF-ZKN)'], 'src-1')];
		$this->store['synchronization'] = [ObjectServiceMockBuilder::objectEntity($this, ['name' => 'Zaken naar register', 'sourceId' => 'src-1'], 'sync-1')];
		$this->store['synchronization_contract'] = [
			ObjectServiceMockBuilder::objectEntity($this, ['targetId' => 'case-82', 'originId' => 'ZAAK-2026-0082', 'synchronization' => 'sync-1', 'targetLastSynced' => '2026-10-23T10:30:00+02:00'], 'contract-1'),
		];
		$logs = [];
		for ($i = 0; $i < 14; $i++) {
			$logs[] = ObjectServiceMockBuilder::objectEntity($this, ['synchronizationId' => 'sync-1', 'synchronizationContractId' => 'contract-1', 'targetResult' => 'updated', 'created' => '2026-10-' . sprintf('%02d', 23 - $i) . 'T10:30:00+02:00'], 'log-' . $i);
		}

		$this->store['synchronization_contract_log'] = $logs;

		$answer = $this->makeService()->provenance(recordId: 'case-82');

		$this->assertTrue($answer['synced']);
		$this->assertSame('Zaaksysteem Centric (StUF-ZKN), via Integriq', $answer['source']);
		$this->assertSame('ZAAK-2026-0082', $answer['sourceRecord']);
		$this->assertSame('2026-10-23T10:30:00+02:00', $answer['lastSynced']);
		$this->assertSame(['id' => 'sync-1', 'name' => 'Zaken naar register'], $answer['synchronization']);
		$this->assertCount(5, $answer['recent']);
		$this->assertSame('updated', $answer['recent'][0]['result']);
		$this->assertSame(14, $answer['logTotal']);
		$this->assertSame('5 of 14 · full log in Integriq', $answer['logSummary']);
	}//end testASynchronizedRecordNamesItsSource()

	/**
	 * A contract log written the way synchronizeContract() opens it (openContractLog(): the
	 * contract's serialised id under synchronizationContractId) shows up in recent.
	 *
	 * @return void
	 */
	public function testAContractLogWrittenByTheEngineIsRecent(): void {
		$this->store['source'] = [ObjectServiceMockBuilder::objectEntity($this, ['name' => 'BRP'], 'src-1')];
		$this->store['synchronization'] = [ObjectServiceMockBuilder::objectEntity($this, ['name' => 'Personen', 'sourceId' => 'src-1'], 'sync-1')];
		$contract = ObjectServiceMockBuilder::objectEntity($this, ['targetId' => 'person-7', 'originId' => '999990019', 'synchronizationId' => 'sync-1'], 'contract-7');
		$this->store['synchronization_contract'] = [$contract];

		// SynchronizationService::openContractLog() writes these keys. Its contract array is the entity's
		// jsonSerialize(), where OpenRegister's ObjectEntity sets `id` to the uuid (the test stub does not).
		$serialisedContract = ['id' => $contract->getUuid()] + $contract->getObject();
		$this->store['synchronization_contract_log'] = [
			ObjectServiceMockBuilder::objectEntity(
				$this,
				[
					'synchronizationId' => 'sync-1',
					'synchronizationContractId' => $serialisedContract['id'],
					'source' => ['bsn' => '999990019'],
					'test' => false,
					'force' => false,
					'targetResult' => 'created',
					'created' => '2026-10-23T10:30:00+02:00',
				],
				'log-7'
			),
		];

		$answer = $this->makeService()->provenance(recordId: 'person-7');

		$this->assertSame(['id' => 'sync-1', 'name' => 'Personen'], $answer['synchronization']);
		$this->assertCount(1, $answer['recent']);
		$this->assertSame('log-7', $answer['recent'][0]['id']);
		$this->assertSame('created', $answer['recent'][0]['result']);
		$this->assertSame(1, $answer['logTotal']);
	}//end testAContractLogWrittenByTheEngineIsRecent()

	/**
	 * A record no contract targets says so.
	 *
	 * @return void
	 */
	public function testARecordNoSynchronizationWroteIsNotSynced(): void {
		$this->assertSame(['synced' => false, 'none' => true], $this->makeService()->provenance(recordId: 'case-1'));
	}//end testARecordNoSynchronizationWroteIsNotSynced()

	/**
	 * A contract without a synchronization, or one whose synchronization cannot
	 * be read, still answers: synced, from an unknown source.
	 *
	 * @return void
	 */
	public function testAnUnreadableSynchronizationLeavesTheSourceUnknown(): void {
		$this->store['synchronization_contract'] = [ObjectServiceMockBuilder::objectEntity($this, ['targetId' => 'person-7'], 'contract-7')];

		$answer = $this->makeService()->provenance(recordId: 'person-7');
		$this->assertTrue($answer['synced']);
		$this->assertSame('Unknown source', $answer['sourceName']);
		$this->assertSame(['id' => null, 'name' => null], $answer['synchronization']);

		$this->store['synchronization_contract'] = [ObjectServiceMockBuilder::objectEntity($this, ['targetId' => 'person-7', 'synchronization' => 'sync-1'], 'contract-7')];
		$this->findThrows = true;

		$answer = $this->makeService()->provenance(recordId: 'person-7');
		$this->assertSame('Unknown source', $answer['sourceName']);
		$this->assertSame(['id' => null, 'name' => null], $answer['synchronization']);
	}//end testAnUnreadableSynchronizationLeavesTheSourceUnknown()
}//end class
