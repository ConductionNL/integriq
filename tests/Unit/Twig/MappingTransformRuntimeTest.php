<?php

/**
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Twig
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git_id>
 *
 * @link https://www.Integriq.nl
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Twig;

use InvalidArgumentException;
use OCA\Integriq\Tests\Support\OpenRegisterMappingEngine;
use OCA\Integriq\Twig\MappingTransformRuntime;
use PHPUnit\Framework\TestCase;

/**
 * The pure mapping functions: convertFormat, textChunks, splitQuantity, sortBy and dedupeConsecutive.
 */
final class MappingTransformRuntimeTest extends TestCase {

	/**
	 * A 2,500 character text in size 990 gives three labelled parts within the size.
	 *
	 * @return void
	 */
	public function testALongTextBecomesLabelledParts(): void {
		$text  = rtrim(str_repeat('Synthetic words for a long comment. ', 70));
		$parts = (new MappingTransformRuntime())->textChunks(text: substr($text, 0, 2500), size: 990);

		$this->assertCount(3, $parts);
		foreach ($parts as $index => $part) {
			$label = '(' . ($index + 1) . '/3) ';
			$this->assertStringStartsWith($label, $part);
			$this->assertLessThanOrEqual(990, mb_strlen(substr($part, strlen($label))));
		}
	}//end testALongTextBecomesLabelledParts()

	/**
	 * A part breaks at the last newline or space past half the size, else hard at the size.
	 *
	 * @return void
	 */
	public function testWhereAPartBreaks(): void {
		$runtime = new MappingTransformRuntime();

		$this->assertSame(['(1/2) aaaa bbb', '(2/2) cc'], $runtime->textChunks(text: 'aaaa bbb cc', size: 9));
		$this->assertSame(['(1/2) aaaa', '(2/2) bbbbbbb'], $runtime->textChunks(text: "aaaa\nbbbbbbb", size: 9));
		$this->assertSame(['1:abcd', '2:efgh', '3:ij'], $runtime->textChunks(text: 'abcdefghij', size: 4, labelFormat: '{n}:'));
		$this->assertSame(['ëëë', 'ëë'], $runtime->textChunks(text: 'ëëëëë', size: 3, labelFormat: ''));
	}//end testWhereAPartBreaks()

	/**
	 * A text that fits comes back as it is, unlabelled.
	 *
	 * @return void
	 */
	public function testAShortTextIsOnePartWithoutLabel(): void {
		$this->assertSame(['kort'], (new MappingTransformRuntime())->textChunks(text: 'kort', size: 990));
		$this->assertSame([''], (new MappingTransformRuntime())->textChunks(text: '', size: 990));
	}//end testAShortTextIsOnePartWithoutLabel()

	/**
	 * A size below one is refused.
	 *
	 * @return void
	 */
	public function testASizeBelowOneIsRefused(): void {
		$this->expectException(InvalidArgumentException::class);
		(new MappingTransformRuntime())->textChunks(text: 'x', size: 0);
	}//end testASizeBelowOneIsRefused()

	/**
	 * Quantities split into ceil(total / cap) parts that add up to the rounded total.
	 *
	 * @return array<string, array{0: float, 1: float, 2: int, 3: float, 4: list<int|float>}>
	 */
	public static function quantities(): array {
		return [
			'under the cap'           => [8.5, 24.0, 2, 0.0, [8.5]],
			'exactly the cap'         => [24.0, 24.0, 2, 0.0, [24]],
			'two equal parts'         => [30.0, 24.0, 2, 0.0, [15, 15]],
			'remainder to the first'  => [50.0, 24.0, 2, 0.0, [16.67, 16.67, 16.66]],
			'rounded to the unit'     => [24.005, 24.0, 2, 0.0, [12.01, 12]],
			'whole units'             => [7.0, 3.0, 0, 0.0, [3, 2, 2]],
			'raised to the minimum'   => [0.001, 24.0, 2, 0.01, [0.01]],
		];
	}//end quantities()

	/**
	 * Each quantity gives its parts.
	 *
	 * @param float       $total    The quantity.
	 * @param float       $cap      The cap.
	 * @param int         $decimals The decimals.
	 * @param float       $minimum  The minimum.
	 * @param list<int|float> $expected The parts.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/flow-sync-steps/spec.md#scenario-a-worklog-over-the-cap-is-split
	 */
	#[\PHPUnit\Framework\Attributes\DataProvider('quantities')]
	public function testAQuantitySplits(float $total, float $cap, int $decimals, float $minimum, array $expected): void {
		$this->assertSame($expected, (new MappingTransformRuntime())->splitQuantity(total: $total, cap: $cap, decimals: $decimals, minimum: $minimum));
	}//end testAQuantitySplits()

	/**
	 * A cap that is not positive is refused.
	 *
	 * @return void
	 */
	public function testANonPositiveCapIsRefused(): void {
		$this->expectException(InvalidArgumentException::class);
		(new MappingTransformRuntime())->splitQuantity(total: 5, cap: 0);
	}//end testANonPositiveCapIsRefused()

	/**
	 * Dates sort across offsets, equal keys keep their order, and desc reverses.
	 *
	 * @return void
	 */
	public function testSortByDateNumberAndValue(): void {
		$runtime = new MappingTransformRuntime();
		$list    = [
			['id' => 'a', 'at' => '2026-01-05T10:00:00.000+0100', 'n' => '10'],
			['id' => 'b', 'at' => '2026-01-05T08:30:00.000+0000', 'n' => 9],
			['id' => 'c', 'at' => 'not a date', 'n' => '9'],
			['id' => 'd', 'at' => '2026-01-05T09:00:00Z', 'n' => 2],
		];

		$this->assertSame(['c', 'b', 'a', 'd'], array_column($runtime->sortBy(list: $list, path: 'at', type: 'date'), 'id'));
		$this->assertSame(['d', 'b', 'c', 'a'], array_column($runtime->sortBy(list: $list, path: 'n', type: 'number'), 'id'));
		$this->assertSame(['d', 'c', 'b', 'a'], array_column($runtime->sortBy(list: $list, path: 'id', direction: 'desc'), 'id'));
		$this->assertSame([1, 2, 3], $runtime->sortBy(list: [3, 1, 2], path: '.'));
		$this->assertSame(['x', 'y'], array_column($runtime->sortBy(list: [['k' => ['v' => 2], 'i' => 'y'], ['k' => ['v' => 1], 'i' => 'x']], path: 'k.v'), 'i'));
	}//end testSortByDateNumberAndValue()

	/**
	 * An unknown compare type is refused.
	 *
	 * @return void
	 */
	public function testSortByRefusesAnUnknownType(): void {
		$this->expectException(InvalidArgumentException::class);
		(new MappingTransformRuntime())->sortBy(list: [], path: 'x', type: 'colour');
	}//end testSortByRefusesAnUnknownType()

	/**
	 * Only a repeat of the item kept just before is dropped.
	 *
	 * @return void
	 */
	public function testDedupeConsecutive(): void {
		$list = [
			['status' => 'new', 'at' => 1],
			['status' => 'new', 'at' => 2],
			['status' => 'open', 'at' => 3],
			['status' => 'new', 'at' => 4],
			['status' => 'new', 'at' => 5],
		];

		$this->assertSame([1, 3, 4], array_column((new MappingTransformRuntime())->dedupeConsecutive(list: $list, path: 'status'), 'at'));
		$this->assertSame(['a', 'b', 'a'], (new MappingTransformRuntime())->dedupeConsecutive(list: ['a', 'a', 'b', 'a'], path: '.'));
		$this->assertSame([], (new MappingTransformRuntime())->dedupeConsecutive(list: [], path: 'status'));
	}//end testDedupeConsecutive()

	/**
	 * A mapping calls the functions by name.
	 *
	 * @return void
	 */
	public function testAMappingCallsThemByName(): void {
		$service = OpenRegisterMappingEngine::mappingService($this);
		$doc     = ['type' => 'doc', 'content' => [['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'Hallo']]]]];

		$mapped = $service->executeMapping(
			mapping: [
				'mapping' => [
					'text'   => "{{ convertFormat(description, 'adf', 'text') }}",
					'parts'  => "{{ textChunks(body, 9)|join('|') }}",
					'hours'  => "{{ splitQuantity(hours, 24)|join(',') }}",
					'order'  => "{{ sortBy(items, 'n', 'number')|column('n')|join(',') }}",
					'states' => "{{ dedupeConsecutive(states, '.')|join(',') }}",
				],
			],
			input: ['description' => $doc, 'body' => 'aaaa bbb cc', 'hours' => 30, 'items' => [['n' => 3], ['n' => 1]], 'states' => ['a', 'a', 'b']]
		);

		$this->assertSame('Hallo', $mapped['text']);
		$this->assertSame('(1/2) aaaa bbb|(2/2) cc', $mapped['parts']);
		$this->assertSame('15,15', $mapped['hours']);
		$this->assertSame('1,3', $mapped['order']);
		$this->assertSame('a,b', $mapped['states']);
	}//end testAMappingCallsThemByName()

	/**
	 * A list result lands in the mapped object as a list, with no encode and cast.
	 *
	 * @return void
	 */
	public function testAListResultLandsAsAList(): void {
		$mapped = OpenRegisterMappingEngine::mappingService($this)->executeMapping(
			mapping: [
				'mapping' => [
					'parts' => '{{ textChunks(body, 9) }}',
					'hours' => '{{ splitQuantity(hours, 24) }}',
					'order' => '{{ structured(sortBy(items, "n", "number")|column("n")) }}',
				],
			],
			input: ['body' => 'aaaa bbb "cc"', 'hours' => 50, 'items' => [['n' => 3], ['n' => 1]]]
		);

		$this->assertSame(expected: ['(1/2) aaaa bbb', '(2/2) "cc"'], actual: $mapped['parts']);
		$this->assertSame(expected: [16.67, 16.67, 16.66], actual: $mapped['hours']);
		$this->assertSame(expected: [1, 3], actual: $mapped['order']);
	}//end testAListResultLandsAsAList()
	/**
	 * contentHash ignores map key order and tells changed content apart.
	 *
	 * @return void
	 */
	public function testContentHashIgnoresKeyOrderAndSeesChanges(): void {
		$runtime = new MappingTransformRuntime();
		$hash    = $runtime->contentHash(value: ['b' => 1, 'a' => ['y' => 'x', 'z' => [2, 1]]]);

		$this->assertSame(expected: $hash, actual: $runtime->contentHash(value: ['a' => ['z' => [2, 1], 'y' => 'x'], 'b' => 1]));
		$this->assertNotSame(expected: $hash, actual: $runtime->contentHash(value: ['b' => 1, 'a' => ['y' => 'x', 'z' => [1, 2]]]));
		$this->assertMatchesRegularExpression(pattern: '/^[0-9a-f]{64}$/', string: $hash);
		$this->assertSame(expected: hash('sha256', '"x"'), actual: $runtime->contentHash(value: 'x'));
	}//end testContentHashIgnoresKeyOrderAndSeesChanges()
}//end class
