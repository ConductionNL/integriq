<?php

/**
 * The `markdown` to `adf` format converter.
 *
 * @category Twig
 * @package  OCA\Integriq\Twig\Format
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

namespace OCA\Integriq\Twig\Format;

/**
 * Markdown as an Atlassian Document Format document.
 *
 * The reverse of AdfToMarkdown, so a description written back to Jira keeps
 * its headings, lists, code blocks, quotes, tables and inline marks instead of
 * being flattened. A line break inside a paragraph stays a line break
 * (`hardBreak`), as it was typed. Anything it does not recognise is a paragraph.
 *
 * @spec openspec/specs/flow-sync-steps/spec.md#requirement-mappings-convert-between-document-formats-req-fss-002
 */
final class MarkdownToAdf implements FormatConverter {

	/**
	 * A list item marker: indent, marker, the item text.
	 */
	private const LIST_ITEM = '/^( *)([-*+]|\d{1,9}[.)])\s+(.*)$/';

	/**
	 * A thematic break: three or more of the same `-`, `*` or `_`, spaces between allowed.
	 */
	private const RULE = '/^ {0,3}([-*_])( *\1){2,} *$/';

	/**
	 * The inline parser.
	 *
	 * @var MarkdownInline
	 */
	private MarkdownInline $inline;

	/**
	 * The table parser.
	 *
	 * @var MarkdownTable
	 */
	private MarkdownTable $table;

	/**
	 * The block rules of Jira's ADF schema.
	 *
	 * @var AdfBlockRules
	 */
	private AdfBlockRules $rules;

	/**
	 * Builds the converter.
	 */
	public function __construct() {
		$this->inline = new MarkdownInline();
		$this->table  = new MarkdownTable(inline: $this->inline);
		$this->rules  = new AdfBlockRules();
	}//end __construct()

	/**
	 * The format this converter reads.
	 *
	 * @return string The format name.
	 *
	 * @spec openspec/specs/flow-sync-steps/spec.md#requirement-mappings-convert-between-document-formats-req-fss-002
	 */
	public function sourceFormat(): string {
		return 'markdown';
	}//end sourceFormat()

	/**
	 * The format this converter writes.
	 *
	 * @return string The format name.
	 *
	 * @spec openspec/specs/flow-sync-steps/spec.md#requirement-mappings-convert-between-document-formats-req-fss-002
	 */
	public function targetFormat(): string {
		return 'adf';
	}//end targetFormat()

	/**
	 * Markdown as an ADF document; a document passed in is returned as it is.
	 *
	 * @param mixed $value The Markdown; null is an empty document.
	 *
	 * @return array<string,mixed> The ADF document.
	 *
	 * @spec openspec/specs/flow-sync-steps/spec.md#requirement-mappings-convert-between-document-formats-req-fss-002
	 */
	public function convert(mixed $value): array {
		if (is_array($value) === true && ($value['type'] ?? null) === 'doc') {
			return $value;
		}

		$text  = str_replace(["\r\n", "\r"], "\n", (new AdfScalar())->text(node: $value));
		$lines = explode("\n", trim($text, "\n"));

		return ['type' => 'doc', 'version' => 1, 'content' => $this->blocks(lines: $lines)];
	}//end convert()

	/**
	 * Lines as block nodes.
	 *
	 * @param array<int,string> $lines The lines.
	 *
	 * @return array<int,array<string,mixed>> The blocks.
	 */
	private function blocks(array $lines): array {
		$blocks = [];
		$pos    = 0;
		$count  = count($lines);
		while ($pos < $count) {
			if (trim($lines[$pos]) === '') {
				$pos++;
				continue;
			}

			[$block, $pos] = $this->block(lines: $lines, pos: $pos);
			$blocks[]      = $block;
		}

		return $blocks;
	}//end blocks()

	/**
	 * The block that starts at a line, and the line after it.
	 *
	 * @param array<int,string> $lines The lines.
	 * @param int               $pos   The first line of the block.
	 *
	 * @return array{0:array<string,mixed>,1:int} The block and the next position.
	 */
	private function block(array $lines, int $pos): array {
		$line = $lines[$pos];

		return match (true) {
			str_starts_with(ltrim($line), '```') => $this->code(lines: $lines, pos: $pos),
			preg_match('/^ {0,3}(#{1,6})\s+(.*)$/', $line) === 1 => [$this->heading(line: $line), ($pos + 1)],
			preg_match(self::RULE, $line) === 1 => [['type' => 'rule'], ($pos + 1)],
			str_starts_with(ltrim($line), '>') => $this->quote(lines: $lines, pos: $pos),
			preg_match(self::LIST_ITEM, $line) === 1 => $this->listing(lines: $lines, pos: $pos),
			$this->table->starts(lines: $lines, pos: $pos) => $this->table->read(lines: $lines, pos: $pos),
			default => $this->paragraph(lines: $lines, pos: $pos),
		};
	}//end block()

	/**
	 * Whether a line starts a block other than a paragraph.
	 *
	 * @param array<int,string> $lines The lines.
	 * @param int               $pos   The line.
	 *
	 * @return bool True when it does.
	 */
	private function startsBlock(array $lines, int $pos): bool {
		return trim($lines[$pos]) === ''
			|| self::opensBlock(line: $lines[$pos]) === true
			|| $this->table->starts(lines: $lines, pos: $pos);
	}//end startsBlock()

	/**
	 * Whether a line opens a fenced code block, a quote, a heading, a rule or a list item.
	 *
	 * @param string $line The line.
	 *
	 * @return bool
	 */
	private static function opensBlock(string $line): bool {
		return str_starts_with(ltrim($line), '```')
			|| str_starts_with(ltrim($line), '>')
			|| preg_match('/^ {0,3}#{1,6}\s/', $line) === 1
			|| preg_match(self::RULE, $line) === 1
			|| preg_match(self::LIST_ITEM, $line) === 1;
	}//end opensBlock()

	/**
	 * A fenced code block with its language; an unclosed fence runs to the end.
	 *
	 * @param array<int,string> $lines The lines.
	 * @param int               $pos   The opening fence.
	 *
	 * @return array{0:array<string,mixed>,1:int} The block and the next position.
	 */
	private function code(array $lines, int $pos): array {
		$language = trim(substr(ltrim($lines[$pos]), 3));
		$code     = [];
		$next     = ($pos + 1);
		$count    = count($lines);
		while ($next < $count && str_starts_with(ltrim($lines[$next]), '```') === false) {
			$code[] = $lines[$next];
			$next++;
		}

		return [$this->codeBlock(language: $language, code: $code), ($next + 1)];
	}//end code()

	/**
	 * A code block node, with its language when the fence names one.
	 *
	 * @param string        $language The language after the fence, or empty.
	 * @param array<string> $code     The lines inside the fence.
	 *
	 * @return array<string,mixed>
	 */
	private function codeBlock(string $language, array $code): array {
		$block = ['type' => 'codeBlock'];
		if ($language !== '') {
			$block['attrs'] = ['language' => $language];
		}

		$block['content'] = $this->plain(text: implode("\n", $code));

		return $block;
	}//end codeBlock()

	/**
	 * A heading, level 1 to 6.
	 *
	 * @param string $line The heading line.
	 *
	 * @return array<string,mixed> The heading.
	 */
	private function heading(string $line): array {
		preg_match('/^ {0,3}(#{1,6})\s+(.*?)(\s+#+)?\s*$/', $line, $match);

		return ['type' => 'heading', 'attrs' => ['level' => strlen($match[1])], 'content' => $this->inline->nodes(text: $match[2])];
	}//end heading()

	/**
	 * A quote: the following `>` lines, their prefix removed, as blocks.
	 *
	 * @param array<int,string> $lines The lines.
	 * @param int               $pos   The first quoted line.
	 *
	 * @return array{0:array<string,mixed>,1:int} The quote and the next position.
	 */
	private function quote(array $lines, int $pos): array {
		$inner = [];
		$next  = $pos;
		$count = count($lines);
		while ($next < $count && str_starts_with(ltrim($lines[$next]), '>') === true) {
			$inner[] = (string)preg_replace('/^\s*> ?/', '', $lines[$next]);
			$next++;
		}

		return [['type' => 'blockquote', 'content' => $this->rules->quoted(blocks: $this->blocks(lines: $inner))], $next];
	}//end quote()

	/**
	 * A bullet or numbered list; deeper-indented lines belong to the item above.
	 *
	 * @param array<int,string> $lines The lines.
	 * @param int               $pos   The first item.
	 *
	 * @return array{0:array<string,mixed>,1:int} The list and the next position.
	 */
	private function listing(array $lines, int $pos): array {
		preg_match(self::LIST_ITEM, $lines[$pos], $first);
		$kind  = ['indent' => strlen($first[1]), 'ordered' => ctype_digit($first[2][0])];
		$items = [];
		$next  = $pos;
		$count = count($lines);
		while ($next < $count && $this->isItemOf(line: $lines[$next], kind: $kind) === true) {
			[$body, $next] = $this->itemLines(lines: $lines, item: ['pos' => $next, 'indent' => $kind['indent']]);
			$items[]       = ['type' => 'listItem', 'content' => $this->rules->listItem(blocks: $this->blocks(lines: $body))];
		}

		return [self::listNode(first: $first, items: $items), $next];
	}//end listing()

	/**
	 * A bullet list, or an ordered list starting at its first item's number.
	 *
	 * @param array<int,string>              $first The first item's LIST_ITEM match.
	 * @param array<int,array<string,mixed>> $items The list items.
	 *
	 * @return array<string,mixed>
	 */
	private static function listNode(array $first, array $items): array {
		if (ctype_digit($first[2][0]) === true) {
			return ['type' => 'orderedList', 'attrs' => ['order' => (int)$first[2]], 'content' => $items];
		}

		return ['type' => 'bulletList', 'content' => $items];
	}//end listNode()

	/**
	 * Whether a line is another item of the same list.
	 *
	 * @param string $line    The line.
	 * @param array{indent: int, ordered: bool} $kind The list's indent and whether it is numbered.
	 *
	 * @return bool True when it is.
	 */
	private function isItemOf(string $line, array $kind): bool {
		if (preg_match(self::LIST_ITEM, $line, $match) !== 1 || strlen($match[1]) !== $kind['indent']) {
			return false;
		}

		return ctype_digit($match[2][0]) === $kind['ordered'];
	}//end isItemOf()

	/**
	 * One item's lines: its text, then every line indented deeper than the
	 * marker, dedented; a blank line ends it unless an indented line follows.
	 *
	 * @param array<int,string> $lines  The lines.
	 * @param array{pos: int, indent: int} $item The item's marker line and the list's indent.
	 *
	 * @return array{0:array<int,string>,1:int} The body lines and the next position.
	 */
	private function itemLines(array $lines, array $item): array {
		preg_match(self::LIST_ITEM, $lines[$item['pos']], $match);
		$body  = [$match[3]];
		$next  = ($item['pos'] + 1);
		$count = count($lines);
		while ($next < $count && $this->continuesItem(lines: $lines, item: ['pos' => $next, 'indent' => $item['indent']]) === true) {
			$body[] = (string)preg_replace('/^ {1,' . ($item['indent'] + 4) . '}/', '', $lines[$next]);
			$next++;
		}

		return [$body, $next];
	}//end itemLines()

	/**
	 * Whether a line still belongs to the item above it.
	 *
	 * @param array<int,string> $lines  The lines.
	 * @param array{pos: int, indent: int} $item The line and the list's indent.
	 *
	 * @return bool True when it does.
	 */
	private function continuesItem(array $lines, array $item): bool {
		[$pos, $indent] = [$item['pos'], $item['indent']];
		if (trim($lines[$pos]) === '') {
			return isset($lines[$pos + 1]) === true && $this->indentOf(line: $lines[$pos + 1]) > $indent && trim($lines[$pos + 1]) !== '';
		}

		return $this->indentOf(line: $lines[$pos]) > $indent;
	}//end continuesItem()

	/**
	 * The number of leading spaces of a line.
	 *
	 * @param string $line The line.
	 *
	 * @return int The indent.
	 */
	private function indentOf(string $line): int {
		return (strlen($line) - strlen(ltrim($line, ' ')));
	}//end indentOf()

	/**
	 * A paragraph: lines up to a blank line or another block, each line break kept.
	 *
	 * @param array<int,string> $lines The lines.
	 * @param int               $pos   The first line.
	 *
	 * @return array{0:array<string,mixed>,1:int} The paragraph and the next position.
	 */
	private function paragraph(array $lines, int $pos): array {
		$content = $this->inline->nodes(text: $this->lineText(line: $lines[$pos]));
		$next    = ($pos + 1);
		$count   = count($lines);
		while ($next < $count && $this->startsBlock(lines: $lines, pos: $next) === false) {
			$content   = array_merge($content, [['type' => 'hardBreak']], $this->inline->nodes(text: $this->lineText(line: $lines[$next])));
			$next++;
		}

		return [['type' => 'paragraph', 'content' => $content], $next];
	}//end paragraph()

	/**
	 * A paragraph line without its indent and its hard-break marker.
	 *
	 * @param string $line The line.
	 *
	 * @return string The text.
	 */
	private function lineText(string $line): string {
		return rtrim(trim($line, ' '), '\\');
	}//end lineText()

	/**
	 * Verbatim text as a node, none when empty.
	 *
	 * @param string $text The text.
	 *
	 * @return array<int,array<string,mixed>> Zero or one node.
	 */
	private function plain(string $text): array {
		if ($text === '') {
			return [];
		}

		return [['type' => 'text', 'text' => $text]];
	}//end plain()
}//end class
