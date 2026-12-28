<?php

/**
 * SynchronizationService::fetchSourcePage(): one page per call, from a cursor,
 * in every paging style, against synthetic pages.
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
 * @spec openspec/changes/source-paginate-page-at-a-time/specs/flow-sync-steps/spec.md#requirement-a-synchronization-reads-one-page-from-a-cursor-req-spp-001
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service;

use OCA\Integriq\Flow\FlowOwner;
use OCA\Integriq\Flow\SourcePaginateNode;
use OCA\Integriq\Service\CallService;
use OCA\Integriq\Service\ObjectService;
use OCA\Integriq\Service\SynchronizationContractService;
use OCA\Integriq\Service\SynchronizationLogService;
use OCA\Integriq\Service\Synchronization\SourceReadScope;
use OCA\Integriq\Service\SynchronizationService;
use OCA\Integriq\Tests\Helpers\ObjectServiceMockBuilder;
use OCA\Integriq\Tests\Support\OpenRegisterMappingEngine;
use OCA\OpenRegister\Service\FileService as OrFileService;
use OCA\OpenRegister\Service\ObjectService as ORObjectService;
use OCA\OpenRegister\Service\Flow\FlowNodeCall;
use OCA\OpenRegister\Service\Flow\FlowPageCursor;
use OCA\OpenRegister\Service\Flow\FlowStepReport;
use OCP\IAppConfig;
use OCP\IL10N;
use OCP\IURLGenerator;
use OCP\IUser;
use OCP\IUserManager;
use OCP\IUserSession;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;

#[CoversClass(\OCA\Integriq\Service\SynchronizationService::class)]
#[CoversClass(\OCA\Integriq\Service\Synchronization\PageNavigation::class)]
#[CoversClass(\OCA\Integriq\Service\Synchronization\SourcePageCursor::class)]
#[CoversClass(\OCA\Integriq\Flow\SourcePaginateNode::class)]
#[CoversClass(\OCA\Integriq\Flow\SourcePageTrace::class)]
class SynchronizationFetchSourcePageTest extends TestCase {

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
	 * The synchronization getSynchronization() answers.
	 *
	 * @var array
	 */
	private array $stored = [];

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
							'statusCode' => ($page['status'] ?? 200),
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
			->onlyMethods(['updateTarget', 'getSynchronization'])
			->getMock();
		$this->service->method('getSynchronization')->willReturnCallback(
			fn (): \OCA\OpenRegister\Db\ObjectEntity => ObjectServiceMockBuilder::objectEntity($this, $this->stored, 'sync-1')
		);
	}//end setUp()

	/**
	 * The synchronization the tests read.
	 *
	 * @param array $sourceConfig The sourceConfig.
	 * @param array $extra        Extra synchronization keys.
	 *
	 * @return array
	 */
	private function synchronization(array $sourceConfig, array $extra = []): array {
		return array_merge(
			[
				'id' => 'sync-1',
				'uuid' => 'sync-1',
				'sourceId' => 'source-1',
				'sourceConfig' => array_merge(['resultsPosition' => 'items', 'endpoint' => '/search'], $sourceConfig),
			],
			$extra
		);
	}//end synchronization()

	/**
	 * Read page after page, each from the cursor the previous one answered, until there is no next page.
	 *
	 * @param array $synchronization The synchronization.
	 * @param int   $limit           The most pages to read.
	 *
	 * @return list<array> The page answers.
	 */
	private function walk(array $synchronization, int $limit = 10): array {
		$answers = [];
		$cursor = null;
		for ($read = 0; $read < $limit; $read++) {
			$answer = $this->service->fetchSourcePage(synchronization: $synchronization, cursor: $cursor);
			$answers[] = $answer;
			$cursor = $answer['next'];
			if ($cursor === null) {
				break;
			}

			// The cursor travels through a run log and a flow item: it must survive JSON.
			$cursor = json_decode((string)json_encode($cursor), true);
		}

		return $answers;
	}//end walk()

	/**
	 * Page numbers: one request per call, the empty page ends the read.
	 *
	 * @return void
	 */
	public function testPageNumbersReadOnePagePerCall(): void {
		$this->pages = [
			['body' => ['items' => [['id' => 1], ['id' => 2]]]],
			['body' => ['items' => [['id' => 3]]]],
			['body' => ['items' => []]],
		];

		$answers = $this->walk(synchronization: $this->synchronization(sourceConfig: ['query' => ['q' => 'x']]));

		$this->assertCount(3, $answers);
		$this->assertCount(3, $this->calls, 'one request per page read');
		$this->assertSame([1, 2, 3], array_column($answers, 'page'));
		$this->assertSame([2, 1, 0], array_map(static fn (array $answer): int => count($answer['objects']), $answers));
		$this->assertSame(['page' => 2, 'usesNextEndpoint' => false], $answers[0]['next']);
		$this->assertArrayNotHasKey('pagination', $this->calls[0]['config']);
		$this->assertSame(2, $this->calls[1]['config']['pagination']['page']);
		$this->assertSame(['q' => 'x'], $this->calls[1]['config']['query'], 'the configured query stays on every page');
		$this->assertNull($answers[2]['next']);
		$this->assertTrue($answers[2]['complete']);
		$this->assertArrayNotHasKey('query', $answers[0]['next'], 'the cursor carries no request values beyond paging');
	}//end testPageNumbersReadOnePagePerCall()

	/**
	 * An offset source is sent the offset of the page the cursor names.
	 *
	 * @return void
	 */
	public function testAnOffsetSourceGetsTheOffsetOfTheCursorsPage(): void {
		$this->pages = [
			['body' => ['items' => [['id' => 1], ['id' => 2]]]],
			['body' => ['items' => [['id' => 3]]]],
			['body' => ['items' => []]],
		];

		$this->walk(synchronization: $this->synchronization(sourceConfig: ['paginationMode' => 'offset', 'paginationQuery' => 'start', 'pageSize' => 2]));

		$this->assertSame(2, $this->calls[1]['config']['pagination']['page']);
		$this->assertSame(4, $this->calls[2]['config']['pagination']['page']);
	}//end testAnOffsetSourceGetsTheOffsetOfTheCursorsPage()

	/**
	 * Body token: the cursor carries the token, the page flagged last ends the read without a request past it.
	 *
	 * @return void
	 */
	public function testBodyTokenPagesByTheTokenInTheCursor(): void {
		$this->pages = [
			['body' => ['items' => [['id' => 1]], 'nextPageToken' => 't-2', 'isLast' => false]],
			['body' => ['items' => [['id' => 2]], 'nextPageToken' => 't-3', 'isLast' => false]],
			['body' => ['items' => [['id' => 3]], 'nextPageToken' => 't-4', 'isLast' => true]],
		];

		$answers = $this->walk(synchronization: $this->synchronization(sourceConfig: ['paginationMode' => 'bodyToken', 'query' => ['jql' => 'project = X']]));

		$this->assertCount(3, $this->calls);
		$this->assertSame('t-2', $answers[0]['next']['token']);
		$this->assertArrayNotHasKey('nextPageToken', ($this->calls[0]['config']['query'] ?? []));
		$this->assertSame(['jql' => 'project = X', 'nextPageToken' => 't-2'], $this->calls[1]['config']['query']);
		$this->assertSame('t-3', $this->calls[2]['config']['query']['nextPageToken']);
		$this->assertSame(['/search', '/search', '/search'], array_column($this->calls, 'endpoint'));
		$this->assertNull($answers[2]['next']);
	}//end testBodyTokenPagesByTheTokenInTheCursor()

	/**
	 * A token sent in the JSON body is put back in the body from the cursor.
	 *
	 * @return void
	 */
	public function testABodyTokenInTheRequestBodyIsSentFromTheCursor(): void {
		$this->pages = [
			['body' => ['items' => [['id' => 1]], 'nextPageToken' => 't-2']],
			['body' => ['items' => [['id' => 2]]]],
		];

		$this->walk(synchronization: $this->synchronization(sourceConfig: ['paginationMode' => 'bodyToken', 'paginationIn' => 'body']));

		$this->assertCount(2, $this->calls);
		$this->assertSame('t-2', json_decode((string)$this->calls[1]['config']['body'], true)['nextPageToken']);
	}//end testABodyTokenInTheRequestBodyIsSentFromTheCursor()

	/**
	 * Link header: the cursor carries the next URL, and its request drops the configured query.
	 *
	 * @return void
	 */
	public function testLinkHeaderPagesByTheUrlInTheCursor(): void {
		$this->pages = [
			['body' => ['items' => [['id' => 1]]], 'headers' => ['Link' => ['<https://api.example.org/4/search?page=2&per_page=1>; rel="next", <https://api.example.org/4/search?page=3&per_page=1>; rel="last"']]],
			['body' => ['items' => [['id' => 2]]], 'headers' => ['link' => '</4/search?page=3&per_page=1>; rel="next"']],
			['body' => ['items' => [['id' => 3]]], 'headers' => ['Link' => '<https://api.example.org/4/search?page=1&per_page=1>; rel="first"']],
		];

		$answers = $this->walk(synchronization: $this->synchronization(sourceConfig: ['paginationMode' => 'linkHeader', 'query' => ['per_page' => 1]]));

		$this->assertSame(['/search', '/search?page=2&per_page=1', '/search?page=3&per_page=1'], array_column($this->calls, 'endpoint'));
		$this->assertArrayNotHasKey('query', $this->calls[1]['config']);
		$this->assertSame('/search?page=2&per_page=1', $answers[0]['next']['endpoint']);
		$this->assertSame(['/search', '/search?page=2&per_page=1', '/search?page=3&per_page=1'], array_column($answers, 'endpoint'));
		$this->assertNull($answers[2]['next']);
	}//end testLinkHeaderPagesByTheUrlInTheCursor()

	/**
	 * Next link in the body: page two is read from its own URL, without the first page's query.
	 *
	 * A `query` option replaced the URL's own query, so page two re-read offset 0
	 * and the read stopped after two pages as a repeated next link.
	 *
	 * @return void
	 */
	public function testANextLinkPageIsReadWithoutTheFirstPagesQuery(): void {
		$this->pages = [
			['body' => ['items' => [['id' => 1]], 'next' => 'https://api.example.org/4/search?offset=1&limit=1']],
			['body' => ['items' => [['id' => 2]], 'next' => 'https://api.example.org/4/search?offset=2&limit=1']],
			['body' => ['items' => [['id' => 3]]]],
		];

		$answers = $this->walk(synchronization: $this->synchronization(sourceConfig: ['paginationMode' => 'nextLink', 'query' => ['limit' => 1]]));

		$this->assertSame(['/search', '/search?offset=1&limit=1', '/search?offset=2&limit=1'], array_column($this->calls, 'endpoint'));
		$this->assertSame(['limit' => 1], $this->calls[0]['config']['query']);
		$this->assertArrayNotHasKey('query', $this->calls[1]['config']);
		$this->assertArrayNotHasKey('query', $this->calls[2]['config']);
		$this->assertCount(3, $answers);
		$this->assertNull($answers[2]['next']);
	}//end testANextLinkPageIsReadWithoutTheFirstPagesQuery()

	/**
	 * A Link rel="last" count travels in the cursor and ends a page-number read without a request past it.
	 *
	 * @return void
	 */
	public function testTheLastPageCountTravelsInTheCursor(): void {
		$this->pages = [
			['body' => ['items' => [['id' => 1]]], 'headers' => ['Link' => '<https://api.example.org/4/search?page=2>; rel="last"']],
			['body' => ['items' => [['id' => 2]]]],
		];

		$answers = $this->walk(synchronization: $this->synchronization(sourceConfig: []));

		$this->assertCount(2, $this->calls, 'page two was the last: no third request');
		$this->assertSame(2, $answers[0]['next']['lastPage']);
		$this->assertNull($answers[1]['next']);
	}//end testTheLastPageCountTravelsInTheCursor()

	/**
	 * A failing middle page answers failed, with its status and no next page.
	 *
	 * @return void
	 */
	public function testAFailingMiddlePageIsFailedAndEndsTheRead(): void {
		$this->pages = [
			['body' => ['items' => [['id' => 1]], 'nextPageToken' => 't-2']],
			['status' => 502, 'body' => ['error' => 'bad gateway']],
			['body' => ['items' => [['id' => 3]]]],
		];

		$answers = $this->walk(synchronization: $this->synchronization(sourceConfig: ['paginationMode' => 'bodyToken']));

		$this->assertCount(2, $answers);
		$this->assertFalse($answers[0]['failed']);
		$this->assertTrue($answers[1]['failed']);
		$this->assertSame(502, $answers[1]['status']);
		$this->assertFalse($answers[1]['complete']);
		$this->assertSame('page_fetch_failed', $answers[1]['failureReason']);
		$this->assertNull($answers[1]['next']);
		$this->assertSame([], $answers[1]['objects']);
	}//end testAFailingMiddlePageIsFailedAndEndsTheRead()

	/**
	 * A token the source refuses with 400 restarts the read from the highest cursor value read.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/source-paginate-page-at-a-time/specs/flow-sync-steps/spec.md#requirement-a-synchronization-reads-one-page-from-a-cursor-req-spp-001
	 */
	public function testARefusedPageTokenRestartsTheReadFromTheLastUpdated(): void {
		$this->pages = [
			[
				'body' => [
					'items' => [['id' => 1, 'updated' => '2026-12-01T10:00:00Z'], ['id' => 2, 'updated' => '2026-12-02T10:00:00Z']],
					'nextPageToken' => 't-2',
				],
			],
			['status' => 400, 'body' => ['error' => 'token expired']],
			['body' => ['items' => [['id' => 2, 'updated' => '2026-12-02T10:00:00Z'], ['id' => 3, 'updated' => '2026-12-03T10:00:00Z']]]],
		];
		$synchronization = $this->synchronization(
			sourceConfig: ['paginationMode' => 'bodyToken', 'cursorField' => 'updated', 'cursorOverlap' => 'PT1M', 'query' => ['since' => '{{ cursor }}']],
			extra: ['syncMode' => 'incremental', 'cursorWatermark' => '2026-11-01T00:00:00Z']
		);

		$answers = $this->walk(synchronization: $synchronization);

		$this->assertCount(expectedCount: 3, haystack: $this->calls);
		$this->assertCount(expectedCount: 2, haystack: $answers);
		$this->assertFalse(condition: $answers[1]['failed']);
		$this->assertSame(expected: [2, 3], actual: array_column($answers[1]['objects'], 'id'));
		$this->assertNull(actual: $answers[1]['next']);
		$this->assertArrayNotHasKey(key: 'nextPageToken', array: $this->calls[2]['config']['query']);
		$this->assertSame(expected: '2026-12-02T09:59:00+00:00', actual: $this->calls[2]['config']['query']['since']);
		$this->assertNotSame(expected: $this->calls[0]['config']['query']['since'], actual: $this->calls[2]['config']['query']['since']);
	}//end testARefusedPageTokenRestartsTheReadFromTheLastUpdated()

	/**
	 * Another failure than a refused token still fails the page, and a refused first page has nothing to resume from.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/source-paginate-page-at-a-time/specs/flow-sync-steps/spec.md#requirement-a-synchronization-reads-one-page-from-a-cursor-req-spp-001
	 */
	public function testARefusedTokenWithoutAHighestValueStillFails(): void {
		$this->pages = [
			['body' => ['items' => [['id' => 1]], 'nextPageToken' => 't-2']],
			['status' => 400, 'body' => ['error' => 'token expired']],
		];

		$answers = $this->walk(synchronization: $this->synchronization(sourceConfig: ['paginationMode' => 'bodyToken']));

		$this->assertCount(expectedCount: 2, haystack: $this->calls);
		$this->assertTrue(condition: $answers[1]['failed']);
		$this->assertSame(expected: 400, actual: $answers[1]['status']);
	}//end testARefusedTokenWithoutAHighestValueStillFails()

	/**
	 * A next link on another origin ends the read as incomplete.
	 *
	 * @return void
	 */
	public function testACrossOriginNextLinkEndsTheReadIncomplete(): void {
		$this->pages = [
			['body' => ['items' => [['id' => 1]]], 'headers' => ['Link' => '<https://elsewhere.example.com/4/search?page=2>; rel="next"']],
		];

		$answers = $this->walk(synchronization: $this->synchronization(sourceConfig: ['paginationMode' => 'linkHeader']));

		$this->assertCount(expectedCount: 1, haystack: $answers);
		$this->assertNull($answers[0]['next']);
		$this->assertFalse($answers[0]['complete']);
		$this->assertSame('next_link_off_origin', $answers[0]['failureReason']);
	}//end testACrossOriginNextLinkEndsTheReadIncomplete()

	/**
	 * Every page of an incremental read asks for the window the first page asked for.
	 *
	 * @return void
	 */
	public function testEveryPageKeepsTheFirstPagesWatermark(): void {
		$this->pages = [
			['body' => ['items' => [['id' => 1]], 'nextPageToken' => 't-2']],
			['body' => ['items' => [['id' => 2]]]],
		];
		$synchronization = $this->synchronization(
			sourceConfig: ['paginationMode' => 'bodyToken', 'query' => ['since' => '{{ cursor }}']],
			extra: ['syncMode' => 'incremental', 'cursorWatermark' => '2026-12-01T00:00:00Z']
		);

		$first = $this->service->fetchSourcePage(synchronization: $synchronization);
		// The stored cursor moves between pages, as a commit step may move it.
		$synchronization['cursorWatermark'] = '2026-12-20T00:00:00Z';
		$this->service->fetchSourcePage(synchronization: $synchronization, cursor: $first['next']);

		$this->assertSame('2026-12-01T00:00:00Z', $first['next']['watermark']);
		$this->assertSame($this->calls[0]['config']['query']['since'], $this->calls[1]['config']['query']['since']);
	}//end testEveryPageKeepsTheFirstPagesWatermark()

	/**
	 * A flow read's variables reach the endpoint and the query, also on a full synchronization.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/flow-sync-steps/spec.md#requirement-one-synchronization-reads-many-scopes-each-with-its-own-cursor-req-fng-002
	 */
	public function testVariablesReachTheEndpointAndTheQuery(): void {
		$this->pages = [['body' => ['items' => [['id' => 1]]]]];
		$synchronization = $this->synchronization(
			sourceConfig: ['usesPagination' => false, 'endpoint' => '/repos/{{ variables.repository }}/issues', 'query' => ['jql' => 'project in ({{ variables.projects|join(\',\') }})', 'state' => 'open']]
		);

		$this->service->fetchSourcePage(
			synchronization: $synchronization,
			scope: new SourceReadScope(variables: ['repository' => 'acme/one', 'projects' => ['ABC', 'DEF']])
		);

		$this->assertSame('/repos/acme/one/issues', $this->calls[0]['endpoint']);
		$this->assertSame('project in (ABC,DEF)', $this->calls[0]['config']['query']['jql']);
		$this->assertSame('open', $this->calls[0]['config']['query']['state']);
	}//end testVariablesReachTheEndpointAndTheQuery()

	/**
	 * A cursor key reads its own watermark; the synchronization's own cursor is not used for it, nor written.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/flow-sync-steps/spec.md#requirement-one-synchronization-reads-many-scopes-each-with-its-own-cursor-req-fng-002
	 * @spec openspec/specs/flow-sync-steps/spec.md#scenario-a-key-reads-its-own-watermark
	 */
	public function testACursorKeyReadsItsOwnWatermark(): void {
		$this->pages = [
			['body' => ['items' => [['id' => 1]], 'nextPageToken' => 't-2']],
			['body' => ['items' => []]],
			['body' => ['items' => []]],
		];
		$synchronization = $this->synchronization(
			sourceConfig: ['paginationMode' => 'bodyToken', 'backfillFrom' => '2020-01-01', 'query' => ['since' => '{{ cursor }}']],
			extra: [
				'syncMode' => 'incremental',
				'cursorWatermark' => '2026-12-01T00:00:00Z',
				'cursorWatermarks' => ['acme/one' => '2026-12-10T00:00:00Z'],
			]
		);

		$first = $this->service->fetchSourcePage(synchronization: $synchronization, scope: new SourceReadScope(cursorKey: 'acme/one'));
		$this->service->fetchSourcePage(synchronization: $synchronization, cursor: $first['next'], scope: new SourceReadScope(cursorKey: 'acme/one'));
		$this->service->fetchSourcePage(synchronization: $synchronization, scope: new SourceReadScope(cursorKey: 'acme/two'));

		$this->assertSame('2026-12-10T00:00:00Z', $this->calls[0]['config']['query']['since']);
		$this->assertSame('2026-12-10T00:00:00Z', $first['next']['watermark'], 'the next page keeps the key\'s window');
		$this->assertSame('2026-12-10T00:00:00Z', $this->calls[1]['config']['query']['since']);
		$this->assertSame('2020-01-01', $this->calls[2]['config']['query']['since'], 'a key without a watermark backfills');
	}//end testACursorKeyReadsItsOwnWatermark()

	/**
	 * A source without pagination is read as one page with no next page.
	 *
	 * @return void
	 */
	public function testASourceWithoutPaginationIsOnePage(): void {
		$this->pages = [
			['body' => ['items' => [['id' => 1], ['id' => 2]]]],
		];

		$answers = $this->walk(synchronization: $this->synchronization(sourceConfig: ['usesPagination' => false]));

		$this->assertCount(1, $answers);
		$this->assertCount(2, $answers[0]['objects']);
		$this->assertNull($answers[0]['next']);
		$this->assertTrue($answers[0]['complete']);
	}//end testASourceWithoutPaginationIsOnePage()

	/**
	 * The source-paginate step over the real page seam, run by alice.
	 *
	 * @return SourcePaginateNode The node.
	 */
	private function node(): SourcePaginateNode {
		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnCallback(
			static fn (string $text, $parameters = []): string => (is_array($parameters) === true && $parameters !== []) ? vsprintf($text, $parameters) : $text
		);
		$owner = $this->createMock(IUser::class);
		$owner->method('getUID')->willReturn('alice');
		$users = $this->createMock(IUserManager::class);
		$users->method('get')->willReturn($owner);

		return new SourcePaginateNode(
			synchronizationService: $this->service,
			flowOwner: new FlowOwner(userManager: $users, userSession: $this->createMock(IUserSession::class), l10n: $l10n),
			l10n: $l10n,
			urlGenerator: $this->createMock(IURLGenerator::class),
			logger: $this->createMock(LoggerInterface::class),
			cursorLedger: $this->createMock(\OCA\Integriq\Service\Synchronization\IncrementalCursorLedger::class)
		);
	}//end node()

	/**
	 * Run the step once, standing alone or in a loop pass with a cursor.
	 *
	 * @param FlowStepReport      $report The step report.
	 * @param FlowPageCursor|null $cursor The loop cursor, or null.
	 *
	 * @return array The emitted items.
	 */
	private function runStep(FlowStepReport $report, ?FlowPageCursor $cursor = null): array {
		$context = ['triggeredBy' => 'alice', 'stepId' => 'fetch', FlowStepReport::CONTEXT_KEY => $report];
		if ($cursor !== null) {
			$context[FlowPageCursor::CONTEXT_KEY] = $cursor;
		}

		return $this->node()->execute(new FlowNodeCall([['json' => []]], ['synchronization' => 'sync-1'], $context));
	}//end runStep()

	/**
	 * The three paging styles through the step: one request per source page, one sub-step per page.
	 *
	 * @return array<string, array{0: array, 1: list<array>, 2: list<string>}>
	 */
	public static function pagingStyles(): array {
		return [
			'page number' => [
				[],
				[
					['body' => ['items' => [['id' => 1], ['id' => 2]]]],
					['body' => ['items' => [['id' => 3]]]],
					['body' => ['items' => []]],
				],
				['/search', '/search', '/search'],
			],
			'body token' => [
				['paginationMode' => 'bodyToken'],
				[
					['body' => ['items' => [['id' => 1], ['id' => 2]], 'nextPageToken' => 't-2']],
					['body' => ['items' => [['id' => 3]], 'isLast' => true]],
				],
				['/search', '/search'],
			],
			'Link header' => [
				['paginationMode' => 'linkHeader'],
				[
					['body' => ['items' => [['id' => 1], ['id' => 2]]], 'headers' => ['Link' => '<https://api.example.org/4/search?page=2>; rel="next"']],
					['body' => ['items' => [['id' => 3]]]],
				],
				['/search', '/search?page=2'],
			],
		];
	}//end pagingStyles()

	/**
	 * Standing alone, the step reads every page one request at a time and records each page as a sub-step.
	 *
	 * @param array       $sourceConfig The paging style.
	 * @param list<array> $pages        The source's answers.
	 * @param list<string> $endpoints   The endpoints the pages are read from.
	 *
	 * @return void
	 *
	 *
	 * @spec openspec/changes/source-paginate-page-at-a-time/specs/flow-sync-steps/spec.md#requirement-source-paginate-reads-one-page-at-a-time-req-spp-004
	 */
	#[DataProvider('pagingStyles')]
	public function testTheStepReadsEveryPageOneAtATime(array $sourceConfig, array $pages, array $endpoints): void {
		$this->pages = $pages;
		$this->stored = $this->synchronization(sourceConfig: $sourceConfig);
		$report = new FlowStepReport();

		$items = $this->runStep(report: $report);
		$substeps = $report->take()['substeps'];

		$this->assertSame($endpoints, array_column($this->calls, 'endpoint'));
		$this->assertCount(count($endpoints), $substeps, 'one sub-step per source page read');
		$this->assertSame($endpoints, array_map(static fn (array $substep): string => $substep['input']['endpoint'], $substeps));
		$this->assertSame(2, $substeps[0]['counts']['objects']);
		$this->assertSame(3, array_sum(array_map(static fn (array $item): int => $item['json']['count'], $items)));
		$this->assertTrue($items[0]['json']['fetchInfo']['complete']);
	}//end testTheStepReadsEveryPageOneAtATime()

	/**
	 * In a cursor loop, the step reads one page per pass from the loop's cursor, in every paging style.
	 *
	 * @param array       $sourceConfig The paging style.
	 * @param list<array> $pages        The source's answers.
	 * @param list<string> $endpoints   The endpoints the pages are read from.
	 *
	 * @return void
	 *
	 *
	 * @spec openspec/changes/source-paginate-page-at-a-time/specs/flow-sync-steps/spec.md#requirement-source-paginate-reads-one-page-per-pass-of-a-cursor-loop-req-spp-002
	 */
	#[DataProvider('pagingStyles')]
	public function testInACursorLoopTheStepReadsOnePagePerPass(array $sourceConfig, array $pages, array $endpoints): void {
		$this->pages = $pages;
		$this->stored = $this->synchronization(sourceConfig: $sourceConfig);

		$passes = 0;
		$current = null;
		$counts = [];
		do {
			$before = count($this->calls);
			$cursor = new FlowPageCursor(current: $current);
			$items = $this->runStep(report: new FlowStepReport(), cursor: $cursor);
			$this->assertSame(($before + 1), count($this->calls), 'one request per pass');
			$counts[] = $items[0]['json']['count'];
			$current = json_decode((string)json_encode($cursor->nextCursor()), true);
			$passes++;
		} while ($cursor->hasNext() === true && $passes < 10);

		$this->assertSame($endpoints, array_column($this->calls, 'endpoint'));
		$this->assertSame(count($endpoints), $passes);
		$this->assertTrue($items[0]['json']['fetchInfo']['complete'], 'the last pass completes the read');
		$this->assertSame(3, array_sum($counts));
	}//end testInACursorLoopTheStepReadsOnePagePerPass()
}//end class
