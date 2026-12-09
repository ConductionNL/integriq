<?php

/**
 * ActivityOverview: a row whose last verzoek is older than the scan window still shows it (#2848).
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @spec openspec/changes/archive/2026-11-12-dso-activity-overview/specs/dso-omgevingsloket/spec.md#requirement-administrators-read-the-activities-with-when-each-last-arrived-req-dso-014
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\Portal;

use OCA\Integriq\Service\Portal\ActivityMappingTableInterface;
use OCA\Integriq\Service\Portal\ActivityOverview;
use OCA\Integriq\Service\Portal\UnmappedActivitiesInterface;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Service\ObjectService as ORObjectService;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * The last arrival per mapping row, beyond the newest SCAN_LIMIT verzoeken.
 */
final class ActivityOverviewOlderArrivalTest extends TestCase {

	/**
	 * The stored verzoeken, newest first.
	 *
	 * @var array<int, ObjectEntity>
	 */
	private array $verzoeken = [];

	/**
	 * Whether the per-row query throws.
	 *
	 * @var bool
	 */
	private bool $rowQueryFails = false;

	/**
	 * The per-row queries made, by row id.
	 *
	 * @var array<int, string>
	 */
	private array $rowQueries = [];

	/**
	 * SCAN_LIMIT verzoeken for row `recent`, then older ones for row `old`.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		for ($i = 0; $i < ActivityOverview::SCAN_LIMIT; $i++) {
			$this->verzoeken[] = $this->verzoek(receivedAt: sprintf('2026-12-01T%02d:%02d:00+00:00', intdiv($i, 60) % 24, $i % 60), rowId: 'recent');
		}

		$this->verzoeken[] = $this->verzoek(receivedAt: '2026-06-02T09:00:00+00:00', rowId: 'old');
		$this->verzoeken[] = $this->verzoek(receivedAt: '2026-05-01T09:00:00+00:00', rowId: 'old');
	}

	/**
	 * A row whose verzoeken are all older than the window gets its newest arrival, not null;
	 * a row nothing ever matched stays null; a row inside the window costs no extra query.
	 *
	 * @return void
	 */
	public function testARowOlderThanTheWindowShowsItsLastArrival(): void {
		$rows = $this->overview()->rows()['results'];
		$byId = array_column($rows, 'lastReceivedAt', 'id');

		$this->assertSame('2026-06-02T09:00:00+00:00', $byId['old']);
		$this->assertNull($byId['never']);
		$this->assertNotNull($byId['recent']);
		$this->assertSame(['old', 'never'], $this->rowQueries);
	}

	/**
	 * When the per-row query fails, the row shows no arrival rather than failing the overview.
	 *
	 * @return void
	 */
	public function testAFailedRowQueryShowsNoArrival(): void {
		$this->rowQueryFails = true;

		$byId = array_column($this->overview()->rows()['results'], 'lastReceivedAt', 'id');

		$this->assertNull($byId['old']);
	}

	/**
	 * One verzoek mapped to one row.
	 *
	 * @param string $receivedAt When it arrived.
	 * @param string $rowId      The mapping row it matched.
	 *
	 * @return ObjectEntity
	 */
	private function verzoek(string $receivedAt, string $rowId): ObjectEntity {
		$entity = new ObjectEntity();
		$entity->setObject(['receivedAt' => $receivedAt, 'mappedActivities' => [['mappingRow' => $rowId, 'mapped' => true]]]);
		return $entity;
	}

	/**
	 * The overview over a store that honours the limit, the sort and the `contains` filter.
	 *
	 * @return ActivityOverview
	 */
	private function overview(): ActivityOverview {
		$objectService = $this->getMockBuilder(ORObjectService::class)->disableOriginalConstructor()->getMock();
		$objectService->method('findAll')->willReturnCallback(
			function (array $config = [], bool $_rbac = true): array {
				$this->assertFalse($_rbac);
				$this->assertSame(['receivedAt' => 'DESC'], $config['sort']);
				$found = $this->verzoeken;
				$contains = ($config['filters']['mappedActivities']['contains'] ?? null);
				if ($contains !== null) {
					$this->rowQueries[] = $contains['mappingRow'];
					if ($this->rowQueryFails === true) {
						throw new RuntimeException('no contains support');
					}

					$found = array_values(array_filter(
						$found,
						static fn (ObjectEntity $verzoek): bool => in_array($contains, $verzoek->getObject()['mappedActivities'], true)
					));
				}

				return ['results' => array_slice($found, 0, $config['limit'])];
			}
		);

		$table = $this->createMock(ActivityMappingTableInterface::class);
		$table->method('allRows')->willReturn([['id' => 'recent'], ['id' => 'old'], ['id' => 'never']]);
		$unmapped = $this->createMock(UnmappedActivitiesInterface::class);
		$unmapped->method('list')->willReturn(['activities' => []]);

		return new ActivityOverview(objectService: $objectService, table: $table, unmapped: $unmapped);
	}
}
