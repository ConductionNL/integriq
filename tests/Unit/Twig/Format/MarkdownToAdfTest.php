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

use OCA\Integriq\Twig\Format\AdfToMarkdown;
use OCA\Integriq\Twig\Format\MarkdownToAdf;
use PHPUnit\Framework\TestCase;

/**
 * The markdown to adf converter.
 *
 * @spec openspec/changes/markdown-to-adf/specs/flow-sync-steps/spec.md
 */
class MarkdownToAdfTest extends TestCase {

	/**
	 * Markdown in, ADF out.
	 *
	 * @param string $markdown The Markdown.
	 *
	 * @return array<string,mixed> The document.
	 */
	private static function adf(string $markdown): array {
		return (new MarkdownToAdf())->convert(value: $markdown);
	}//end adf()

	/**
	 * The fixture's Markdown survives the way back: Markdown to ADF to Markdown
	 * gives the same Markdown, so a description written back to Jira and read
	 * again does not drift.
	 *
	 * @return void
	 */
	public function testTheFixtureRoundTrips(): void {
		$fixture  = json_decode((string)file_get_contents(__DIR__ . '/fixtures/adf-markdown.json'), true);
		$markdown = (string)$fixture['markdown'];

		$this->assertSame(expected: $markdown, actual: (new AdfToMarkdown())->convert(value: self::adf(markdown: $markdown)));
	}//end testTheFixtureRoundTrips()

	/**
	 * Inline marks become ADF marks; snake_case and an unclosed marker stay text.
	 *
	 * @return void
	 */
	public function testInlineMarks(): void {
		$doc = self::adf(markdown: '**vet** *schuin* ~~weg~~ `code` [site](https://example.org) een_naam en 2 * 3');

		$this->assertSame(
			expected: [
				['type' => 'text', 'text' => 'vet', 'marks' => [['type' => 'strong']]],
				['type' => 'text', 'text' => ' '],
				['type' => 'text', 'text' => 'schuin', 'marks' => [['type' => 'em']]],
				['type' => 'text', 'text' => ' '],
				['type' => 'text', 'text' => 'weg', 'marks' => [['type' => 'strike']]],
				['type' => 'text', 'text' => ' '],
				['type' => 'text', 'text' => 'code', 'marks' => [['type' => 'code']]],
				['type' => 'text', 'text' => ' '],
				['type' => 'text', 'text' => 'site', 'marks' => [['type' => 'link', 'attrs' => ['href' => 'https://example.org']]]],
				['type' => 'text', 'text' => ' een_naam en 2 * 3'],
			],
			actual: $doc['content'][0]['content']
		);
	}//end testInlineMarks()

	/**
	 * Block structure: heading, nested list, code with its language, quote and rule.
	 *
	 * @return void
	 */
	public function testBlocks(): void {
		$doc = self::adf(markdown: "## Stappen\n\n3. een\n   - genest\n4. twee\n\n```php\necho 1;\n```\n\n> geciteerd\n\n---");

		$this->assertSame(expected: ['heading', 'orderedList', 'codeBlock', 'blockquote', 'rule'], actual: array_column($doc['content'], 'type'));
		$this->assertSame(expected: ['level' => 2], actual: $doc['content'][0]['attrs']);
		$this->assertSame(expected: ['order' => 3], actual: $doc['content'][1]['attrs']);
		$this->assertSame(expected: 'bulletList', actual: $doc['content'][1]['content'][0]['content'][1]['type']);
		$this->assertSame(expected: ['language' => 'php'], actual: $doc['content'][2]['attrs']);
		$this->assertSame(expected: 'echo 1;', actual: $doc['content'][2]['content'][0]['text']);
	}//end testBlocks()

	/**
	 * A line break inside a paragraph stays a line break.
	 *
	 * @return void
	 */
	public function testALineBreakIsKept(): void {
		$doc = self::adf(markdown: "eerste regel\ntweede regel");

		$this->assertSame(expected: ['text', 'hardBreak', 'text'], actual: array_column($doc['content'][0]['content'], 'type'));
	}//end testALineBreakIsKept()

	/**
	 * Nothing is an empty document; a document passes through; it names its pair.
	 *
	 * @return void
	 */
	public function testEmptyValuesAndThePair(): void {
		$empty = ['type' => 'doc', 'version' => 1, 'content' => []];

		$this->assertSame(expected: $empty, actual: (new MarkdownToAdf())->convert(value: null));
		$this->assertSame(expected: $empty, actual: (new MarkdownToAdf())->convert(value: "\n\n"));
		$this->assertSame(expected: $empty, actual: (new MarkdownToAdf())->convert(value: $empty));
		$this->assertSame(expected: ['markdown', 'adf'], actual: [(new MarkdownToAdf())->sourceFormat(), (new MarkdownToAdf())->targetFormat()]);
	}//end testEmptyValuesAndThePair()

	/**
	 * Every list item starts with a paragraph, an empty one when the item has no text.
	 *
	 * @return void
	 */
	public function testAnEmptyListItemStartsWithAParagraph(): void {
		$doc = self::adf(markdown: "- 
- tekst");

		$this->assertSame(expected: ['type' => 'paragraph', 'content' => []], actual: $doc['content'][0]['content'][0]['content'][0]);
		$this->assertSame(expected: 'paragraph', actual: $doc['content'][0]['content'][1]['content'][0]['type']);

		$nested = self::adf(markdown: "- 
  - genest");

		$this->assertSame(expected: ['paragraph', 'bulletList'], actual: array_column($nested['content'][0]['content'][0]['content'], 'type'));
	}//end testAnEmptyListItemStartsWithAParagraph()

	/**
	 * A quote holds only the blocks ADF allows there; a heading, rule or table becomes a paragraph.
	 *
	 * @return void
	 */
	public function testAQuoteHoldsOnlyAllowedBlocks(): void {
		$doc   = self::adf(markdown: "> # Kop\n>\n> ***\n>\n> | a | b |\n> |---|---|\n> | 1 | 2 |\n>\n> tekst");
		$quote = $doc['content'][0];

		$this->assertSame(expected: 'blockquote', actual: $quote['type']);
		$this->assertSame(expected: ['paragraph', 'paragraph', 'paragraph', 'paragraph'], actual: array_column($quote['content'], 'type'));
		$this->assertSame(expected: [['type' => 'text', 'text' => 'Kop']], actual: $quote['content'][0]['content']);
		$this->assertSame(expected: [['type' => 'text', 'text' => '---']], actual: $quote['content'][1]['content']);
		$this->assertSame(
			expected: [
				['type' => 'text', 'text' => 'a'],
				['type' => 'text', 'text' => ' | '],
				['type' => 'text', 'text' => 'b'],
				['type' => 'hardBreak'],
				['type' => 'text', 'text' => '1'],
				['type' => 'text', 'text' => ' | '],
				['type' => 'text', 'text' => '2'],
			],
			actual: $quote['content'][2]['content']
		);
	}//end testAQuoteHoldsOnlyAllowedBlocks()

	/**
	 * A line of dashes after a paragraph line ends the paragraph and is a rule.
	 *
	 * @return void
	 */
	public function testARuleLineEndsTheParagraph(): void {
		$doc = self::adf(markdown: "een regel\n---");

		$this->assertSame(expected: ['paragraph', 'rule'], actual: array_column($doc['content'], 'type'));
		$this->assertSame(expected: [['type' => 'text', 'text' => 'een regel']], actual: $doc['content'][0]['content']);
	}//end testARuleLineEndsTheParagraph()

	/**
	 * Only an http, https or mailto href becomes a link; balanced parentheses stay in the URL.
	 *
	 * @return void
	 */
	public function testOnlySafeLinksBecomeLinks(): void {
		$wiki = self::adf(markdown: '[wiki](https://en.wikipedia.org/wiki/Set_(mathematics))')['content'][0]['content'];
		$href = 'https://en.wikipedia.org/wiki/Set_(mathematics)';
		$this->assertSame(expected: [['type' => 'link', 'attrs' => ['href' => $href]]], actual: $wiki[0]['marks']);
		$this->assertCount(expectedCount: 1, haystack: $wiki);

		$mail = self::adf(markdown: '[mail](mailto:info@example.com)')['content'][0]['content'];
		$this->assertSame(expected: 'mailto:info@example.com', actual: $mail[0]['marks'][0]['attrs']['href']);

		foreach (['javascript:alert(1)', 'data:text/html,x', 'ftp://example.com/a'] as $href) {
			$nodes = self::adf(markdown: '[klik]('.$href.')')['content'][0]['content'];
			$this->assertSame(expected: [['type' => 'text', 'text' => '[klik]('.$href.')']], actual: $nodes, message: $href);
		}
	}//end testOnlySafeLinksBecomeLinks()
}//end class
