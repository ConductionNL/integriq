<?php

/**
 * Paging by body token and by Link header, the overlapping and backfilling cursor, and retryOriginIds,
 * run through SynchronizationService::getAllObjectsFromApi() against synthetic pages.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @spec openspec/changes/source-sync-generics/specs/source-management/spec.md#requirement-synchronizations-page-by-body-token-and-by-link-header-req-src-page
 * @spec openspec/changes/source-sync-generics/specs/source-management/spec.md#requirement-the-incremental-cursor-overlaps-and-backfills-req-src-cursor
 * @spec openspec/changes/source-sync-generics/specs/flow-sync-steps/spec.md#requirement-a-contract-records-the-last-error-and-a-field-merge-base-req-fss-005
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service;

use OCA\Integriq\Service\CallService;
use OCA\Integriq\Service\ObjectService;
use OCA\Integriq\Service\SynchronizationContractService;
use OCA\Integriq\Service\SynchronizationLogService;
use OCA\Integriq\Service\SynchronizationService;
use OCA\Integriq\Tests\Helpers\ObjectServiceMockBuilder;
use OCA\Integriq\Tests\Support\OpenRegisterMappingEngine;
use OCA\OpenRegister\Service\FileService as OrFileService;
use OCA\OpenRegister\Service\ObjectService as ORObjectService;
use OCP\IAppConfig;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;

#[CoversClass(\OCA\Integriq\Service\SynchronizationService::class)]
#[CoversClass(\OCA\Integriq\Service\Synchronization\PageNavigation::class)]
#[CoversClass(\OCA\Integriq\Service\Synchronization\IncrementalCursor::class)]
class SynchronizationSourceGenericsTest extends TestCase {

	private const LOCATION = 'https://api.example.org/4';

	/**
	 * @var SynchronizationService&MockObject
	 */
	private $service;

	/**
	 * @var ORObjectService&MockObject
	 */
	private $orObjectService;

	/**
	 * @var CallService&MockObject
	 */
	private $callService;

	/**
	 * Every call: endpoint and config.
	 *
	 * @var list<array{endpoint: string, config: array}>
	 */
	private array $calls = [];

	/**
	 * The pages the source answers, in order: body and headers.
	 *
	 * @var list<array{body: array, headers?: array}>
	 */
	private array $pages = [];

	/**
	 * The findAll configs the engine asked OpenRegister.
	 *
	 * @var list<array>
	 */
	private array $finds = [];

	/**
	 * The contracts findAll answers.
	 *
	 * @var list<array>
	 */
	private array $contracts = [];

	/**
	 * Set up a service whose calls answer the synthetic pages.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();

		$this->orObjectService = ObjectServiceMockBuilder::make($this);
		$this->orObjectService->method('find')->willReturn(
			ObjectServiceMockBuilder::objectEntity($this, ['location' => self::LOCATION, 'enabled' => true], 'source-1')
		);
		$this->orObjectService->method('findAll')->willReturnCallback(
			function (array $config = []): array {
				$this->finds[] = $config;
				return ['results' => $this->contracts, 'total' => count($this->contracts)];
			}
		);

		$this->callService = $this->createMock(CallService::class);
		$this->callService->method('applyConfigDot')->willReturnArgument(0);
		$this->callService->method('call')->willReturnCallback(
			function ($source, $endpoint, $method, $config) {
				$this->calls[] = ['endpoint' => $endpoint, 'config' => $config];
				$page = (array_shift($this->pages) ?? ['body' => ['items' => []]]);

				return ObjectServiceMockBuilder::objectEntity(
					$this,
					[
						'response' => [
							'statusCode' => 200,
							'body' => json_encode($page['body']),
							'encoding' => 'UTF-8',
							'headers' => ($page['headers'] ?? []),
						],
					],
					'call-' . count($this->calls)
				);
			}
		);

		$mappingService = OpenRegisterMappingEngine::mappingService(
			$this,
			$this->createMock(CallService::class),
			$this->createMock(OrFileService::class),
			$this->createMock(ObjectService::class),
			$this->createMock(ORObjectService::class),
			$this->createMock(SynchronizationContractService::class)
		);
		$appConfig = $this->createMock(IAppConfig::class);
		$appConfig->method('hasKey')->willReturn(false);
		$logService = new SynchronizationLogService(
			ObjectServiceMockBuilder::make($this),
			$this->createMock(\OCP\IUserSession::class),
			$this->createMock(\OCP\ISession::class)
		);

		$this->service = $this->getMockBuilder(SynchronizationService::class)
			->setConstructorArgs(
				[
					$this->callService,
					$mappingService,
					$this->createMock(ContainerInterface::class),
					$this->orObjectService,
					$this->createMock(ObjectService::class),
					$this->createMock(LoggerInterface::class),
					$logService,
					$appConfig,
					$this->createMock(\OCA\Integriq\Service\SynchronizationApprovalGate::class),
				]
			)
			->onlyMethods(['updateTarget'])
			->getMock();
	}//end setUp()

	/**
	 * Read the synchronization and answer the objects and the fetch info.
	 *
	 * @param array $sourceConfig The sourceConfig.
	 * @param array $extra        Extra synchronization keys.
	 *
	 * @return array{0: array, 1: array}
	 */
	private function read(array $sourceConfig, array $extra = []): array {
		$synchronization = array_merge(
			[
				'id' => 'sync-1',
				'uuid' => 'sync-1',
				'sourceId' => 'source-1',
				'sourceConfig' => array_merge(['resultsPosition' => 'items', 'endpoint' => '/search'], $sourceConfig),
			],
			$extra
		);

		$fetchInfo = null;
		$objects = $this->service->getAllObjectsFromApi(synchronization: $synchronization, isTest: false, data: null, fetchInfo: $fetchInfo);

		return [$objects, (array)$fetchInfo];
	}//end read()

	/**
	 * Three pages, the last with isLast: three calls, each after the first carrying the token, and a complete read.
	 *
	 * @return void
	 */
	public function testBodyTokenPagingStopsOnIsLast(): void {
		$this->pages = [
			['body' => ['items' => [['id' => 1]], 'nextPageToken' => 't-2', 'isLast' => false]],
			['body' => ['items' => [['id' => 2]], 'nextPageToken' => 't-3', 'isLast' => false]],
			['body' => ['items' => [['id' => 3]], 'nextPageToken' => 't-4', 'isLast' => true]],
		];

		[$objects, $info] = $this->read(sourceConfig: ['paginationMode' => 'bodyToken', 'query' => ['jql' => 'project = X']]);

		$this->assertCount(3, $this->calls);
		$this->assertArrayNotHasKey('nextPageToken', ($this->calls[0]['config']['query'] ?? []));
		$this->assertSame(['jql' => 'project = X', 'nextPageToken' => 't-2'], $this->calls[1]['config']['query']);
		$this->assertSame('t-3', $this->calls[2]['config']['query']['nextPageToken']);
		$this->assertSame(['/search', '/search', '/search'], array_column($this->calls, 'endpoint'));
		$this->assertArrayNotHasKey('pagination', $this->calls[1]['config']);
		$this->assertCount(3, $objects);
		$this->assertTrue($info['complete']);
		$this->assertSame([1, 2, 3], array_column($info['pageLog'], 'page'));
		$this->assertSame([1, 1, 1], array_column($info['pageLog'], 'objects'));
	}//end testBodyTokenPagingStopsOnIsLast()

	/**
	 * Configured paths: a token at a nested path sent under its own name; a missing token ends the read.
	 *
	 * @return void
	 */
	public function testBodyTokenPathsAndAMissingTokenEndTheRead(): void {
		$this->pages = [
			['body' => ['items' => [['id' => 1]], 'meta' => ['cursor' => 'c-2']]],
			['body' => ['items' => [['id' => 2]], 'meta' => []]],
		];

		[, $info] = $this->read(sourceConfig: ['paginationMode' => 'bodyToken', 'pageTokenPath' => 'meta.cursor', 'pageTokenParam' => 'after']);

		$this->assertCount(2, $this->calls);
		$this->assertSame('c-2', $this->calls[1]['config']['query']['after']);
		$this->assertTrue($info['complete']);
	}//end testBodyTokenPathsAndAMissingTokenEndTheRead()

	/**
	 * The page cap ends a token read that still has a next page as incomplete.
	 *
	 * @return void
	 */
	public function testThePageCapMakesTheReadIncomplete(): void {
		$this->pages = [
			['body' => ['items' => [['id' => 1]], 'nextPageToken' => 't-2']],
			['body' => ['items' => [['id' => 2]], 'nextPageToken' => 't-3']],
			['body' => ['items' => [['id' => 3]], 'nextPageToken' => 't-4']],
		];

		[$objects, $info] = $this->read(sourceConfig: ['paginationMode' => 'bodyToken', 'maxPages' => 2]);

		$this->assertCount(2, $this->calls);
		$this->assertCount(2, $objects);
		$this->assertFalse($info['complete']);
		$this->assertSame('max_pages_reached', $info['failureReason']);
	}//end testThePageCapMakesTheReadIncomplete()

	/**
	 * Link-header paging follows rel="next" relative to the location, without repeating its version path.
	 *
	 * @return void
	 */
	public function testLinkHeaderPagingFollowsNext(): void {
		$this->pages = [
			['body' => ['items' => [['id' => 1]]], 'headers' => ['Link' => ['<https://api.example.org/4/search?page=2&per_page=1>; rel="next", <https://api.example.org/4/search?page=3&per_page=1>; rel="last"']]],
			['body' => ['items' => [['id' => 2]]], 'headers' => ['link' => '</4/search?page=3&per_page=1>; rel="next"']],
			['body' => ['items' => [['id' => 3]]], 'headers' => ['Link' => '<https://api.example.org/4/search?page=1&per_page=1>; rel="first"']],
		];

		[$objects, $info] = $this->read(sourceConfig: ['paginationMode' => 'linkHeader', 'query' => ['per_page' => 1]]);

		$this->assertSame(['/search', '/search?page=2&per_page=1', '/search?page=3&per_page=1'], array_column($this->calls, 'endpoint'));
		$this->assertArrayNotHasKey('query', $this->calls[1]['config']);
		$this->assertCount(3, $objects);
		$this->assertTrue($info['complete']);
	}//end testLinkHeaderPagingFollowsNext()

	/**
	 * Cursor-header paging sends each page's `X-Next-Cursor` as the `cursor` query parameter and stops when `X-Has-More` is false.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/sync-cursor-header-pagination/specs/synchronization-engine/spec.md#requirement-a-synchronization-follows-a-next-page-cursor-from-a-response-header
	 */
	public function testCursorHeaderPagingFollowsTheCursor(): void {
		$this->pages = [
			['body' => ['items' => [['id' => 1]]], 'headers' => ['X-Next-Cursor' => ['c-2'], 'X-Has-More' => ['true']]],
			['body' => ['items' => [['id' => 2]]], 'headers' => ['x-next-cursor' => 'c-3', 'x-has-more' => 'true']],
			['body' => ['items' => [['id' => 3]]], 'headers' => ['X-Next-Cursor' => 'c-4', 'X-Has-More' => 'false']],
		];

		[$objects, $info] = $this->read(
			sourceConfig: ['cursorHeader' => 'X-Next-Cursor', 'cursorParameter' => 'cursor', 'hasMoreHeader' => 'X-Has-More', 'query' => ['council' => 'a']]
		);

		$this->assertCount(3, $this->calls, 'X-Has-More: false ends the read');
		$this->assertArrayNotHasKey('cursor', ($this->calls[0]['config']['query'] ?? []));
		$this->assertSame(['council' => 'a', 'cursor' => 'c-2'], $this->calls[1]['config']['query']);
		$this->assertSame('c-3', $this->calls[2]['config']['query']['cursor']);
		$this->assertSame(['/search', '/search', '/search'], array_column($this->calls, 'endpoint'));
		$this->assertCount(3, $objects);
		$this->assertTrue($info['complete']);
		$this->assertNull($info['resumeCursor']);
	}//end testCursorHeaderPagingFollowsTheCursor()

	/**
	 * A cursor read cut off by `maxPages` answers its last cursor, and a run that carries it starts there.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/sync-cursor-header-pagination/specs/synchronization-engine/spec.md#requirement-a-synchronization-follows-a-next-page-cursor-from-a-response-header
	 */
	public function testACursorReadResumesFromTheLastCursor(): void {
		$sourceConfig = ['cursorHeader' => 'X-Next-Cursor', 'hasMoreHeader' => 'X-Has-More', 'maxPages' => 2];
		$this->pages = [
			['body' => ['items' => [['id' => 1]]], 'headers' => ['X-Next-Cursor' => 'c-2', 'X-Has-More' => 'true']],
			['body' => ['items' => [['id' => 2]]], 'headers' => ['X-Next-Cursor' => 'c-3', 'X-Has-More' => 'true']],
		];

		[, $info] = $this->read(sourceConfig: $sourceConfig);

		$this->assertCount(2, $this->calls);
		$this->assertFalse($info['complete']);
		$this->assertSame('max_pages_reached', $info['failureReason']);
		$this->assertSame('c-3', $info['resumeCursor']);

		$this->calls = [];
		$this->pages = [
			['body' => ['items' => [['id' => 3]]], 'headers' => ['X-Has-More' => 'false']],
		];

		[$objects, $info] = $this->read(sourceConfig: $sourceConfig, extra: ['currentCursor' => 'c-3']);

		$this->assertCount(1, $this->calls);
		$this->assertSame('c-3', $this->calls[0]['config']['query']['cursor'], 'the resumed run does not start from the first page');
		$this->assertCount(1, $objects);
		$this->assertTrue($info['complete']);
		$this->assertNull($info['resumeCursor']);
	}//end testACursorReadResumesFromTheLastCursor()

	/**
	 * A next link on another origin is refused and the read is incomplete.
	 *
	 * @return void
	 */
	public function testACrossOriginNextLinkIsRefused(): void {
		$this->pages = [
			['body' => ['items' => [['id' => 1]]], 'headers' => ['Link' => '<https://elsewhere.example.com/4/search?page=2>; rel="next"']],
		];

		[, $info] = $this->read(sourceConfig: ['paginationMode' => 'linkHeader']);

		$this->assertCount(1, $this->calls);
		$this->assertFalse($info['complete']);
		$this->assertSame('next_link_off_origin', $info['failureReason']);
	}//end testACrossOriginNextLinkIsRefused()

	/**
	 * `nextPath` reads the next URL inside the answer (`metadata.next`), relative to a versioned location.
	 *
	 * @return void
	 */
	public function testNextPathReadsANestedNextLink(): void {
		$this->pages = [
			['body' => ['items' => [['id' => 1]], 'metadata' => ['next' => 'https://api.example.org/4/search?offset=1&limit=1']]],
			['body' => ['items' => [['id' => 2]], 'metadata' => []]],
		];

		[$objects] = $this->read(sourceConfig: ['nextPath' => 'metadata.next']);

		$this->assertSame(['/search', '/search?offset=1&limit=1'], array_column($this->calls, 'endpoint'));
		$this->assertCount(2, $objects);
	}//end testNextPathReadsANestedNextLink()

	/**
	 * The first incremental run starts at backfillFrom.
	 *
	 * @return void
	 */
	public function testTheFirstRunBackfills(): void {
		$this->read(
			sourceConfig: ['usesPagination' => false, 'backfillFrom' => '2026-08-24T00:00:00Z', 'query' => ['since' => '{{ cursor }}']],
			extra: ['syncMode' => 'incremental']
		);

		$this->assertSame('2026-08-24T00:00:00Z', $this->calls[0]['config']['query']['since']);
	}//end testTheFirstRunBackfills()

	/**
	 * The overlap is subtracted from the stored cursor, and cursorDate formats in a template.
	 *
	 * @return void
	 */
	public function testTheOverlapShiftsTheCursorAndTheDateFormats(): void {
		$this->read(
			sourceConfig: [
				'usesPagination' => false,
				'cursorOverlap' => 'PT5M',
				'backfillFrom' => '2026-08-24T00:00:00Z',
				'query' => [
					'since' => '{{ cursor }}',
					'jql' => "updated >= '{{ cursorDate|date('Y/m/d H:i', 'Europe/Amsterdam') }}'",
				],
			],
			extra: ['syncMode' => 'incremental', 'cursorWatermark' => '2026-12-21T10:00:00+00:00']
		);

		$this->assertSame('2026-12-21T09:55:00+00:00', $this->calls[0]['config']['query']['since']);
		$this->assertSame("updated >= '2026/12/21 10:55'", $this->calls[0]['config']['query']['jql']);
	}//end testTheOverlapShiftsTheCursorAndTheDateFormats()

	/**
	 * The origin ids whose contract carries an error are listed in the next query, from OpenRegister.
	 *
	 * @return void
	 */
	public function testRetryOriginIdsListTheFailedRecords(): void {
		$this->contracts = [
			ObjectServiceMockBuilder::objectEntity($this, ['originId' => '10042', 'lastError' => 'write failed'], 'c-1'),
			['originId' => '10043', 'lastError' => ''],
			['originId' => '10044', 'lastError' => 'mapping failed'],
		];

		$this->read(
			sourceConfig: [
				'usesPagination' => false,
				'retryOriginIdsLimit' => 50,
				'query' => ['jql' => "{% if retryOriginIds %}id in ({{ retryOriginIds|join(',') }}) or {% endif %}updated >= '{{ cursor }}'"],
			],
			extra: ['syncMode' => 'incremental', 'cursorWatermark' => '2026-12-21', 'slug' => 'issues']
		);

		$this->assertSame("id in (10042,10044) or updated >= '2026-12-21'", $this->calls[0]['config']['query']['jql']);
		$find = $this->finds[0];
		$this->assertSame(['sync-1', 'issues'], $find['filters']['synchronizationId']);
		$this->assertSame('IS NOT NULL', $find['filters']['lastError']);
		$this->assertSame('synchronization_contract', $find['filters']['schema']);
		$this->assertSame(50, $find['limit']);
	}//end testRetryOriginIdsListTheFailedRecords()

	/**
	 * Without a template naming retryOriginIds, no contract is read.
	 *
	 * @return void
	 */
	public function testNoContractReadWithoutTheVariable(): void {
		$this->read(sourceConfig: ['usesPagination' => false, 'query' => ['since' => '{{ cursor }}']], extra: ['syncMode' => 'incremental']);

		$retryFinds = array_filter($this->finds, fn (array $find): bool => isset($find['filters']['lastError']));
		$this->assertSame([], $retryFinds);
	}//end testNoContractReadWithoutTheVariable()
}//end class
