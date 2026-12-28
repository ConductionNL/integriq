<?php

/**
 * PageNavigation and IncrementalCursor: the pure rules behind body-token, Link-header and next-link paging, and the cursor.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service\Synchronization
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
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\Synchronization;

use InvalidArgumentException;
use OCA\Integriq\Service\Synchronization\IncrementalCursor;
use OCA\Integriq\Service\Synchronization\PageNavigation;
use PHPUnit\Framework\TestCase;

/**
 * @covers \OCA\Integriq\Service\Synchronization\PageNavigation
 * @covers \OCA\Integriq\Service\Synchronization\IncrementalCursor
 */
class PageNavigationTest extends TestCase {

	/**
	 * The mode is read in any case; `nextPath` alone means next-link paging.
	 *
	 * @return void
	 */
	public function testTheMode(): void {
		$this->assertSame('bodytoken', PageNavigation::mode(sourceConfig: ['paginationMode' => 'bodyToken']));
		$this->assertSame('nextlink', PageNavigation::mode(sourceConfig: ['nextPath' => 'metadata.next']));
		$this->assertSame('offset', PageNavigation::mode(sourceConfig: ['paginationMode' => 'offset', 'nextPath' => 'x']));
		$this->assertTrue(PageNavigation::isSequential(sourceConfig: ['paginationMode' => 'linkHeader']));
		$this->assertFalse(PageNavigation::isSequential(sourceConfig: ['paginationMode' => 'offset']));
		$this->assertFalse(PageNavigation::isSequential(sourceConfig: []));
	}//end testTheMode()

	/**
	 * `cursorHeader` alone means cursor-header paging, which is read one page at a time.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/sync-cursor-header-pagination/specs/synchronization-engine/spec.md#requirement-a-synchronization-follows-a-next-page-cursor-from-a-response-header
	 */
	public function testCursorHeaderMode(): void {
		$this->assertSame('cursorheader', PageNavigation::mode(sourceConfig: ['cursorHeader' => 'X-Next-Cursor']));
		$this->assertSame('cursorheader', PageNavigation::mode(sourceConfig: ['paginationMode' => 'cursorHeader']));
		$this->assertSame('offset', PageNavigation::mode(sourceConfig: ['paginationMode' => 'offset', 'cursorHeader' => 'X-Next-Cursor']));
		$this->assertTrue(PageNavigation::isSequential(sourceConfig: ['cursorHeader' => 'X-Next-Cursor']));
	}//end testCursorHeaderMode()

	/**
	 * The next request sends the header's cursor as the query parameter; has-more false or absent ends the read.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/sync-cursor-header-pagination/specs/synchronization-engine/spec.md#requirement-a-synchronization-follows-a-next-page-cursor-from-a-response-header
	 */
	public function testTheCursorHeaderIsFollowed(): void {
		$sourceConfig = ['cursorHeader' => 'X-Next-Cursor', 'cursorParameter' => 'cursor', 'hasMoreHeader' => 'X-Has-More'];

		$this->assertSame('c-2', PageNavigation::nextHeaderCursor(headers: ['x-next-cursor' => ['c-2'], 'X-Has-More' => 'true'], sourceConfig: $sourceConfig));
		$this->assertNull(PageNavigation::nextHeaderCursor(headers: ['X-Next-Cursor' => 'c-2', 'X-Has-More' => 'false'], sourceConfig: $sourceConfig));
		$this->assertNull(PageNavigation::nextHeaderCursor(headers: ['X-Next-Cursor' => 'c-2'], sourceConfig: $sourceConfig));
		$this->assertNull(PageNavigation::nextHeaderCursor(headers: ['X-Has-More' => 'true'], sourceConfig: $sourceConfig));

		// Without a has-more header, a missing or empty cursor ends the read.
		$this->assertSame('c-3', PageNavigation::nextHeaderCursor(headers: ['X-Next-Cursor' => 'c-3'], sourceConfig: ['cursorHeader' => 'X-Next-Cursor']));
		$this->assertNull(PageNavigation::nextHeaderCursor(headers: ['X-Next-Cursor' => ''], sourceConfig: ['cursorHeader' => 'X-Next-Cursor']));

		$config = PageNavigation::withCursor(config: ['query' => ['council' => 'a']], sourceConfig: $sourceConfig, cursor: 'c-2');
		$this->assertSame(['council' => 'a', 'cursor' => 'c-2'], $config['query']);
		$this->assertNull(PageNavigation::withCursor(config: $config, sourceConfig: $sourceConfig, cursor: 'c-2'), 'a repeated cursor ends the read');
		$this->assertSame(['after' => 'c-9'], PageNavigation::withCursor(config: [], sourceConfig: ['cursorParameter' => 'after'], cursor: 'c-9')['query']);
		$this->assertSame(['cursor' => 'c-9'], PageNavigation::withCursor(config: [], sourceConfig: [], cursor: 'c-9')['query']);

		// A resumed position goes through withToken, which writes a cursor where the mode wants it.
		$this->assertSame(['cursor' => 'c-5'], PageNavigation::withToken(config: [], sourceConfig: $sourceConfig, token: 'c-5')['query']);
	}//end testTheCursorHeaderIsFollowed()

	/**
	 * A repeated token ends the read rather than loop; a token can go into a JSON body.
	 *
	 * @return void
	 */
	public function testBodyTokenEdges(): void {
		$this->assertNull(PageNavigation::bodyTokenConfig(result: ['nextPageToken' => 't'], sourceConfig: [], config: ['query' => ['nextPageToken' => 't']]));
		$this->assertNull(PageNavigation::bodyTokenConfig(result: ['nextPageToken' => ['x']], sourceConfig: [], config: []));
		$this->assertNull(PageNavigation::bodyTokenConfig(result: ['nextPageToken' => 't', 'done' => true], sourceConfig: ['lastPagePath' => 'done'], config: []));

		$body = PageNavigation::bodyTokenConfig(
			result: ['nextPageToken' => 't-2'],
			sourceConfig: ['paginationIn' => 'body'],
			config: ['body' => json_encode(['jql' => 'x', 'maxResults' => 50])]
		);
		$this->assertSame(['jql' => 'x', 'maxResults' => 50, 'nextPageToken' => 't-2'], json_decode($body['body'], true));

		$json = PageNavigation::bodyTokenConfig(result: ['nextPageToken' => 't-2'], sourceConfig: ['paginationIn' => 'body', 'pageTokenParam' => 'page.token'], config: ['json' => ['q' => 1]]);
		$this->assertSame(['q' => 1, 'page' => ['token' => 't-2']], $json['json']);
		$this->assertNull(PageNavigation::bodyTokenConfig(result: ['nextPageToken' => 't-2'], sourceConfig: ['paginationIn' => 'body'], config: ['json' => ['nextPageToken' => 't-2']]));
		$this->assertSame(['nextPageToken' => 't-2'], json_decode(PageNavigation::bodyTokenConfig(result: ['nextPageToken' => 't-2'], sourceConfig: ['paginationIn' => 'body'], config: [])['body'], true));
	}//end testBodyTokenEdges()

	/**
	 * The `rel="next"` link among several, in any header casing and value shape.
	 *
	 * @return void
	 */
	public function testLinkHeaderNext(): void {
		$this->assertSame('/b?page=2', PageNavigation::linkHeaderNext(headers: ['LINK' => '</a>; rel="prev", </b?page=2>; rel="next"']));
		$this->assertSame('/c', PageNavigation::linkHeaderNext(headers: ['link' => ['</c>; rel="next last"']]));
		$this->assertSame('/d', PageNavigation::linkHeaderNext(headers: ['Link' => '</d>; title="x"; rel=next']));
		$this->assertNull(PageNavigation::linkHeaderNext(headers: ['Link' => '</a>; rel="last"', 'X-Other' => '</z>; rel="next"']));
		$this->assertNull(PageNavigation::linkHeaderNext(headers: ['Link' => 'garbage']));
	}//end testLinkHeaderNext()

	/**
	 * The next link in the body: at nextPath, else `next` or `@odata.nextLink`.
	 *
	 * @return void
	 */
	public function testNextLinkInBody(): void {
		$this->assertSame('/n', PageNavigation::nextLinkInBody(body: ['metadata' => ['next' => '/n'], 'next' => '/other'], sourceConfig: ['nextPath' => 'metadata.next']));
		$this->assertSame('/o', PageNavigation::nextLinkInBody(body: ['@odata.nextLink' => '/o'], sourceConfig: []));
		$this->assertNull(PageNavigation::nextLinkInBody(body: ['next' => ''], sourceConfig: []));
	}//end testNextLinkInBody()

	/**
	 * A non-date cursor passes through even with an overlap; an unreadable overlap is refused.
	 *
	 * @return void
	 */
	public function testTheCursor(): void {
		$token = new IncrementalCursor(watermark: '10042', sourceConfig: ['cursorOverlap' => 'PT5M']);
		$this->assertSame(['cursor' => '10042', 'cursorDate' => null], $token->templateValues());

		$date = new IncrementalCursor(watermark: '2026-12-21T10:00:00Z', sourceConfig: []);
		$this->assertSame('2026-12-21T10:00:00Z', $date->value);
		$this->assertSame('2026-12-21 10:00', $date->date?->format('Y-m-d H:i'));

		$day = new IncrementalCursor(watermark: '2026-12-21', sourceConfig: ['cursorOverlap' => 'P1D', 'backfillFrom' => '2020-01-01']);
		$this->assertSame('2026-12-20T00:00:00+00:00', $day->value);

		$empty = new IncrementalCursor(watermark: null, sourceConfig: []);
		$this->assertSame(['cursor' => '', 'cursorDate' => null], $empty->templateValues());

		$this->expectException(InvalidArgumentException::class);
		new IncrementalCursor(watermark: '2026-12-21', sourceConfig: ['cursorOverlap' => '5 minutes']);
	}//end testTheCursor()
}//end class
