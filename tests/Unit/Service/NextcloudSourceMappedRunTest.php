<?php

/**
 * A whole synchronization run over a nextcloud-form or nextcloud-table SOURCE:
 * every fetched record goes through MappingService and is written.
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
 *
 * @spec openspec/specs/nextcloud-forms-connector/spec.md#requirement-nextcloud-form-as-a-synchronization-source-req-002
 * @spec openspec/specs/tables-bridge/spec.md#requirement-nextcloud-table-as-a-synchronization-source-req-002
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service;

use OCA\Integriq\Service\CallService;
use OCA\Integriq\Service\Forms\FormsSyncAdapter;
use OCA\Integriq\Service\MappingService;
use OCA\Integriq\Service\ObjectService;
use OCA\Integriq\Service\SynchronizationApprovalGate;
use OCA\Integriq\Service\SynchronizationLogService;
use OCA\Integriq\Service\SynchronizationService;
use OCA\Integriq\Service\Tables\TablesSyncAdapter;
use OCA\Integriq\Tests\Helpers\ObjectServiceMockBuilder;
use OCP\IAppConfig;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;

/**
 * Runs synchronize() over a Forms and a Tables source into a table target.
 */
#[CoversClass(SynchronizationService::class)]
final class NextcloudSourceMappedRunTest extends TestCase {

	/**
	 * Every input MappingService received, in order.
	 *
	 * @var array<int,array<string,mixed>>
	 */
	private array $mapped = [];

	/**
	 * Every mapped object the table target received, in order.
	 *
	 * @var array<int,array<string,mixed>>
	 */
	private array $writes = [];

	/**
	 * The service over the given source adapters and a recording table target.
	 *
	 * @param TablesSyncAdapter     $tables The Tables adapter (source and target).
	 * @param FormsSyncAdapter|null $forms  The Forms adapter.
	 *
	 * @return SynchronizationService The service.
	 */
	private function service(TablesSyncAdapter $tables, ?FormsSyncAdapter $forms = null): SynchronizationService {
		$orObjectService = ObjectServiceMockBuilder::make($this);
		$orObjectService->method('find')->willReturnCallback(
			fn (...$args) => ObjectServiceMockBuilder::objectEntity($this, ['name' => 'source or mapping'], (string)($args['id'] ?? $args[0]))
		);
		$orObjectService->method('saveObject')->willReturnCallback(
			fn (...$args) => ObjectServiceMockBuilder::objectEntity($this, ($args['object'] ?? $args[0]), 'saved')
		);
		$orObjectService->method('findAll')->willReturn(['results' => [], 'total' => 0]);

		$tables->method('writeRow')->willReturnCallback(
			function (...$args): array {
				$this->writes[] = ($args['mappedObject'] ?? $args[3]);
				return ['id' => (string)(100 + count($this->writes))];
			}
		);

		$mapping = $this->createMock(MappingService::class);
		$mapping->method('executeMapping')->willReturnCallback(
			function (...$args): array {
				$input = ($args['input'] ?? $args[1]);
				$this->mapped[] = $input;
				return ['mappedFrom' => $input['id']];
			}
		);

		// The real run log, so the run's tally has every counter.
		$logOrService = ObjectServiceMockBuilder::make($this);
		$logOrService->method('saveObject')->willReturnCallback(fn ($object, ...$rest) => ObjectServiceMockBuilder::objectEntity($this, $object, 'run-log'));
		$logService = new SynchronizationLogService($logOrService, $this->createMock(\OCP\IUserSession::class), $this->createMock(\OCP\ISession::class));

		$callService = $this->createMock(CallService::class);
		$callService->method('applyConfigDot')->willReturnArgument(0);

		return new SynchronizationService(
			$callService,
			$mapping,
			$this->createMock(ContainerInterface::class),
			$orObjectService,
			$this->createMock(ObjectService::class),
			$this->createMock(LoggerInterface::class),
			$logService,
			$this->createMock(IAppConfig::class),
			$this->createMock(SynchronizationApprovalGate::class),
			$tables,
			$forms
		);

	}//end service()

	/**
	 * A synchronization from the given source into a table, through mapping m-1.
	 *
	 * @param array<string,mixed> $source The source keys.
	 *
	 * @return array<string,mixed> The synchronization.
	 */
	private function synchronization(array $source): array {
		return array_merge(
			[
				'id' => 'sync-src',
				'sourceTargetMapping' => 'm-1',
				'targetType' => 'nextcloud-table',
				'targetId' => 'tables-target',
				'targetConfig' => ['tableId' => 7],
			],
			$source
		);

	}//end synchronization()

	/**
	 * Thirty submissions, each with its answers, all go through the mapping and
	 * are written, exactly as api-sourced objects are.
	 *
	 * @spec openspec/specs/nextcloud-forms-connector/spec.md#scenario-submissions-are-read-and-mapped-as-sync-input
	 *
	 * @return void
	 */
	public function testEverySubmissionIsMappedAndWritten(): void {
		$submissions = [];
		for ($index = 1; $index <= 30; $index++) {
			$submissions[] = ['id' => (string)$index, 'formId' => 4, 'answers' => [['questionId' => 1, 'text' => 'answer ' . $index]]];
		}

		$forms = $this->createMock(FormsSyncAdapter::class);
		$forms->expects($this->once())->method('assertEnabled');
		$forms->expects($this->once())->method('fetchAllSubmissions')
			->with($this->anything(), 4)
			->willReturn($submissions);

		$this->service($this->createMock(TablesSyncAdapter::class), $forms)->synchronize(
			synchronization: $this->synchronization(['sourceType' => 'nextcloud-form', 'sourceId' => 'forms-source', 'sourceConfig' => ['formId' => 4]])
		);

		$this->assertSame($submissions, $this->mapped, 'every submission, with its answers, is the mapping input');
		$this->assertSame(
			array_map(static fn (array $submission): array => ['mappedFrom' => $submission['id']], $submissions),
			$this->writes,
			'every mapped submission is written'
		);

	}//end testEverySubmissionIsMappedAndWritten()

	/**
	 * Fifty rows of a table source all go through the mapping and are written.
	 *
	 * @spec openspec/specs/tables-bridge/spec.md#scenario-rows-are-read-and-mapped-as-sync-input
	 *
	 * @return void
	 */
	public function testEveryRowIsMappedAndWritten(): void {
		$rows = [];
		for ($index = 1; $index <= 50; $index++) {
			$rows[] = ['id' => (string)$index, '7' => 'name ' . $index, '8' => $index];
		}

		$tables = $this->createMock(TablesSyncAdapter::class);
		$tables->expects($this->once())->method('fetchAllRows')
			->with($this->anything(), 3, null)
			->willReturn($rows);

		$this->service($tables)->synchronize(
			synchronization: $this->synchronization(['sourceType' => 'nextcloud-table', 'sourceId' => 'tables-source', 'sourceConfig' => ['tableId' => 3]])
		);

		$this->assertSame($rows, $this->mapped, 'every row is the mapping input');
		$this->assertCount(50, $this->writes, 'every mapped row is written');
		$this->assertSame(['mappedFrom' => '50'], $this->writes[49]);

	}//end testEveryRowIsMappedAndWritten()
}//end class
