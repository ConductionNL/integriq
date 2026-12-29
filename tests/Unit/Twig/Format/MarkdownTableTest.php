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
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * A pipe table in Markdown becomes an Atlassian document table.
 */
#[CoversClass(MarkdownTable::class)]
class MarkdownTableTest extends TestCase {

	/**
	 * Build the reader over the real inline parser.
	 *
	 * @return MarkdownTable The reader.
	 */
	private function table(): MarkdownTable {
		return new MarkdownTable(inline: new MarkdownInline());
	}//end table()

	/**
	 * A table starts at a pipe line that is followed by a separator row of three or more dashes.
	 *
	 * @return void
	 */
	public function testStartsNeedsAPipeLineAndASeparatorRowAfterIt(): void {
		$table = $this->table();

		$this->assertTrue($table->starts(lines: ['| a | b |', '|---|---|'], pos: 0));
		$this->assertTrue($table->starts(lines: ['intro', '  | a |', ' | :---: |'], pos: 1));
		$this->assertFalse($table->starts(lines: ['| a | b |', '| 1 | 2 |'], pos: 0));
		$this->assertFalse($table->starts(lines: ['| a | b |', '|--|--|'], pos: 0));
		$this->assertFalse($table->starts(lines: ['a | b', '|---|---|'], pos: 0));
		$this->assertFalse($table->starts(lines: ['| a | b |'], pos: 0));
	}//end testStartsNeedsAPipeLineAndASeparatorRowAfterIt()

	/**
	 * The header is a row of header cells, the body rows are cells, and the next position is returned.
	 *
	 * @return void
	 */
	public function testReadBuildsHeaderAndBodyRowsAndReturnsTheNextPosition(): void {
		$lines = ['| a | b |', '|---|---|', '| 1 | 2 |', '| 3 | 4 |', 'after'];

		[$node, $next] = $this->table()->read(lines: $lines, pos: 0);

		$this->assertSame(4, $next);
		$this->assertSame('table', $node['type']);
		$this->assertCount(3, $node['content']);
		$this->assertSame(['tableHeader', 'tableHeader'], array_column($node['content'][0]['content'], 'type'));
		$this->assertSame(['tableCell', 'tableCell'], array_column($node['content'][1]['content'], 'type'));
		$this->assertSame(
			[['type' => 'text', 'text' => '3']],
			$node['content'][2]['content'][0]['content'][0]['content']
		);
	}//end testReadBuildsHeaderAndBodyRowsAndReturnsTheNextPosition()

	/**
	 * A cell is trimmed, an escaped bar stays in its cell, and a table that ends the input reads to the end.
	 *
	 * @return void
	 */
	public function testReadTrimsCellsKeepsEscapedBarsAndReadsToTheEnd(): void {
		$lines = ['|  one  | a \\| b |', '|---|---|', '| x | y |'];

		[$node, $next] = $this->table()->read(lines: $lines, pos: 0);

		$this->assertSame(3, $next);
		$header = $node['content'][0]['content'];
		$this->assertCount(2, $header);
		$this->assertSame([['type' => 'text', 'text' => 'one']], $header[0]['content'][0]['content']);
		$this->assertSame([['type' => 'text', 'text' => 'a | b']], $header[1]['content'][0]['content']);
	}//end testReadTrimsCellsKeepsEscapedBarsAndReadsToTheEnd()
}//end class
