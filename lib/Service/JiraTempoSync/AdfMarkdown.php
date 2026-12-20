<?php

/**
 * Atlassian Document Format as Markdown, as the importer renders a case description.
 *
 * @category Service
 * @package  OCA\Integriq\Service\JiraTempoSync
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

namespace OCA\Integriq\Service\JiraTempoSync;

/**
 * The PHP port of the importer's `adf_md` (jira-migration `importer/transform.py`).
 *
 * Keeps what the plain flattening loses: bold, italics, inline code, strike,
 * links, headings, numbered lists, code block languages, quotes and tables. A
 * mention is `@name`; media become `[attachment: <name>]`, because the file
 * travels separately. Comments keep the plain flattening (AdfText).
 *
 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-jira-issues-become-dossiq-issue-cases-req-jts-007
 */
final class AdfMarkdown {

	/**
	 * A document as Markdown, surplus blank lines removed.
	 *
	 * @param mixed $node An ADF document, node, list of nodes or string.
	 *
	 * @return string The Markdown.
	 *
	 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-jira-issues-become-dossiq-issue-cases-req-jts-007
	 */
	public function markdown(mixed $node): string {
		$text = $this->render(node: $node, depth: 0);
		while (str_contains($text, "\n\n\n") === true) {
			$text = str_replace("\n\n\n", "\n\n", $text);
		}

		return trim($text);
	}//end markdown()

	/**
	 * One node (or list of nodes) as Markdown, unnormalised.
	 *
	 * @param mixed $node  The node.
	 * @param int   $depth The list depth.
	 *
	 * @return string The Markdown.
	 */
	private function render(mixed $node, int $depth): string {
		if ($node === null) {
			return '';
		}

		if (is_string($node) === true) {
			return $node;
		}

		if (is_array($node) === false) {
			return $this->scalar(node: $node);
		}

		if (array_is_list($node) === true) {
			$out = '';
			foreach ($node as $child) {
				$out .= $this->render(node: $child, depth: $depth);
			}

			return $out;
		}

		return $this->element(node: $node, depth: $depth);
	}//end render()

	/**
	 * A scalar as text; anything else as ''.
	 *
	 * @param mixed $node The value.
	 *
	 * @return string The text.
	 */
	private function scalar(mixed $node): string {
		if (is_scalar($node) === true) {
			return (string)$node;
		}

		return '';
	}//end scalar()

	/**
	 * An ADF element as Markdown.
	 *
	 * @param array<string,mixed> $node  The element.
	 * @param int                 $depth The list depth.
	 *
	 * @return string The Markdown.
	 */
	private function element(array $node, int $depth): string {
		$type    = (string)($node['type'] ?? '');
		$attrs   = (array)($node['attrs'] ?? []);
		$content = (array)($node['content'] ?? []);

		return match ($type) {
			'text' => $this->marks(text: (string)($node['text'] ?? ''), marks: (array)($node['marks'] ?? [])),
			'hardBreak' => "  \n",
			'mention' => '@' . ltrim((string)($attrs['text'] ?? ''), '@'),
			'emoji' => $this->emoji(attrs: $attrs),
			'inlineCard' => (string)($attrs['url'] ?? ''),
			'blockCard', 'embedCard' => (string)($attrs['url'] ?? '') . "\n\n",
			'media', 'mediaInline' => '[attachment: ' . $this->mediaName(attrs: $attrs) . ']',
			'mediaSingle', 'mediaGroup', 'paragraph' => $this->render(node: $content, depth: $depth) . "\n\n",
			'heading' => $this->heading(attrs: $attrs, content: $content, depth: $depth),
			'bulletList', 'orderedList' => $this->listing(ordered: ($type === 'orderedList'), attrs: $attrs, content: $content, depth: $depth),
			'listItem' => '- ' . trim($this->render(node: $content, depth: $depth)) . "\n",
			'codeBlock' => $this->code(attrs: $attrs, content: $content),
			'blockquote', 'panel' => $this->quote(inner: trim($this->render(node: $content, depth: $depth))),
			'rule' => "---\n\n",
			'table' => $this->table(content: $content),
			default => $this->render(node: $content, depth: $depth),
		};
	}//end element()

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
		foreach ($marks as $mark) {
			if (is_array($mark) === false) {
				continue;
			}

			match ($mark['type'] ?? null) {
				'code' => $text = '`' . $text . '`',
				'strong' => $text = '**' . $text . '**',
				'em' => $text = '*' . $text . '*',
				'strike' => $text = '~~' . $text . '~~',
				'link' => $link = ($mark['attrs']['href'] ?? null),
				default => null,
			};
		}

		if (is_string($link) === false || $link === '') {
			return $text;
		}

		return '[' . $text . '](' . $link . ')';
	}//end marks()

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
	 * @param array<string,mixed> $attrs   The heading attributes.
	 * @param array<int,mixed>    $content The heading content.
	 * @param int                 $depth   The list depth.
	 *
	 * @return string The Markdown heading.
	 */
	private function heading(array $attrs, array $content, int $depth): string {
		$level = min(max((int)($attrs['level'] ?? 1), 1), 6);

		return str_repeat('#', $level) . ' ' . trim($this->render(node: $content, depth: $depth)) . "\n\n";
	}//end heading()

	/**
	 * A bullet or numbered list; nested lists indent three spaces.
	 *
	 * @param bool                $ordered Whether the list is numbered.
	 * @param array<string,mixed> $attrs   The list attributes (`order`).
	 * @param array<int,mixed>    $content The list items.
	 * @param int                 $depth   The list depth.
	 *
	 * @return string The Markdown list.
	 */
	private function listing(bool $ordered, array $attrs, array $content, int $depth): string {
		$start = (int)($attrs['order'] ?? 1);
		if ($start === 0) {
			$start = 1;
		}

		$lines = [];
		foreach (array_values($content) as $index => $item) {
			$marker = '-';
			if ($ordered === true) {
				$marker = ($start + $index) . '.';
			}

			$items = [];
			if (is_array($item) === true) {
				$items = (array)($item['content'] ?? []);
			}

			$body    = trim($this->render(node: $items, depth: ($depth + 1)), "\n");
			$body    = str_replace("\n", "\n   ", str_replace("\n\n", "\n", $body));
			$lines[] = $marker . ' ' . $body;
		}

		$end = "\n";
		if ($depth === 0) {
			$end = "\n\n";
		}

		return implode("\n", $lines) . $end;
	}//end listing()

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
