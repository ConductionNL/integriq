<?php

/**
 * Tests for the paged read of ObjectEndpointHandler::index.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service\Objecten
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 * @link https://conduction.nl
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\Objecten;

use OCA\Integriq\Service\Objecten\NarrowedObjectReads;
use OCA\Integriq\Service\Objecten\ObjectEndpointHandler;
use OCA\Integriq\Service\Objecten\ObjectRecordTranslator;
use OCA\Integriq\Service\Objecten\ObjecttypeRegistry;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * A list with nothing to narrow in PHP, and an ordering OpenRegister can apply if any, reads one page
 * and the total from OpenRegister, and answers exactly what the full read answers.
 *
 * @spec openspec/specs/objecten-api-facade/spec.md#requirement-the-objecten-api-reads-objects-in-the-standards-shape-req-oaf-003
 */
class ObjectEndpointPagedReadTest extends TestCase {

	/**
	 * Every read, in order.
	 *
	 * @var array<int, array<int, mixed>>
	 */
	private array $reads = [];

	/**
	 * The objects alice may read, in OpenRegister's order.
	 *
	 * @param string $principal The principal.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	private function objectsFor(string $principal): array {
		if ($principal !== 'alice') {
			return [];
		}

		$objects = [];
		for ($i = 1; $i <= 7; $i++) {
			$objects[] = [
				'@self' => ['id' => 'm-' . $i, 'created' => '2026-01-0' . $i . 'T03:04:05+00:00', 'version' => 2],
				'naam' => 'Melding ' . (8 - $i),
				'prio' => (string)$i,
			];
		}

		return $objects;
	}//end objectsFor()

	/**
	 * A handler with a full read, and a page read over the same objects unless told otherwise.
	 *
	 * @param callable|null|false $pageRead The page read; null builds one over the fixture, false leaves it out.
	 *
	 * @return ObjectEndpointHandler
	 */
	private function handler(callable|null|false $pageRead = null): ObjectEndpointHandler {
		$registry = new ObjecttypeRegistry();
		$registry->load([['uuid' => 'aaa', 'name' => 'melding', 'register' => 'meldingen', 'schema' => 'melding']]);
		if ($pageRead === null) {
			$pageRead = function (string $register, string $schema, string $principal, array $window): array {
				$this->reads[] = ['page', $register, $schema, $principal, $window];
				$all = $this->sortedLikeOpenRegister(objects: $this->objectsFor(principal: $principal), sort: ($window['sort'] ?? []));
				return ['objects' => array_slice($all, $window['offset'], $window['limit']), 'total' => count($all)];
			};
		}

		return new ObjectEndpointHandler(
			objecttypes: $registry,
			translator: new ObjectRecordTranslator(),
			objectRead: function (string $register, string $schema, string $principal): array {
				$this->reads[] = ['full', $register, $schema, $principal];
				return $this->objectsFor(principal: $principal);
			},
			narrowed: new NarrowedObjectReads(page: $this->pageReadOrNone(pageRead: $pageRead))
		);
	}//end handler()

	/**
	 * The fixture in the order OpenRegister answers for a sort: the field, ties in the default order.
	 *
	 * The fixture's values are one case and one width, so the database order
	 * and the byte order are the same here.
	 *
	 * @param array<int, array<string, mixed>> $objects The objects, in the default order.
	 * @param array<string, string>            $sort    One field and its direction, or none.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	private function sortedLikeOpenRegister(array $objects, array $sort): array {
		foreach ($sort as $field => $direction) {
			usort(
				$objects,
				static function (array $a, array $b) use ($field, $direction): int {
					$compared = strcmp((string)($a[$field] ?? ''), (string)($b[$field] ?? ''));
					if ($direction === 'DESC') {
						return -$compared;
					}

					return $compared;
				}
			);
		}

		return $objects;
	}//end sortedLikeOpenRegister()

	/**
	 * The page read to wire, or none.
	 *
	 * @param callable|false $pageRead The page read, or false for none.
	 *
	 * @return \Closure|null The page read.
	 */
	private function pageReadOrNone(callable|false $pageRead): ?\Closure {
		if ($pageRead === false) {
			return null;
		}

		return \Closure::fromCallable(callback: $pageRead);
	}//end pageReadOrNone()

	/**
	 * Every list a counterparty pages through without filters.
	 *
	 * @return array<string, array{0: array<string, mixed>, 1: string}>
	 */
	public static function plainLists(): array {
		return [
			'default page' => [['type' => 'aaa'], 'alice'],
			'page one of three' => [['type' => 'aaa', 'pageSize' => 3], 'alice'],
			'page two of three' => [['type' => 'aaa', 'pageSize' => '3', 'page' => '2'], 'alice'],
			'last page' => [['type' => 'aaa', 'pageSize' => 3, 'page' => 3], 'alice'],
			'ends at the total' => [['type' => 'aaa', 'pageSize' => 7, 'page' => 1], 'alice'],
			'past the end' => [['type' => 'aaa', 'pageSize' => 2, 'page' => 9], 'alice'],
			'page size zero and page zero' => [['type' => 'aaa', 'pageSize' => 0, 'page' => 0], 'alice'],
			'page size too large' => [['type' => 'aaa', 'pageSize' => 9999], 'alice'],
			'blank filters' => [['type' => 'aaa', 'data_attrs' => ' ', 'date' => '', 'ordering' => ' '], 'alice'],
			'nothing readable' => [['type' => 'aaa'], 'bob'],
		];
	}//end plainLists()

	/**
	 * A list without filters reads one page and answers what the full read answers.
	 *
	 * @param array<string, mixed> $query     The query.
	 * @param string               $principal The principal.
	 *
	 * @return void
	 */
	#[DataProvider('plainLists')]
	public function testAPlainListReadsOnePageAndAnswersWhatTheFullReadAnswers(array $query, string $principal): void {
		$expected = $this->handler(pageRead: false)->index($query, 'https://example.test', $principal);
		$this->reads = [];

		$actual = $this->handler()->index($query, 'https://example.test', $principal);

		$this->assertSame(expected: $expected, actual: $actual);
		$this->assertCount(expectedCount: 1, haystack: $this->reads);
		$this->assertSame(expected: 'page', actual: $this->reads[0][0]);
		$this->assertSame(expected: ['meldingen', 'melding', $principal], actual: array_slice($this->reads[0], 1, 3));
	}//end testAPlainListReadsOnePageAndAnswersWhatTheFullReadAnswers()

	/**
	 * The window is the page's size and offset.
	 *
	 * @return void
	 */
	public function testTheWindowIsThePagesSizeAndOffset(): void {
		$this->handler()->index(['type' => 'aaa', 'pageSize' => 20, 'page' => 3], '', 'alice');

		$this->assertSame(expected: [['page', 'meldingen', 'melding', 'alice', ['limit' => 20, 'offset' => 40]]], actual: $this->reads);
	}//end testTheWindowIsThePagesSizeAndOffset()

	/**
	 * Lists that narrow or reorder in PHP.
	 *
	 * @return array<string, array{0: array<string, mixed>}>
	 */
	public static function filteredLists(): array {
		return [
			'data_attrs' => [['type' => 'aaa', 'data_attrs' => 'prio__gt__2']],
			'date' => [['type' => 'aaa', 'date' => '2026-01-02']],
			'registration date' => [['type' => 'aaa', 'registrationDate' => '2026-01-03']],
			'ordering with data_attrs' => [['type' => 'aaa', 'ordering' => 'naam', 'data_attrs' => 'prio__gt__2']],
			'ordering on a metadata column' => [['type' => 'aaa', 'ordering' => '_created']],
			'ordering on @self' => [['type' => 'aaa', 'ordering' => '@self.created']],
			'ordering on a field the data never carries' => [['type' => 'aaa', 'ordering' => '-owner']],
			'ordering on a path' => [['type' => 'aaa', 'ordering' => 'adres.straat']],
		];
	}//end filteredLists()

	/**
	 * A filtered or ordered list keeps the full read.
	 *
	 * @param array<string, mixed> $query The query.
	 *
	 * @return void
	 */
	#[DataProvider('filteredLists')]
	public function testAFilteredOrOrderedListKeepsTheFullRead(array $query): void {
		$expected = $this->handler(pageRead: false)->index($query, 'https://example.test', 'alice');
		$this->reads = [];

		$actual = $this->handler()->index($query, 'https://example.test', 'alice');

		$this->assertSame(expected: $expected, actual: $actual);
		$this->assertSame(expected: [['full', 'meldingen', 'melding', 'alice']], actual: $this->reads);
	}//end testAFilteredOrOrderedListKeepsTheFullRead()

	/**
	 * Orderings OpenRegister applies in the database.
	 *
	 * @return array<string, array{0: array<string, mixed>, 1: array<string, string>}>
	 */
	public static function pushedOrderings(): array {
		return [
			'ascending' => [['type' => 'aaa', 'ordering' => 'naam'], ['naam' => 'ASC']],
			'descending, page two' => [['type' => 'aaa', 'ordering' => '-prio', 'pageSize' => 2, 'page' => 2], ['prio' => 'DESC']],
			'padded' => [['type' => 'aaa', 'ordering' => ' prio '], ['prio' => 'ASC']],
			'a field no object carries' => [['type' => 'aaa', 'ordering' => 'kleur', 'pageSize' => 3], ['kleur' => 'ASC']],
		];
	}//end pushedOrderings()

	/**
	 * An ordered list reads one ordered page and answers what the full read answers.
	 *
	 * @param array<string, mixed>  $query The query.
	 * @param array<string, string> $sort  The sort OpenRegister is asked for.
	 *
	 * @return void
	 */
	#[DataProvider('pushedOrderings')]
	public function testAnOrderedListReadsOneOrderedPageAndAnswersWhatTheFullReadAnswers(array $query, array $sort): void {
		$expected = $this->handler(pageRead: false)->index($query, 'https://example.test', 'alice');
		$this->reads = [];

		$actual = $this->handler()->index($query, 'https://example.test', 'alice');

		$this->assertSame(expected: $expected, actual: $actual);
		$this->assertCount(expectedCount: 1, haystack: $this->reads);
		$this->assertSame(expected: 'page', actual: $this->reads[0][0]);
		$this->assertSame(expected: $sort, actual: $this->reads[0][4]['sort']);
	}//end testAnOrderedListReadsOneOrderedPageAndAnswersWhatTheFullReadAnswers()

	/**
	 * Page reads that cannot be used.
	 *
	 * @return array<string, array{0: callable}>
	 */
	public static function failingPageReads(): array {
		return [
			'throws' => [static function (): array {
				throw new RuntimeException('register down');
			}],
			'not an array' => [static fn (): mixed => 'nope'],
			'no total' => [static fn (): array => ['objects' => []]],
			'total not a number' => [static fn (): array => ['objects' => [], 'total' => '7']],
			'objects not a list' => [static fn (): array => ['objects' => 'x', 'total' => 7]],
		];
	}//end failingPageReads()

	/**
	 * A page read that fails falls back to the full read.
	 *
	 * @param callable $pageRead The failing page read.
	 *
	 * @return void
	 */
	#[DataProvider('failingPageReads')]
	public function testAFailedPageReadFallsBackToTheFullRead(callable $pageRead): void {
		$query = ['type' => 'aaa', 'pageSize' => 3, 'page' => 2];
		$expected = $this->handler(pageRead: false)->index($query, 'https://example.test', 'alice');
		$this->reads = [];

		$actual = $this->handler(pageRead: $pageRead)->index($query, 'https://example.test', 'alice');

		$this->assertSame(expected: $expected, actual: $actual);
		$this->assertSame(expected: [['full', 'meldingen', 'melding', 'alice']], actual: $this->reads);
	}//end testAFailedPageReadFallsBackToTheFullRead()

	/**
	 * Entries of a page that are not rows are dropped.
	 *
	 * @return void
	 */
	public function testNonRowsInThePageAreDropped(): void {
		$handler = $this->handler(pageRead: static fn (): array => ['objects' => ['x', ['@self' => ['id' => 'm-1'], 'naam' => 'A']], 'total' => 2]);

		$body = $handler->index(['type' => 'aaa'], '', 'alice')['body'];

		$this->assertSame(expected: 2, actual: $body['count']);
		$this->assertCount(expectedCount: 1, haystack: $body['results']);
	}//end testNonRowsInThePageAreDropped()
}//end class
