<?php

/**
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Twig\Format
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

namespace OCA\Integriq\Tests\Unit\Twig\Format;

use OCA\Integriq\Twig\Format\MarkdownInline;
use OCA\Integriq\Twig\Format\MarkdownTable;
use PHPUnit\Framework\TestCase;

/**
 * A Markdown pipe table becomes an ADF table: the first row as header cells, the rest as cells.
 *
 * @covers \OCA\Integriq\Twig\Format\MarkdownTable
 *
 * @spec openspec/specs/flow-sync-steps/spec.md#requirement-mappings-convert-between-document-formats-req-fss-002
 */
class MarkdownTableTest extends TestCase {

	/**
	 * The table parser under test.
	 *
	 * @var MarkdownTable
	 */
	private MarkdownTable $table;

	/**
	 * Builds the parser over the real inline reader.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		$this->table = new MarkdownTable(inline: new MarkdownInline());
	}//end setUp()

	/**
	 * A row followed by a separator row starts a table.
	 *
	 * @return void
	 */
	public function testARowAndASeparatorStartATable(): void {
		self::assertSame(expected: true, actual: $this->table->starts(lines: ['| a | b |', '| --- | --- |'], pos: 0));
		self::assertSame(expected: true, actual: $this->table->starts(lines: ['| a | b |', '|:---:|---:|'], pos: 0));
		self::assertSame(expected: true, actual: $this->table->starts(lines: ['text', '| a |', '| --- |'], pos: 1));
	}//end testARowAndASeparatorStartATable()

	/**
	 * Anything else is not a table: no leading pipe, no next line, or no separator.
	 *
	 * @return void
	 */
	public function testALineWithoutASeparatorBelowItIsNoTable(): void {
		self::assertSame(expected: false, actual: $this->table->starts(lines: ['a | b', '--- | ---'], pos: 0));
		self::assertSame(expected: false, actual: $this->table->starts(lines: ['| a | b |'], pos: 0));
		self::assertSame(expected: false, actual: $this->table->starts(lines: ['| a | b |', '| c | d |'], pos: 0));
		self::assertSame(expected: false, actual: $this->table->starts(lines: ['| a | b |', '| -- | -- |'], pos: 0));
	}//end testALineWithoutASeparatorBelowItIsNoTable()

	/**
	 * The first row is the header, the rows below are cells, and the next position follows the last row.
	 *
	 * @return void
	 */
	public function testTheFirstRowIsTheHeaderAndTheRestAreCells(): void {
		$lines = ['| Name | Age |', '| --- | --- |', '| Ann | 30 |', '| Bob | 41 |', '', 'after'];

		[$node, $next] = $this->table->read(lines: $lines, pos: 0);

		self::assertSame(expected: 'table', actual: $node['type']);
		self::assertCount(expectedCount: 3, haystack: $node['content']);
		self::assertSame(expected: 4, actual: $next);
		self::assertSame(expected: ['tableHeader', 'tableHeader'], actual: $this->cellTypes(row: $node['content'][0]));
		self::assertSame(expected: ['tableCell', 'tableCell'], actual: $this->cellTypes(row: $node['content'][1]));
		self::assertSame(expected: ['Name', 'Age'], actual: $this->cellTexts(row: $node['content'][0]));
		self::assertSame(expected: ['Bob', '41'], actual: $this->cellTexts(row: $node['content'][2]));
	}//end testTheFirstRowIsTheHeaderAndTheRestAreCells()

	/**
	 * A table that ends the document leaves the position at the line count.
	 *
	 * @return void
	 */
	public function testATableAtTheEndConsumesEveryLine(): void {
		[$node, $next] = $this->table->read(lines: ['| a |', '| --- |', '| b |'], pos: 0);

		self::assertSame(expected: 3, actual: $next);
		self::assertCount(expectedCount: 2, haystack: $node['content']);
	}//end testATableAtTheEndConsumesEveryLine()

	/**
	 * An escaped pipe stays inside its cell, unescaped by the inline reader; a row without a closing pipe still reads.
	 *
	 * @return void
	 */
	public function testAnEscapedPipeStaysInItsCell(): void {
		[$node] = $this->table->read(lines: ['| a \| b | c', '| --- | --- |'], pos: 0);

		self::assertSame(expected: ['a | b', 'c'], actual: $this->cellTexts(row: $node['content'][0]));
	}//end testAnEscapedPipeStaysInItsCell()

	/**
	 * The cell types of a row.
	 *
	 * @param array<string,mixed> $row The row.
	 *
	 * @return array<int,string> The types.
	 */
	private function cellTypes(array $row): array {
		return array_map(static fn (array $cell): string => $cell['type'], $row['content']);
	}//end cellTypes()

	/**
	 * The text of each cell of a row, its inline nodes joined.
	 *
	 * @param array<string,mixed> $row The row.
	 *
	 * @return array<int,string> The texts.
	 */
	private function cellTexts(array $row): array {
		$text = static fn (array $node): string => (string)($node['text'] ?? '');

		return array_map(
			static fn (array $cell): string => implode('', array_map($text, $cell['content'][0]['content'])),
			$row['content']
		);
	}//end cellTexts()
}//end class
