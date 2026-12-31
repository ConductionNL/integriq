<?php

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\Publication;

use OCA\Integriq\Service\Publication\EngineObjectReader;
use OCA\Integriq\Service\Publication\PublicationRegimeReadAcross;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Service\ObjectService as ORObjectService;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use RuntimeException;

/**
 * The retired rows are read across once, keyed on their uuid (REQ-WOOM-007).
 */
#[CoversClass(\OCA\Integriq\Service\Publication\PublicationRegimeReadAcross::class)]
#[UsesClass(\OCA\Integriq\Service\Publication\EngineObjectReader::class)]
#[UsesClass(\OCA\Integriq\Service\SystemWrite::class)]
#[UsesClass(\OCA\Integriq\Service\Helper\RegisterSave::class)]
class PublicationRegimeReadAcrossTest extends TestCase {

	/**
	 * The rows per "register/schema".
	 *
	 * @var array<string, list<ObjectEntity>>
	 */
	private array $tables = [];

	/**
	 * The tables whose read throws.
	 *
	 * @var list<string>
	 */
	private array $unreadable = [];

	/**
	 * The integriq rows whose save is refused, by migratedFrom.
	 *
	 * @var list<string>
	 */
	private array $refused = [];

	/**
	 * The rows written, per integriq schema.
	 *
	 * @var array<string, list<array<string,mixed>>>
	 */
	private array $written = [];

	/**
	 * Hold a row.
	 *
	 * @param string              $table "register/schema".
	 * @param string              $uuid  The row's uuid.
	 * @param array<string,mixed> $data  The row.
	 *
	 * @return void
	 */
	private function hold(string $table, string $uuid, array $data): void {
		$entity = new ObjectEntity();
		$entity->setUuid($uuid);
		$entity->setObject($data);
		$this->tables[$table][] = $entity;
	}//end hold()

	/**
	 * The read-across over the held tables; a save lands in the table it targets.
	 *
	 * @return PublicationRegimeReadAcross
	 */
	private function readAcross(): PublicationRegimeReadAcross {
		$objectService = $this->getMockBuilder(className: ORObjectService::class)->disableOriginalConstructor()->getMock();
		$objectService->method('findAll')->willReturnCallback(
			function (array $config = []): array {
				$table = $config['filters']['register'] . '/' . $config['filters']['schema'];
				if (in_array(needle: $table, haystack: $this->unreadable, strict: true) === true) {
					throw new RuntimeException('no such register');
				}

				return ['results' => ($this->tables[$table] ?? [])];
			}
		);
		$objectService->method('saveObject')->willReturnCallback(
			function (array $object, $options = null): ObjectEntity {
				if (in_array(needle: (string)$object['migratedFrom'], haystack: $this->refused, strict: true) === true) {
					throw new RuntimeException('body taken');
				}

				$schema = (string)$options->target->schema;
				$this->written[$schema][] = $object;
				$this->hold(table: 'integriq/' . $schema, uuid: 'new-' . count($this->written[$schema]), data: $object);

				return new ObjectEntity();
			}
		);

		return new PublicationRegimeReadAcross(
			reader: new EngineObjectReader(objectService: $objectService),
			objectService: $objectService,
			logger: new NullLogger()
		);
	}//end readAcross()

	/**
	 * The retired rows, one of each.
	 *
	 * @return void
	 */
	private function holdRetiredRows(): void {
		$this->hold(
			table: 'decidiq/woo-categorie-mapping',
			uuid: 'cat-1',
			data: [
				'objectType' => 'decision',
				'informatiecategorie' => 'https://identifier.overheid.nl/tooi/def/thes/kern/c_1',
				'informatiecategorieLabel' => 'Besluiten',
				'active' => true,
			]
		);
		$this->hold(
			table: 'decidiq/woo-bestuursorgaan',
			uuid: 'body-1',
			data: ['governanceBody' => 'council', 'governingBody' => 'gm0001', 'label' => 'Council', 'active' => false]
		);
		$this->hold(
			table: 'decidiq/regeling-export-package',
			uuid: 'pkg-1',
			data: [
				'regulation' => 'doc-1',
				'versies' => ['v1'],
				'status' => 'delivered',
				'remoteReference' => 'CVDR1',
				'sourceSlug' => 'drop',
				'validationErrors' => '',
			]
		);
	}//end holdRetiredRows()

	/**
	 * The first run writes each retired row in integriq's shape, keyed on its uuid.
	 *
	 * @return void
	 */
	public function testTheFirstRunWritesEveryRow(): void {
		$this->holdRetiredRows();

		$result = $this->readAcross()->run();

		$this->assertSame(expected: ['read' => 3, 'written' => 3, 'present' => 0, 'failed' => 0], actual: $result);
		$this->assertSame(
			expected: [
				'objectSchema' => 'decision',
				'category' => 'https://identifier.overheid.nl/tooi/def/thes/kern/c_1',
				'label' => 'Besluiten',
				'callableBy' => ['decidiq'],
				'isActive' => true,
				'migratedFrom' => 'cat-1',
			],
			actual: $this->written['publication_category_binding'][0]
		);
		$this->assertSame(
			expected: [
				'body' => 'council',
				'identifier' => 'gm0001',
				'label' => 'Council',
				'callableBy' => ['decidiq'],
				'isActive' => false,
				'migratedFrom' => 'body-1',
			],
			actual: $this->written['organisation_identifier_binding'][0]
		);
		$package = $this->written['publication_delivery_package'][0];
		$this->assertSame(expected: 'delivered', actual: $package['status']);
		$this->assertSame(expected: 'CVDR1', actual: $package['remoteReference']);
		$this->assertSame(expected: ['v1'], actual: $package['versions']);
		$this->assertSame(expected: [], actual: $package['validationErrors']);
	}//end testTheFirstRunWritesEveryRow()

	/**
	 * GIVEN the read-across has run once WHEN it runs again THEN no binding or
	 * package is written.
	 *
	 * @spec openspec/changes/publication-regime-mappings-from-decidiq/specs/woo-index-mapping/spec.md#scenario-the-read-across-is-idempotent
	 *
	 * @return void
	 */
	public function testTheReadAcrossIsIdempotent(): void {
		$this->holdRetiredRows();
		$this->readAcross()->run();
		$this->written = [];

		$result = $this->readAcross()->run();

		$this->assertSame(expected: ['read' => 3, 'written' => 0, 'present' => 3, 'failed' => 0], actual: $result);
		$this->assertSame(expected: [], actual: $this->written);
	}//end testTheReadAcrossIsIdempotent()

	/**
	 * An integriq row an administrator edited after the read-across is not overwritten.
	 *
	 * @return void
	 */
	public function testAnEditedRowIsNotOverwritten(): void {
		$this->holdRetiredRows();
		$this->hold(
			table: 'integriq/organisation_identifier_binding',
			uuid: 'mine',
			data: ['body' => 'council', 'identifier' => 'gm0999', 'migratedFrom' => 'body-1']
		);

		$this->readAcross()->run();

		$this->assertArrayNotHasKey(key: 'organisation_identifier_binding', array: $this->written);
	}//end testAnEditedRowIsNotOverwritten()

	/**
	 * Retired package states map onto the package lifecycle, and stored errors are kept.
	 *
	 * @return void
	 */
	public function testPackageStatesMap(): void {
		$states = ['building' => 'draft', 'ready' => 'built', 'delivering' => 'built', 'failed' => 'refused', 'unknown' => 'draft'];
		foreach (array_keys($states) as $index => $state) {
			$this->hold(table: 'decidiq/regeling-export-package', uuid: 'pkg-' . $index, data: ['status' => $state, 'validationErrors' => 'Missing text']);
		}

		$this->readAcross()->run();

		$this->assertSame(expected: array_values($states), actual: array_column($this->written['publication_delivery_package'], 'status'));
		$this->assertSame(expected: 'Missing text', actual: $this->written['publication_delivery_package'][0]['validationErrors'][0]['message']);
	}//end testPackageStatesMap()

	/**
	 * An unreadable source table counts as empty, a refused save as failed,
	 * and a row without a uuid is skipped; the rest still runs.
	 *
	 * @return void
	 */
	public function testFailuresDoNotStopTheRest(): void {
		$this->holdRetiredRows();
		$this->hold(table: 'decidiq/woo-bestuursorgaan', uuid: 'body-2', data: ['governanceBody' => 'council', 'governingBody' => 'gm0002']);
		$this->hold(table: 'decidiq/woo-bestuursorgaan', uuid: '', data: ['governanceBody' => 'board']);
		$this->unreadable = ['decidiq/woo-categorie-mapping'];
		$this->refused = ['body-2'];

		$result = $this->readAcross()->run();

		$this->assertSame(expected: ['read' => 4, 'written' => 2, 'present' => 1, 'failed' => 1], actual: $result);
	}//end testFailuresDoNotStopTheRest()
}//end class
