<?php

/**
 * The ADF block rules, checked on their own.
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

use OCA\Integriq\Twig\Format\AdfBlockRules;
use PHPUnit\Framework\TestCase;

/**
 * A list item starts with a paragraph, and a quote keeps only the blocks Jira allows there.
 *
 * @covers \OCA\Integriq\Twig\Format\AdfBlockRules
 *
 * @spec openspec/specs/flow-sync-steps/spec.md#requirement-mappings-convert-between-document-formats-req-fss-002
 */
class AdfBlockRulesTest extends TestCase {

	/**
	 * A paragraph node holding one text.
	 *
	 * @param string $text The text.
	 *
	 * @return array<string,mixed> The paragraph.
	 */
	private static function paragraph(string $text): array {
		return ['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => $text]]];
	}//end paragraph()

	/**
	 * A list item that already starts with a paragraph is left as it is.
	 *
	 * @return void
	 */
	public function testListItemKeepsALeadingParagraph(): void {
		$blocks = [self::paragraph(text: 'a'), ['type' => 'bulletList', 'content' => []]];

		$this->assertSame(expected: $blocks, actual: (new AdfBlockRules())->listItem(blocks: $blocks));
	}//end testListItemKeepsALeadingParagraph()

	/**
	 * A list item that starts with another block gets an empty paragraph in front.
	 *
	 * @return void
	 */
	public function testListItemGetsAnEmptyLeadingParagraph(): void {
		$list = ['type' => 'bulletList', 'content' => []];

		$this->assertSame(
			expected: [['type' => 'paragraph', 'content' => []], $list],
			actual: (new AdfBlockRules())->listItem(blocks: [$list])
		);
		$this->assertSame(
			expected: [['type' => 'paragraph', 'content' => []]],
			actual: (new AdfBlockRules())->listItem(blocks: [])
		);
	}//end testListItemGetsAnEmptyLeadingParagraph()

	/**
	 * The blocks a quote allows pass through unchanged.
	 *
	 * @return void
	 */
	public function testQuotedKeepsAllowedBlocks(): void {
		$blocks = [self::paragraph(text: 'a'), ['type' => 'codeBlock', 'content' => []], ['type' => 'orderedList', 'content' => []]];

		$this->assertSame(expected: $blocks, actual: (new AdfBlockRules())->quoted(blocks: $blocks));
	}//end testQuotedKeepsAllowedBlocks()

	/**
	 * A rule inside a quote is written as a paragraph of dashes.
	 *
	 * @return void
	 */
	public function testQuotedWritesARuleAsDashes(): void {
		$this->assertSame(
			expected: [self::paragraph(text: '---')],
			actual: (new AdfBlockRules())->quoted(blocks: [['type' => 'rule']])
		);
	}//end testQuotedWritesARuleAsDashes()

	/**
	 * A heading inside a quote becomes a paragraph with its text.
	 *
	 * @return void
	 */
	public function testQuotedWritesAHeadingAsAParagraph(): void {
		$heading = ['type' => 'heading', 'attrs' => ['level' => 2], 'content' => [['type' => 'text', 'text' => 'Title']]];

		$this->assertSame(
			expected: [self::paragraph(text: 'Title')],
			actual: (new AdfBlockRules())->quoted(blocks: [$heading])
		);
	}//end testQuotedWritesAHeadingAsAParagraph()

	/**
	 * A table inside a quote becomes a paragraph: cells joined by a pipe, rows by a line break.
	 *
	 * @return void
	 */
	public function testQuotedWritesATableAsText(): void {
		$cell  = static fn (string $text): array => [
			'type'    => 'tableCell',
			'content' => [['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => $text]]]],
		];
		$row   = static fn (array ...$cells): array => ['type' => 'tableRow', 'content' => $cells];
		$table = ['type' => 'table', 'content' => [$row($cell('a'), $cell('b')), $row($cell('c'), $cell('d'))]];

		$this->assertSame(
			expected: [
				[
					'type'    => 'paragraph',
					'content' => [
						['type' => 'text', 'text' => 'a'],
						['type' => 'text', 'text' => ' | '],
						['type' => 'text', 'text' => 'b'],
						['type' => 'hardBreak'],
						['type' => 'text', 'text' => 'c'],
						['type' => 'text', 'text' => ' | '],
						['type' => 'text', 'text' => 'd'],
					],
				],
			],
			actual: (new AdfBlockRules())->quoted(blocks: [$table])
		);
	}//end testQuotedWritesATableAsText()
}//end class
