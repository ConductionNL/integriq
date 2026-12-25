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
 * @spec openspec/changes/jira-tempo-write-back/specs/jira-tempo-sync/spec.md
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
}//end class
