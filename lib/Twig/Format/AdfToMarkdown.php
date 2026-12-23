<?php

/**
 * The `adf` to `markdown` format converter.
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
 * Atlassian Document Format as Markdown.
 *
 * Keeps what the plain flattening loses: bold, italics, inline code, strike,
 * links, headings, numbered lists, code block languages, quotes and tables. A
 * mention is `@name`; media become `[attachment: <name>]`, because the file
 * travels separately. Plain text without markup is AdfToText.
 *
 * @spec openspec/changes/flow-mapping-functions-and-sync-nodes/specs/flow-sync-steps/spec.md#requirement-mappings-convert-between-document-formats-req-fss-002
 */
final class AdfToMarkdown implements FormatConverter {

	/**
	 * The format this converter reads.
	 *
	 * @return string The format name.
	 *
	 * @spec openspec/changes/flow-mapping-functions-and-sync-nodes/specs/flow-sync-steps/spec.md#requirement-mappings-convert-between-document-formats-req-fss-002
	 */
	public function sourceFormat(): string {
		return 'adf';
	}//end sourceFormat()

	/**
	 * The format this converter writes.
	 *
	 * @return string The format name.
	 *
	 * @spec openspec/changes/flow-mapping-functions-and-sync-nodes/specs/flow-sync-steps/spec.md#requirement-mappings-convert-between-document-formats-req-fss-002
	 */
	public function targetFormat(): string {
		return 'markdown';
	}//end targetFormat()

	/**
	 * A document as Markdown, surplus blank lines removed.
	 *
	 * @param mixed $value An ADF document, node, list of nodes or string.
	 *
	 * @return string The Markdown.
	 *
	 * @spec openspec/changes/flow-mapping-functions-and-sync-nodes/specs/flow-sync-steps/spec.md#requirement-mappings-convert-between-document-formats-req-fss-002
	 */
	public function convert(mixed $value): string {
		$text = $this->render(node: $value, depth: 0);
		while (str_contains($text, "\n\n\n") === true) {
			$text = str_replace("\n\n\n", "\n\n", $text);
		}

		return trim($text);
	}//end convert()

	/**
	 * One node (or list of nodes) as Markdown, unnormalised.
	 *
	 * @param mixed $node  The node.
	 * @param int   $depth The list depth.
	 *
	 * @return string The Markdown.
	 */
	private function render(mixed $node, int $depth): string {
		if (is_array($node) === false) {
			return (new AdfScalar())->text(node: $node);
		}

		if (array_is_list($node) === true) {
			return $this->renderAll(nodes: $node, depth: $depth);
		}

		return $this->element(node: $node, depth: $depth);
	}//end render()

	/**
	 * Nodes as Markdown, concatenated.
	 *
	 * @param array<int,mixed> $nodes The nodes.
	 * @param int              $depth The list depth.
	 *
	 * @return string The Markdown.
	 */
	private function renderAll(array $nodes, int $depth): string {
		$out = '';
		foreach ($nodes as $child) {
			$out .= $this->render(node: $child, depth: $depth);
		}

		return $out;
	}//end renderAll()

	/**
	 * An ADF element as Markdown.
	 *
	 * @param array<string,mixed> $node  The element.
	 * @param int                 $depth The list depth.
	 *
	 * @return string The Markdown.
	 */
	private function element(array $node, int $depth): string {
		return $this->inline(node: $node) ?? $this->block(node: $node, depth: $depth);
	}//end element()

	/**
	 * An element that renders without its children, or null for any other.
	 *
	 * @param array<string,mixed> $node The element.
	 *
	 * @return string|null The Markdown, or null.
	 */
	private function inline(array $node): string|null {
		$attrs = (array)($node['attrs'] ?? []);

		return match ((string)($node['type'] ?? '')) {
			'text' => $this->marks(text: (string)($node['text'] ?? ''), marks: (array)($node['marks'] ?? [])),
			'hardBreak' => "  \n",
			'mention' => '@' . ltrim((string)($attrs['text'] ?? ''), '@'),
			'emoji' => $this->emoji(attrs: $attrs),
			'inlineCard' => (string)($attrs['url'] ?? ''),
			'blockCard', 'embedCard' => (string)($attrs['url'] ?? '') . "\n\n",
			'media', 'mediaInline' => '[attachment: ' . $this->mediaName(attrs: $attrs) . ']',
			'rule' => "---\n\n",
			default => null,
		};
	}//end inline()

	/**
	 * An element drawn from its children.
	 *
	 * @param array<string,mixed> $node  The element.
	 * @param int                 $depth The list depth.
	 *
	 * @return string The Markdown.
	 */
	private function block(array $node, int $depth): string {
		$content = $this->contentOf(node: $node);

		return match ((string)($node['type'] ?? '')) {
			'mediaSingle', 'mediaGroup', 'paragraph' => $this->render(node: $content, depth: $depth) . "\n\n",
			'heading' => $this->heading(node: $node, depth: $depth),
			'bulletList', 'orderedList' => $this->listing(node: $node, depth: $depth),
			'listItem' => '- ' . trim($this->render(node: $content, depth: $depth)) . "\n",
			'codeBlock' => $this->code(attrs: (array)($node['attrs'] ?? []), content: $content),
			'blockquote', 'panel' => $this->quote(inner: trim($this->render(node: $content, depth: $depth))),
			'table' => $this->table(content: $content),
			default => $this->render(node: $content, depth: $depth),
		};
	}//end block()

	/**
	 * Inline marks as Markdown; colour, underline and sub/sup stay plain.
	 *
	 * @param string           $text  The text.
	 * @param array<int,mixed> $marks The ADF marks.
	 *
	 * @return string The marked-up text.
	 */
	private function marks(string $text, array $marks): string {
		if ($text === '') {
			return $text;
		}

		$link = null;
		foreach (array_filter($marks, 'is_array') as $mark) {
			if (($mark['type'] ?? null) === 'link') {
				$link = ($mark['attrs']['href'] ?? null);
				continue;
			}

			$text = $this->wrap(text: $text, type: ($mark['type'] ?? null));
		}

		return $this->linked(text: $text, link: $link);
	}//end marks()

	/**
	 * Text wrapped in the Markdown of one inline mark; other marks leave it plain.
	 *
	 * @param string $text The text.
	 * @param mixed  $type The mark type.
	 *
	 * @return string The wrapped text.
	 */
	private function wrap(string $text, mixed $type): string {
		return match ($type) {
			'code' => '`' . $text . '`',
			'strong' => '**' . $text . '**',
			'em' => '*' . $text . '*',
			'strike' => '~~' . $text . '~~',
			default => $text,
		};
	}//end wrap()

	/**
	 * Text as a Markdown link, or as is without a usable href.
	 *
	 * @param string $text The text.
	 * @param mixed  $link The href.
	 *
	 * @return string The text or link.
	 */
	private function linked(string $text, mixed $link): string {
		if (is_string($link) === false || $link === '') {
			return $text;
		}

		return '[' . $text . '](' . $link . ')';
	}//end linked()

	/**
	 * An emoji as its text, else its short name.
	 *
	 * @param array<string,mixed> $attrs The emoji attributes.
	 *
	 * @return string The emoji.
	 */
	private function emoji(array $attrs): string {
		if (empty($attrs['text']) === false) {
			return (string)$attrs['text'];
		}

		return (string)($attrs['shortName'] ?? '');
	}//end emoji()

	/**
	 * The name a media node shows: alt text, else id, else url.
	 *
	 * @param array<string,mixed> $attrs The media attributes.
	 *
	 * @return string The name.
	 */
	private function mediaName(array $attrs): string {
		foreach (['alt', 'id', 'url'] as $name) {
			if (empty($attrs[$name]) === false) {
				return (string)$attrs[$name];
			}
		}

		return 'attachment';
	}//end mediaName()

	/**
	 * A heading, level 1 to 6.
	 *
	 * @param array<string,mixed> $node  The heading element.
	 * @param int                 $depth The list depth.
	 *
	 * @return string The Markdown heading.
	 */
	private function heading(array $node, int $depth): string {
		$attrs = (array)($node['attrs'] ?? []);
		$level = min(max((int)($attrs['level'] ?? 1), 1), 6);

		return str_repeat('#', $level) . ' ' . trim($this->render(node: $this->contentOf(node: $node), depth: $depth)) . "\n\n";
	}//end heading()

	/**
	 * A bullet or numbered list; nested lists indent three spaces.
	 *
	 * @param array<string,mixed> $node  The list element.
	 * @param int                 $depth The list depth.
	 *
	 * @return string The Markdown list.
	 */
	private function listing(array $node, int $depth): string {
		$items   = array_values($this->contentOf(node: $node));
		$markers = $this->markers(node: $node, count: count($items));
		$lines   = [];
		foreach ($items as $index => $item) {
			$lines[] = $markers[$index] . ' ' . $this->listBody(item: $item, depth: ($depth + 1));
		}

		if ($depth === 0) {
			return implode("\n", $lines) . "\n\n";
		}

		return implode("\n", $lines) . "\n";
	}//end listing()

	/**
	 * The item markers of a list: `-`, or numbers from its `order` (0 counts as 1).
	 *
	 * @param array<string,mixed> $node  The list element.
	 * @param int                 $count The number of items.
	 *
	 * @return array<int,string> One marker per item.
	 */
	private function markers(array $node, int $count): array {
		if (($node['type'] ?? '') !== 'orderedList') {
			return array_fill(0, $count, '-');
		}

		$start = (int)(((array)($node['attrs'] ?? []))['order'] ?? 1);
		if ($start === 0) {
			$start = 1;
		}

		$markers = [];
		for ($index = 0; $index < $count; $index++) {
			$markers[] = ($start + $index) . '.';
		}

		return $markers;
	}//end markers()

	/**
	 * A list item's body, its lines indented under the marker.
	 *
	 * @param mixed $item  The list item.
	 * @param int   $depth The depth of its own content.
	 *
	 * @return string The body.
	 */
	private function listBody(mixed $item, int $depth): string {
		$body = trim($this->render(node: $this->contentOf(node: $item), depth: $depth), "\n");

		return str_replace("\n", "\n   ", str_replace("\n\n", "\n", $body));
	}//end listBody()

	/**
	 * A fenced code block with its language.
	 *
	 * @param array<string,mixed> $attrs   The block attributes (`language`).
	 * @param array<int,mixed>    $content The code text nodes.
	 *
	 * @return string The fenced block.
	 */
	private function code(array $attrs, array $content): string {
		$code = '';
		foreach ($content as $child) {
			if (is_array($child) === true) {
				$code .= (string)($child['text'] ?? '');
			}
		}

		return '```' . (string)($attrs['language'] ?? '') . "\n" . $code . "\n```\n\n";
	}//end code()

	/**
	 * A quote: every line prefixed `> `, an empty line as `>`.
	 *
	 * @param string $inner The quoted Markdown.
	 *
	 * @return string The quote.
	 */
	private function quote(string $inner): string {
		$lines = [];
		foreach (explode("\n", $inner) as $line) {
			if ($line === '') {
				$lines[] = '>';
				continue;
			}

			$lines[] = '> ' . $line;
		}

		return implode("\n", $lines) . "\n\n";
	}//end quote()

	/**
	 * A table: the first row as header, short rows padded.
	 *
	 * @param array<int,mixed> $content The table rows.
	 *
	 * @return string The Markdown table, or '' without cells.
	 */
	private function table(array $content): string {
		$rows = $this->tableRows(content: $content);
		if ($rows === []) {
			return '';
		}

		$width = max(array_map('count', $rows));
		$out   = [];
		foreach ($rows as $row) {
			$out[] = '| ' . implode(' | ', array_pad($row, $width, '')) . ' |';
		}

		array_splice($out, 1, 0, ['|' . str_repeat(' --- |', $width)]);

		return implode("\n", $out) . "\n\n";
	}//end table()

	/**
	 * The rows of a table as cell texts; rows without cells dropped.
	 *
	 * @param array<int,mixed> $content The table rows.
	 *
	 * @return array<int,array<int,string>> The rows.
	 */
	private function tableRows(array $content): array {
		$rows = [];
		foreach ($content as $row) {
			$cells = [];
			foreach ($this->contentOf(node: $row) as $cell) {
				$cells[] = $this->cell(content: $this->contentOf(node: $cell));
			}

			if ($cells !== []) {
				$rows[] = $cells;
			}
		}

		return $rows;
	}//end tableRows()

	/**
	 * The content list of a node, or [] when it is no node.
	 *
	 * @param mixed $node The node.
	 *
	 * @return array<int,mixed> Its content.
	 */
	private function contentOf(mixed $node): array {
		if (is_array($node) === false) {
			return [];
		}

		return (array)($node['content'] ?? []);
	}//end contentOf()

	/**
	 * A table cell on one line, pipes escaped.
	 *
	 * @param array<int,mixed> $content The cell content.
	 *
	 * @return string The cell text.
	 */
	private function cell(array $content): string {
		$words = preg_split('/\s+/u', trim($this->render(node: $content, depth: 0)), -1, PREG_SPLIT_NO_EMPTY);

		return str_replace('|', '\\|', implode(' ', (array)$words));
	}//end cell()
}//end class
