<?php

/**
 * Unit tests for source-call paging: offset, body token and Link header, with synthetic pages.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Flow
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @spec openspec/specs/flow-sync-steps/spec.md#requirement-a-source-call-reads-every-page-of-its-answer-req-fng-003
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Flow;

use GuzzleHttp\Promise\FulfilledPromise;
use OCA\Integriq\Flow\FlowNodeException;
use OCA\Integriq\Flow\FlowOwner;
use OCA\Integriq\Flow\SourceCallNode;
use OCA\Integriq\Service\CallService;
use OCA\Integriq\Service\ResponseDecoder;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Service\Flow\FlowConcurrency;
use OCA\OpenRegister\Service\Flow\FlowNodeCall;
use OCA\OpenRegister\Service\ObjectService as OpenRegisterObjectService;
use OCP\IL10N;
use OCP\IURLGenerator;
use OCP\IUser;
use OCP\IUserManager;
use OCP\IUserSession;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use UnexpectedValueException;

/**
 * A source-call step with `paginate` reads every page and joins the entries into one list.
 */
class SourceCallNodePagingTest extends TestCase {

	/**
	 * @var CallService&MockObject
	 */
	private $callService;

	/**
	 * Every call made: endpoint and request config.
	 *
	 * @var list<array{endpoint: string, config: array}>
	 */
	private array $calls = [];

	/**
	 * The answers the source gives, in order: status, body and headers.
	 *
	 * @var list<array{status?: int, body: mixed, headers?: array}>
	 */
	private array $pages = [];

	/**
	 * The node under test.
	 *
	 * @var SourceCallNode
	 */
	private SourceCallNode $node;

	/**
	 * Build the node over a call service answering the scripted pages.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();

		$this->callService = $this->createMock(CallService::class);
		$this->callService->method('callAsync')->willReturnCallback(
			function ($source, string $endpoint, string $method, array $config): FulfilledPromise {
				$this->calls[] = ['endpoint' => $endpoint, 'config' => $config];
				$page = (array_shift($this->pages) ?? ['body' => []]);

				return new FulfilledPromise($this->callLog(page: $page));
			}
		);

		$source = new ObjectEntity();
		$source->setUuid('11111111-1111-1111-1111-111111111111');
		$source->setObject(['location' => 'https://tracker.example.org/api', 'isEnabled' => true]);
		$objectService = $this->createMock(OpenRegisterObjectService::class);
		$objectService->method('find')->willReturn($source);

		$owner = $this->createMock(IUser::class);
		$owner->method('getUID')->willReturn('alice');
		$users = $this->createMock(IUserManager::class);
		$users->method('get')->willReturn($owner);

		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnCallback(
			static fn (string $text, $parameters = []): string => (is_array($parameters) === true && $parameters !== []) ? vsprintf($text, $parameters) : $text
		);

		$this->node = new SourceCallNode(
			callService: $this->callService,
			concurrency: new FlowConcurrency(),
			objectService: $objectService,
			flowOwner: new FlowOwner(userManager: $users, userSession: $this->createMock(IUserSession::class), l10n: $l10n),
			l10n: $l10n,
			urlGenerator: $this->createMock(IURLGenerator::class),
			logger: $this->createMock(LoggerInterface::class),
			decoder: new ResponseDecoder()
		);
	}//end setUp()

	/**
	 * Offset paging: startAt moves on by the comments read until the announced total.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/flow-sync-steps/spec.md#scenario-offset-paging
	 */
	public function testOffsetPagingReadsUntilTheTotal(): void {
		$this->pages = [
			['body' => ['startAt' => 0, 'total' => 5, 'comments' => [['id' => 1], ['id' => 2]]]],
			['body' => ['startAt' => 2, 'total' => 5, 'comments' => [['id' => 3], ['id' => 4]]]],
			['body' => ['startAt' => 4, 'total' => 5, 'comments' => [['id' => 5]]]],
		];

		$out = $this->callStep(config: [
			'endpoint' => '/issue/{{ issue }}/comment',
			'query' => ['startAt' => 0, 'maxResults' => 2],
			'paginate' => ['mode' => 'offset', 'offsetParam' => 'startAt', 'totalPath' => 'total', 'resultsPath' => 'comments'],
		]);

		$this->assertSame([0, 2, 4], array_map(static fn (array $call): int => $call['config']['query']['startAt'], $this->calls));
		$this->assertSame([2, 2, 2], array_map(static fn (array $call): int => $call['config']['query']['maxResults'], $this->calls));
		$this->assertSame([1, 2, 3, 4, 5], array_column($out['body']['comments'], 'id'));
		$this->assertSame(['pages' => 3, 'entries' => 5, 'complete' => true, 'failureReason' => null], $out['pagination']);
	}//end testOffsetPagingReadsUntilTheTotal()

	/**
	 * Body-token paging: the token of each answer is sent for the next page until the last page.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/flow-sync-steps/spec.md#scenario-body-token-paging
	 */
	public function testBodyTokenPagingFollowsTheToken(): void {
		$this->pages = [
			['body' => ['results' => [['id' => 'a']], 'metadata' => ['next' => 't-2']]],
			['body' => ['results' => [['id' => 'b']], 'metadata' => ['next' => 't-3']]],
			['body' => ['results' => [['id' => 'c']], 'metadata' => []]],
		];

		$out = $this->callStep(config: [
			'endpoint' => '/worklogs',
			'paginate' => ['mode' => 'bodyToken', 'pageTokenPath' => 'metadata.next', 'pageTokenParam' => 'cursor', 'resultsPath' => 'results'],
		]);

		$this->assertSame([null, 't-2', 't-3'], array_map(static fn (array $call): ?string => ($call['config']['query']['cursor'] ?? null), $this->calls));
		$this->assertSame(['a', 'b', 'c'], array_column($out['body']['results'], 'id'));
		$this->assertTrue($out['pagination']['complete']);
	}//end testBodyTokenPagingFollowsTheToken()

	/**
	 * Link-header paging: rel="next" is followed on the same source, the list at the body root joined.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/flow-sync-steps/spec.md#scenario-link-header-paging
	 */
	public function testLinkHeaderPagingFollowsNextOnTheSameSource(): void {
		$this->pages = [
			['body' => [['id' => 1], ['id' => 2]], 'headers' => ['Link' => ['<https://tracker.example.org/api/repos/acme/one/issues/7/comments?page=2>; rel="next"']]],
			['body' => [['id' => 3]], 'headers' => ['Link' => ['<https://tracker.example.org/api/repos/acme/one/issues/7/comments?page=1>; rel="first"']]],
		];

		$out = $this->callStep(config: [
			'endpoint' => '/repos/acme/one/issues/7/comments',
			'query' => ['per_page' => 2],
			'paginate' => ['mode' => 'linkHeader'],
		]);

		$this->assertSame(['/repos/acme/one/issues/7/comments', '/repos/acme/one/issues/7/comments?page=2'], array_column($this->calls, 'endpoint'));
		$this->assertArrayNotHasKey('query', $this->calls[1]['config'], 'the next link carries its own query');
		$this->assertSame([1, 2, 3], array_column($out['body'], 'id'));
		$this->assertSame(2, $out['pagination']['pages']);
	}//end testLinkHeaderPagingFollowsNextOnTheSameSource()

	/**
	 * A next link on another origin is not followed: the read stops, marked incomplete.
	 *
	 * @return void
	 */
	public function testANextLinkOnAnotherOriginIsNotFollowed(): void {
		$this->pages = [
			['body' => [['id' => 1]], 'headers' => ['Link' => ['<https://elsewhere.example.net/steal?page=2>; rel="next"']]],
		];

		$out = $this->callStep(config: ['endpoint' => '/items', 'paginate' => ['mode' => 'linkHeader']]);

		$this->assertCount(1, $this->calls);
		$this->assertFalse($out['pagination']['complete']);
		$this->assertSame('next_page_off_origin', $out['pagination']['failureReason']);
	}//end testANextLinkOnAnotherOriginIsNotFollowed()

	/**
	 * A page asking for the request already made stops the read as repeated.
	 *
	 * @return void
	 */
	public function testARepeatedPageStopsTheReadIncomplete(): void {
		$this->pages = [
			['body' => [['id' => 1]], 'headers' => ['Link' => ['</items>; rel="next"']]],
		];

		$out = $this->callStep(config: ['endpoint' => '/items', 'paginate' => ['mode' => 'linkHeader']]);

		$this->assertCount(1, $this->calls);
		$this->assertFalse($out['pagination']['complete']);
		$this->assertSame('repeated_page', $out['pagination']['failureReason']);
	}//end testARepeatedPageStopsTheReadIncomplete()

	/**
	 * The page limit stops the read and says so.
	 *
	 * @return void
	 */
	public function testThePageLimitStopsTheReadIncomplete(): void {
		$this->pages = [
			['body' => ['items' => [['id' => 1]]]],
			['body' => ['items' => [['id' => 2]]]],
			['body' => ['items' => [['id' => 3]]]],
		];

		$out = $this->callStep(config: ['endpoint' => '/items', 'paginate' => ['mode' => 'page', 'resultsPath' => 'items', 'maxPages' => 2]]);

		$this->assertCount(2, $this->calls);
		$this->assertSame([null, 2], array_map(static fn (array $call): ?int => ($call['config']['query']['page'] ?? null), $this->calls));
		$this->assertSame('max_pages_reached', $out['pagination']['failureReason']);
		$this->assertFalse($out['pagination']['complete']);
	}//end testThePageLimitStopsTheReadIncomplete()

	/**
	 * A failed next page fails the step like a failed first call; it is never a short list.
	 *
	 * @return void
	 */
	public function testAFailedNextPageFailsTheStep(): void {
		$this->pages = [
			['body' => ['startAt' => 0, 'total' => 4, 'comments' => [['id' => 1], ['id' => 2]]]],
			['status' => 502, 'body' => ['message' => 'bad gateway']],
		];

		$this->expectException(FlowNodeException::class);
		$this->expectExceptionMessageMatches('/502/');

		$this->callStep(config: [
			'endpoint' => '/comment',
			'query' => ['startAt' => 0],
			'paginate' => ['mode' => 'offset', 'offsetParam' => 'startAt', 'totalPath' => 'total', 'resultsPath' => 'comments'],
		]);
	}//end testAFailedNextPageFailsTheStep()

	/**
	 * A source that repeats a page request stops rather than looping.
	 *
	 * @return void
	 */
	public function testARepeatedTokenStopsTheRead(): void {
		$this->pages = [
			['body' => ['results' => [['id' => 'a']], 'nextPageToken' => 't-2']],
			['body' => ['results' => [['id' => 'b']], 'nextPageToken' => 't-2']],
		];

		$out = $this->callStep(config: ['endpoint' => '/items', 'paginate' => ['mode' => 'bodyToken', 'resultsPath' => 'results']]);

		$this->assertCount(2, $this->calls);
		$this->assertSame(['a', 'b'], array_column($out['body']['results'], 'id'));
		$this->assertTrue($out['pagination']['complete'], 'a token the request already carries ends the read');
	}//end testARepeatedTokenStopsTheRead()

	/**
	 * Without `paginate` the step makes exactly one call, as before.
	 *
	 * @return void
	 */
	public function testWithoutPaginateOneCall(): void {
		$this->pages = [['body' => ['startAt' => 0, 'total' => 9, 'comments' => [['id' => 1]]]]];

		$out = $this->callStep(config: ['endpoint' => '/comment']);

		$this->assertCount(1, $this->calls);
		$this->assertArrayNotHasKey('pagination', $out);
	}//end testWithoutPaginateOneCall()

	/**
	 * A paginate block without a known mode, or with a bad page limit, is refused at save.
	 *
	 * @return void
	 */
	public function testValidateRefusesABadPaginateBlock(): void {
		foreach ([['mode' => 'cursorish'], 'offset', ['mode' => 'page', 'maxPages' => 0]] as $paginate) {
			try {
				$this->node->validateConfig(['source' => 'tracker', 'endpoint' => '/items', 'method' => 'GET', 'paginate' => $paginate]);
				$this->fail('Refused: ' . json_encode($paginate));
			} catch (UnexpectedValueException $exception) {
				$this->assertStringContainsString('paginate', $exception->getMessage());
			}
		}
	}//end testValidateRefusesABadPaginateBlock()

	/**
	 * Run the step for one item and answer its output.
	 *
	 * @param array<string, mixed> $config The step config beyond source, method and output.
	 *
	 * @return array<string, mixed> The step's output for the item.
	 */
	private function callStep(array $config): array {
		$out = $this->node->execute(
			new FlowNodeCall(
				[['json' => ['issue' => 'ABC-1']]],
				['source' => 'tracker', 'method' => 'GET', 'output' => 'answer'] + $config,
				['triggeredBy' => 'alice', 'stepId' => 'step-call']
			)
		);

		return $out[0]['json']['answer'];
	}//end callStep()

	/**
	 * A call log as CallService returns one.
	 *
	 * @param array{status?: int, body: mixed, headers?: array} $page The page.
	 *
	 * @return ObjectEntity The call log.
	 */
	private function callLog(array $page): ObjectEntity {
		$status = ($page['status'] ?? 200);
		$log = new ObjectEntity();
		$log->setUuid('22222222-2222-2222-2222-222222222222');
		$log->setObject(
			[
				'statusCode' => $status,
				'statusMessage' => 'OK',
				'response' => [
					'statusCode' => $status,
					'statusMessage' => 'OK',
					'headers' => (($page['headers'] ?? []) + ['Content-Type' => ['application/json']]),
					'body' => json_encode($page['body']),
					'encoding' => 'UTF-8',
				],
			]
		);

		return $log;
	}//end callLog()
}//end class
