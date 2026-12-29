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
 * A Markdown pipe table read as an ADF table.
 *
 * @spec openspec/specs/flow-sync-steps/spec.md#requirement-mappings-convert-between-document-formats-req-fss-002
 */
class MarkdownTableTest extends TestCase {

	/**
	 * The parser under test.
	 *
	 * @var MarkdownTable
	 */
	private MarkdownTable $table;

	/**
	 * A parser with the real inline parser for cell text.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		$this->table = new MarkdownTable(inline: new MarkdownInline());
	}//end setUp()

	/**
	 * One cell as ADF: a paragraph holding the given inline nodes.
	 *
	 * @param string             $type  The cell type.
	 * @param array<int, mixed>  $nodes The inline nodes.
	 *
	 * @return array<string, mixed> The cell.
	 */
	private function cell(string $type, array $nodes): array {
		return ['type' => $type, 'content' => [['type' => 'paragraph', 'content' => $nodes]]];
	}//end cell()

	/**
	 * A row followed by a separator row starts a table, aligned separators included.
	 *
	 * @return void
	 */
	public function testARowWithASeparatorStartsATable(): void {
		$this->assertTrue(condition: $this->table->starts(lines: ['| Naam | Stad |', '|---|:---:|'], pos: 0));
		$this->assertTrue(condition: $this->table->starts(lines: ['tekst', '| Naam |', '| ---: |'], pos: 1));
	}//end testARowWithASeparatorStartsATable()

	/**
	 * No table without a separator row, with a separator shorter than three dashes,
	 * or when the row does not start with a pipe.
	 *
	 * @return void
	 */
	public function testNoTableWithoutARowAndAFullSeparator(): void {
		$this->assertFalse(condition: $this->table->starts(lines: ['| Naam |'], pos: 0));
		$this->assertFalse(condition: $this->table->starts(lines: ['| Naam |', '| Anna |'], pos: 0));
		$this->assertFalse(condition: $this->table->starts(lines: ['| Naam |', '| -- |'], pos: 0));
		$this->assertFalse(condition: $this->table->starts(lines: ['Naam | Stad', '---|---'], pos: 0));
	}//end testNoTableWithoutARowAndAFullSeparator()

	/**
	 * The first row becomes header cells, the rows after the separator become cells,
	 * and reading stops at the first line that is not a row.
	 *
	 * @return void
	 */
	public function testTheFirstRowIsTheHeaderAndReadingStopsAfterTheRows(): void {
		$lines = ['| Naam | Stad |', '|---|---|', '| Anna | Utrecht |', 'na de tabel'];

		[$table, $next] = $this->table->read(lines: $lines, pos: 0);

		$this->assertSame(expected: 3, actual: $next);
		$this->assertSame(
			expected: [
				'type'    => 'table',
				'content' => [
					[
						'type'    => 'tableRow',
						'content' => [
							$this->cell(type: 'tableHeader', nodes: [['type' => 'text', 'text' => 'Naam']]),
							$this->cell(type: 'tableHeader', nodes: [['type' => 'text', 'text' => 'Stad']]),
						],
					],
					[
						'type'    => 'tableRow',
						'content' => [
							$this->cell(type: 'tableCell', nodes: [['type' => 'text', 'text' => 'Anna']]),
							$this->cell(type: 'tableCell', nodes: [['type' => 'text', 'text' => 'Utrecht']]),
						],
					],
				],
			],
			actual: $table
		);
	}//end testTheFirstRowIsTheHeaderAndReadingStopsAfterTheRows()

	/**
	 * A table at the end of the text reads to the last line.
	 *
	 * @return void
	 */
	public function testATableAtTheEndReadsToTheLastLine(): void {
		[$table, $next] = $this->table->read(lines: ['intro', '| A |', '| --- |', '| 1 |', '| 2 |'], pos: 1);

		$this->assertSame(expected: 5, actual: $next);
		$this->assertCount(expectedCount: 3, haystack: $table['content']);
	}//end testATableAtTheEndReadsToTheLastLine()

	/**
	 * An escaped pipe stays in its cell, and cell text goes through the inline parser.
	 *
	 * @return void
	 */
	public function testAnEscapedPipeStaysInItsCellAndCellsAreInlineText(): void {
		[$table] = $this->table->read(lines: ['| Teken | Stijl |', '|---|---|', '| a \| b | **vet** |'], pos: 0);

		$this->assertSame(
			expected: [
				'type'    => 'tableRow',
				'content' => [
					$this->cell(type: 'tableCell', nodes: [['type' => 'text', 'text' => 'a | b']]),
					$this->cell(type: 'tableCell', nodes: [['type' => 'text', 'text' => 'vet', 'marks' => [['type' => 'strong']]]]),
				],
			],
			actual: $table['content'][1]
		);
	}//end testAnEscapedPipeStaysInItsCellAndCellsAreInlineText()

	/**
	 * A row without a closing pipe still reads its last cell.
	 *
	 * @return void
	 */
	public function testARowWithoutAClosingPipeKeepsItsLastCell(): void {
		[$table] = $this->table->read(lines: ['| Naam | Stad', '| --- | --- |'], pos: 0);

		$this->assertSame(
			expected: [
				$this->cell(type: 'tableHeader', nodes: [['type' => 'text', 'text' => 'Naam']]),
				$this->cell(type: 'tableHeader', nodes: [['type' => 'text', 'text' => 'Stad']]),
			],
			actual: $table['content'][0]['content']
		);
	}//end testARowWithoutAClosingPipeKeepsItsLastCell()
}//end class
