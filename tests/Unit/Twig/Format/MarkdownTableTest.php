<?php

/**
 * The Markdown pipe table reader, checked on its own.
 *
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
 * A pipe table is found by its separator row and read as header cells followed by body cells.
 *
 * @covers \OCA\Integriq\Twig\Format\MarkdownTable
 *
 * @spec openspec/specs/flow-sync-steps/spec.md#requirement-mappings-convert-between-document-formats-req-fss-002
 */
class MarkdownTableTest extends TestCase {

	/**
	 * The table reader under test.
	 *
	 * @return MarkdownTable The reader.
	 */
	private function table(): MarkdownTable {
		return new MarkdownTable(inline: new MarkdownInline());
	}//end table()

	/**
	 * The text of every cell of a row.
	 *
	 * @param array<string,mixed> $row The row node.
	 *
	 * @return array<int,string> The cell texts.
	 */
	private static function texts(array $row): array {
		return array_map(
			static fn (array $cell): string => $cell['content'][0]['content'][0]['text'],
			$row['content']
		);
	}//end texts()

	/**
	 * A row followed by a separator row starts a table.
	 *
	 * @return void
	 */
	public function testStartsOnRowThenSeparator(): void {
		$this->assertTrue(condition: $this->table()->starts(lines: ['| a | b |', '|---|:---:|'], pos: 0));
		$this->assertTrue(condition: $this->table()->starts(lines: ['| a |', '| --- |'], pos: 0));
	}//end testStartsOnRowThenSeparator()

	/**
	 * Without a pipe, a separator or a next line there is no table.
	 *
	 * @return void
	 */
	public function testDoesNotStartWithoutSeparator(): void {
		$this->assertFalse(condition: $this->table()->starts(lines: ['| a | b |', '| c | d |'], pos: 0));
		$this->assertFalse(condition: $this->table()->starts(lines: ['a | b', '---|---'], pos: 0));
		$this->assertFalse(condition: $this->table()->starts(lines: ['| a | b |'], pos: 0));
	}//end testDoesNotStartWithoutSeparator()

	/**
	 * The first row is header cells, the rest are cells, and reading stops at the first non-row line.
	 *
	 * @return void
	 */
	public function testReadsHeaderAndBodyRows(): void {
		$lines = ['| a | b |', '|---|---|', '| 1 | 2 |', '| 3 | 4 |', 'after'];

		[$node, $next] = $this->table()->read(lines: $lines, pos: 0);

		$this->assertSame(expected: 'table', actual: $node['type']);
		$this->assertSame(expected: 4, actual: $next);
		$this->assertCount(expectedCount: 3, haystack: $node['content']);
		$this->assertSame(expected: 'tableHeader', actual: $node['content'][0]['content'][0]['type']);
		$this->assertSame(expected: ['a', 'b'], actual: self::texts(row: $node['content'][0]));
		$this->assertSame(expected: 'tableCell', actual: $node['content'][1]['content'][0]['type']);
		$this->assertSame(expected: ['1', '2'], actual: self::texts(row: $node['content'][1]));
		$this->assertSame(expected: ['3', '4'], actual: self::texts(row: $node['content'][2]));
	}//end testReadsHeaderAndBodyRows()

	/**
	 * An escaped pipe stays inside its cell and does not split it.
	 *
	 * @return void
	 */
	public function testEscapedPipeStaysInCell(): void {
		[$node] = $this->table()->read(lines: ['| a \| b | c |', '|---|---|'], pos: 0);

		$this->assertCount(expectedCount: 2, haystack: $node['content'][0]['content']);
		$this->assertSame(expected: 'c', actual: self::texts(row: $node['content'][0])[1]);
		$this->assertStringContainsString(needle: 'b', haystack: self::texts(row: $node['content'][0])[0]);
	}//end testEscapedPipeStaysInCell()
}//end class
