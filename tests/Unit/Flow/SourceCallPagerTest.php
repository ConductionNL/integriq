<?php

/**
 * Unit tests for SourceCallPager: following a paginated source call.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Flow
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2
 *
 * @spec exclude Pagination mechanics of a flow's source call, no scenario of its own.
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Flow;

use OCA\Integriq\Flow\SourceCallPager;
use OCP\IL10N;
use PHPUnit\Framework\TestCase;
use UnexpectedValueException;

/**
 * The pager walks the pages of an offset or page-number source and reports how it ended.
 */
class SourceCallPagerTest extends TestCase {

	/**
	 * A pager over a translator that answers its own text.
	 *
	 * @return SourceCallPager The pager.
	 */
	private function pager(): SourceCallPager {
		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnCallback(
			static fn (string $text, array $params=[]): string => vsprintf($text, $params)
		);

		return new SourceCallPager(l10n: $l10n);
	}//end pager()

	/**
	 * The first request of a call to /items with the given query.
	 *
	 * @param array<string, mixed> $query The query parameters.
	 *
	 * @return array<string, mixed> The request.
	 */
	private function request(array $query=[]): array {
		return ['endpoint' => '/items', 'config' => ['query' => $query], 'location' => 'https://source.example/api'];
	}//end request()

	/**
	 * Offset paging fetches the next page at the offset after the entries read, until a page is short.
	 *
	 * @return void
	 */
	public function testOffsetPagingWalksUntilAShortPage(): void {
		$fetched = [];
		$fetch   = function (string $endpoint, array $config) use (&$fetched): array {
			$fetched[] = $config['query']['offset'];
			return ['body' => ($config['query']['offset'] === 2) ? [['id' => 3]] : []];
		};

		$result = $this->pager()->follow(
			paginate: ['mode' => 'offset', 'pageSize' => 2],
			first: ['body' => [['id' => 1], ['id' => 2]]],
			request: $this->request(),
			fetch: $fetch
		);

		$this->assertSame([2], $fetched);
		$this->assertSame([['id' => 1], ['id' => 2], ['id' => 3]], $result['body']);
		$this->assertSame(
			['pages' => 2, 'entries' => 3, 'complete' => true, 'failureReason' => null],
			$result['pagination']
		);
	}//end testOffsetPagingWalksUntilAShortPage()

	/**
	 * A total that the offset has reached stops the walk without another request.
	 *
	 * @return void
	 */
	public function testTheTotalStopsTheOffsetWalk(): void {
		$fetch = function (): array {
			$this->fail('No further page should be fetched.');
		};

		$result = $this->pager()->follow(
			paginate: ['mode' => 'offset', 'resultsPath' => 'items', 'totalPath' => 'total'],
			first: ['body' => ['total' => 2, 'items' => [['id' => 1], ['id' => 2]]]],
			request: $this->request(),
			fetch: $fetch
		);

		$this->assertSame(1, $result['pagination']['pages']);
		$this->assertTrue($result['pagination']['complete']);
		$this->assertSame([['id' => 1], ['id' => 2]], $result['body']['items']);
		$this->assertSame(2, $result['body']['total']);
	}//end testTheTotalStopsTheOffsetWalk()

	/**
	 * Page-number paging asks for the next page number and puts the merged entries back at the results path.
	 *
	 * @return void
	 */
	public function testPageNumberPagingMergesTheEntriesAtTheResultsPath(): void {
		$pages = [];
		$fetch = function (string $endpoint, array $config) use (&$pages): array {
			$pages[] = $config['query']['page'];
			return ['body' => ['data' => ($config['query']['page'] === 2) ? [['id' => 2]] : []]];
		};

		$result = $this->pager()->follow(
			paginate: ['mode' => 'page', 'resultsPath' => 'data', 'pageSize' => 1],
			first: ['body' => ['data' => [['id' => 1]], 'meta' => 'kept']],
			request: $this->request(),
			fetch: $fetch
		);

		$this->assertSame([2, 3], $pages);
		$this->assertSame([['id' => 1], ['id' => 2]], $result['body']['data']);
		$this->assertSame('kept', $result['body']['meta']);
		$this->assertSame(3, $result['pagination']['pages']);
		$this->assertSame(2, $result['pagination']['entries']);
	}//end testPageNumberPagingMergesTheEntriesAtTheResultsPath()

	/**
	 * The walk stops at the page cap and says so.
	 *
	 * @return void
	 */
	public function testTheWalkStopsAtTheMaximumNumberOfPages(): void {
		$fetch = static fn (string $endpoint, array $config): array => ['body' => [['id' => $config['query']['page']]]];

		$result = $this->pager()->follow(
			paginate: ['mode' => 'page', 'maxPages' => 2],
			first: ['body' => [['id' => 1]]],
			request: $this->request(),
			fetch: $fetch
		);

		$this->assertSame(2, $result['pagination']['pages']);
		$this->assertFalse($result['pagination']['complete']);
		$this->assertSame('max_pages_reached', $result['pagination']['failureReason']);
	}//end testTheWalkStopsAtTheMaximumNumberOfPages()

	/**
	 * A next link that leads back to a page already fetched stops the walk instead of looping.
	 *
	 * @return void
	 */
	public function testARepeatedPageRequestStopsTheWalk(): void {
		$headers = ['Link' => '<https://source.example/api/items?cursor=a>; rel="next"'];
		$fetched = 0;
		$fetch   = function () use (&$fetched, $headers): array {
			$fetched++;
			return ['body' => [['id' => 2]], 'headers' => $headers];
		};

		$result = $this->pager()->follow(
			paginate: ['mode' => 'linkHeader'],
			first: ['body' => [['id' => 1]], 'headers' => $headers],
			request: $this->request(),
			fetch: $fetch
		);

		$this->assertSame(1, $fetched);
		$this->assertFalse($result['pagination']['complete']);
		$this->assertSame('repeated_page', $result['pagination']['failureReason']);
		$this->assertSame([['id' => 1], ['id' => 2]], $result['body']);
	}//end testARepeatedPageRequestStopsTheWalk()

	/**
	 * A next link that points at another host is not followed.
	 *
	 * @return void
	 */
	public function testANextLinkToAnotherHostIsNotFollowed(): void {
		$fetch = function (): array {
			$this->fail('A link off the source origin must not be fetched.');
		};

		$result = $this->pager()->follow(
			paginate: ['mode' => 'linkHeader'],
			first: ['body' => [['id' => 1]], 'headers' => ['Link' => '<https://evil.example/api/items?cursor=a>; rel="next"']],
			request: $this->request(),
			fetch: $fetch
		);

		$this->assertFalse($result['pagination']['complete']);
		$this->assertSame('next_page_off_origin', $result['pagination']['failureReason']);
		$this->assertSame(1, $result['pagination']['pages']);
	}//end testANextLinkToAnotherHostIsNotFollowed()

	/**
	 * The paginate setting needs one of the known modes.
	 *
	 * @return void
	 */
	public function testAConfigWithoutAKnownModeIsRefused(): void {
		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnCallback(static fn (string $text, array $params=[]): string => vsprintf($text, $params));

		$this->expectException(UnexpectedValueException::class);
		$this->expectExceptionMessage('needs a "mode"');
		SourceCallPager::assertConfig(paginate: ['mode' => 'cursorish'], l10n: $l10n);
	}//end testAConfigWithoutAKnownModeIsRefused()

	/**
	 * A maxPages or pageSize below one is refused, naming the key.
	 *
	 * @return void
	 */
	public function testAPageSizeBelowOneIsRefused(): void {
		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnCallback(static fn (string $text, array $params=[]): string => vsprintf($text, $params));

		$this->expectException(UnexpectedValueException::class);
		$this->expectExceptionMessage('The paginate "pageSize" must be a whole number of at least 1.');
		SourceCallPager::assertConfig(paginate: ['mode' => 'offset', 'pageSize' => 0], l10n: $l10n);
	}//end testAPageSizeBelowOneIsRefused()

	/**
	 * Every known mode with sane limits passes the config check.
	 *
	 * @return void
	 */
	public function testEveryKnownModeWithValidLimitsPasses(): void {
		$l10n = $this->createMock(IL10N::class);

		foreach (SourceCallPager::MODES as $mode) {
			SourceCallPager::assertConfig(paginate: ['mode' => $mode, 'maxPages' => 5, 'pageSize' => 10], l10n: $l10n);
		}

		$this->addToAssertionCount(1);
	}//end testEveryKnownModeWithValidLimitsPasses()
}//end class
