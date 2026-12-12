<?php

/**
 * Integriq — the OData query options a declared feed accepts.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service\Feed
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * @link https://www.integriq.nl
 *
 * @spec openspec/changes/gateway-declared-data-feeds/specs/declared-data-feeds/spec.md#requirement-a-feed-answers-only-its-declared-fields-page-by-page-req-ddf-002
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\Feed;

use OCA\Integriq\Service\Feed\FeedQueryOptions;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\JSONResponse;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * FeedQueryOptions::parse() and ::filter() on their own.
 */
#[CoversClass(FeedQueryOptions::class)]
class FeedQueryOptionsTest extends TestCase {

	/**
	 * A feed with a page size of 100.
	 *
	 * @var array<string, mixed>
	 */
	private const FEED = [
		'fields' => ['id', 'amount', 'period'],
		'scope' => ['parameter' => 'adm', 'field' => 'administrationId'],
		'pageSize' => 100,
	];

	/**
	 * The parser under test.
	 *
	 * @var FeedQueryOptions
	 */
	private FeedQueryOptions $options;

	/**
	 * Build the parser.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();
		$this->options = new FeedQueryOptions();
	}//end setUp()

	/**
	 * Without options: the page size, no skip, every declared field, no filter.
	 *
	 * @return void
	 */
	public function testDefaults(): void {
		$this->assertSame(
			['top' => 100, 'skip' => 0, 'select' => ['id', 'amount', 'period'], 'filters' => []],
			$this->options->parse(feed: self::FEED, query: ['adm' => 'voorbeeld'])
		);
	}//end testDefaults()

	/**
	 * A feed without a page size pages by one; $top is capped at the page size.
	 *
	 * @return void
	 */
	public function testTopIsCappedAndPageSizeDefaultsToOne(): void {
		$this->assertSame(1, $this->options->parse(feed: ['fields' => ['id']], query: ['$top' => '50'])['top']);
		$this->assertSame(1, $this->options->parse(feed: ['fields' => ['id'], 'pageSize' => 0], query: [])['top']);
		$this->assertSame(40, $this->options->parse(feed: self::FEED, query: ['$top' => 40])['top']);
		$this->assertSame(100, $this->options->parse(feed: self::FEED, query: ['$top' => '500'])['top']);
	}//end testTopIsCappedAndPageSizeDefaultsToOne()

	/**
	 * $select trims, de-duplicates and keeps the asked order; a blank one means every field.
	 *
	 * @return void
	 */
	public function testSelectAndFilter(): void {
		$parsed = $this->options->parse(
			feed: self::FEED,
			query: ['$top' => '10', '$skip' => '30', '$select' => ' amount , id,amount', '$filter' => "period eq '2026-01' AND administrationId eq 'x'"]
		);

		$this->assertSame(
			['top' => 10, 'skip' => 30, 'select' => ['amount', 'id'], 'filters' => ['period' => '2026-01', 'administrationId' => 'x']],
			$parsed
		);
		$this->assertSame(['id', 'amount', 'period'], $this->options->parse(feed: self::FEED, query: ['$select' => '  '])['select']);
	}//end testSelectAndFilter()

	/**
	 * Each $filter literal keeps its type.
	 *
	 * @return void
	 */
	public function testFilterLiterals(): void {
		$this->assertSame(
			['id' => "O'Brien", 'amount' => -12, 'period' => 1.25],
			$this->options->filter(feed: self::FEED, value: "id eq 'O''Brien' and amount eq -12 and period eq 1.25")
		);
		$this->assertSame(['id' => true, 'amount' => false], $this->options->filter(feed: self::FEED, value: 'id eq true and amount eq false'));
		$this->assertSame(['id' => ''], $this->options->filter(feed: self::FEED, value: "id eq ''"));
		$this->assertSame([], $this->options->filter(feed: self::FEED, value: null));
		$this->assertSame([], $this->options->filter(feed: self::FEED, value: ' '));
	}//end testFilterLiterals()

	/**
	 * Query option sets the feed refuses, and what the message says.
	 *
	 * @return array<string, array{array<string, mixed>, string}>
	 */
	public static function refused(): array {
		return [
			'unknown option' => [['$orderby' => 'id'], '$orderby is not supported by this feed.'],
			'another scope parameter' => [['administrationId' => 'x'], 'administrationId is not supported by this feed.'],
			'non-numeric $top' => [['$top' => 'ten'], '$top and $skip are whole numbers; $top is at least 1.'],
			'zero $top' => [['$top' => '0'], '$top and $skip are whole numbers; $top is at least 1.'],
			'negative int $skip' => [['$skip' => -1], '$top and $skip are whole numbers; $top is at least 1.'],
			'float $skip' => [['$skip' => 1.5], '$top and $skip are whole numbers; $top is at least 1.'],
			'undeclared $select' => [['$select' => 'id,iban'], '$select names iban, which this feed does not declare.'],
			'undeclared $filter' => [['$filter' => "iban eq 'x'"], '$filter names iban, which this feed does not declare.'],
			'unsupported operator' => [['$filter' => "id eq 'a' and amount gt 5"], '$filter supports only "field eq value" joined by "and"; "amount gt 5" is not supported.'],
		];
	}//end refused()

	/**
	 * Each refusal is a 400 `not_supported` with its message.
	 *
	 * @param array<string, mixed> $query   The query.
	 * @param string               $message The message.
	 *
	 * @return void
	 */
	#[DataProvider('refused')]
	public function testRefusals(array $query, string $message): void {
		$response = $this->options->parse(feed: self::FEED, query: $query);

		$this->assertInstanceOf(JSONResponse::class, $response);
		$this->assertSame(Http::STATUS_BAD_REQUEST, $response->getStatus());
		$this->assertSame(['error' => 'not_supported', 'message' => $message], $response->getData());
	}//end testRefusals()

	/**
	 * Without a declared scope, a scope parameter is not accepted, and the filter may name only fields.
	 *
	 * @return void
	 */
	public function testAFeedWithoutScope(): void {
		$feed = ['fields' => ['id'], 'pageSize' => 5];
		$this->assertInstanceOf(JSONResponse::class, $this->options->parse(feed: $feed, query: ['adm' => 'x']));
		$this->assertSame(['id' => 'a'], $this->options->filter(feed: $feed, value: "id eq 'a'"));
		$this->assertInstanceOf(JSONResponse::class, $this->options->filter(feed: [], value: "id eq 'a'"));
	}//end testAFeedWithoutScope()
}//end class
