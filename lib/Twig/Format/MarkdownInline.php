<?php

/**
 * Inline Markdown as Atlassian Document Format text nodes.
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
 * Inline Markdown as ADF text nodes with marks.
 *
 * Reads what AdfToMarkdown writes: `**strong**`, `*em*` and `_em_`, `~~strike~~`,
 * `` `code` ``, `[text](url)` and backslash escapes. Anything else stays text, so
 * an unclosed marker is shown as typed.
 *
 * @spec openspec/specs/flow-sync-steps/spec.md#requirement-mappings-convert-between-document-formats-req-fss-002
 */
final class MarkdownInline {

	/**
	 * Delimited marks, longest delimiter first.
	 *
	 * @var array<string,string>
	 */
	private const DELIMITERS = [
		'**' => 'strong',
		'~~' => 'strike',
		'*'  => 'em',
		'_'  => 'em',
	];

	/**
	 * A line of Markdown as text nodes, adjacent nodes with equal marks joined.
	 *
	 * @param string $text The Markdown.
	 *
	 * @return array<int,array<string,mixed>> The ADF text nodes.
	 *
	 * @spec openspec/specs/flow-sync-steps/spec.md#requirement-mappings-convert-between-document-formats-req-fss-002
	 */
	public function nodes(string $text): array {
		return $this->joined(nodes: $this->parse(text: $text));
	}//end nodes()

	/**
	 * Text as nodes, unjoined.
	 *
	 * @param string $text The Markdown.
	 *
	 * @return array<int,array<string,mixed>> The nodes.
	 */
	private function parse(string $text): array {
		$nodes = [];
		$plain = '';
		$pos   = 0;
		while ($pos < strlen($text)) {
			$found = $this->token(text: $text, pos: $pos);
			if ($found === null) {
				$plain .= $this->literal(text: $text, pos: $pos);
				$pos   += $this->literalLength(text: $text, pos: $pos);
				continue;
			}

			[$nodes, $plain, $pos] = [array_merge($nodes, $this->text(text: $plain), $found['nodes']), '', $found['end']];
		}

		return array_merge($nodes, $this->text(text: $plain));
	}//end parse()

	/**
	 * The character at a position, an escaped one without its backslash.
	 *
	 * @param string $text The Markdown.
	 * @param int    $pos  The position.
	 *
	 * @return string The literal text.
	 */
	private function literal(string $text, int $pos): string {
		if ($text[$pos] === '\\' && isset($text[$pos + 1]) === true && ctype_punct($text[$pos + 1]) === true) {
			return $text[$pos + 1];
		}

		return $text[$pos];
	}//end literal()

	/**
	 * How many bytes the literal at a position takes.
	 *
	 * @param string $text The Markdown.
	 * @param int    $pos  The position.
	 *
	 * @return int 2 for an escape, else 1.
	 */
	private function literalLength(string $text, int $pos): int {
		if ($text[$pos] === '\\' && isset($text[$pos + 1]) === true && ctype_punct($text[$pos + 1]) === true) {
			return 2;
		}

		return 1;
	}//end literalLength()

	/**
	 * A code span, link or delimited mark starting at a position.
	 *
	 * @param string $text The Markdown.
	 * @param int    $pos  The position.
	 *
	 * @return array{nodes:array<int,array<string,mixed>>,end:int}|null The nodes and the position after, or null.
	 */
	private function token(string $text, int $pos): array|null {
		return match ($text[$pos]) {
			'`' => $this->code(text: $text, pos: $pos),
			'[' => $this->link(text: $text, pos: $pos),
			'*', '_', '~' => $this->delimited(text: $text, pos: $pos),
			default => null,
		};
	}//end token()

	/**
	 * A code span: its text verbatim with the code mark.
	 *
	 * @param string $text The Markdown.
	 * @param int    $pos  The position of the backtick.
	 *
	 * @return array{nodes:array<int,array<string,mixed>>,end:int}|null The span, or null when unclosed.
	 */
	private function code(string $text, int $pos): array|null {
		$close = strpos($text, '`', ($pos + 1));
		if ($close === false || $close === ($pos + 1)) {
			return null;
		}

		$code = substr($text, ($pos + 1), ($close - $pos - 1));

		return ['nodes' => [['type' => 'text', 'text' => $code, 'marks' => [['type' => 'code']]]], 'end' => ($close + 1)];
	}//end code()

	/**
	 * A link `[text](href)`: its text parsed, every node marked with the link.
	 *
	 * The href may hold balanced parentheses. Only an http, https or mailto
	 * href becomes a link; any other stays text, as written.
	 *
	 * @param string $text The Markdown.
	 * @param int    $pos  The position of the bracket.
	 *
	 * @return array{nodes:array<int,array<string,mixed>>,end:int}|null The link, or null when it is no link.
	 */
	private function link(string $text, int $pos): array|null {
		if (preg_match('/\G\[([^\]]+)\]\(((?:[^()\s]|\([^()\s]*\))+)\)/', $text, $match, 0, $pos) !== 1) {
			return null;
		}

		if (preg_match('/^(https?:\/\/|mailto:)/i', $match[2]) !== 1) {
			return null;
		}

		$mark = ['type' => 'link', 'attrs' => ['href' => $match[2]]];

		return ['nodes' => $this->marked(nodes: $this->parse(text: $match[1]), mark: $mark), 'end' => ($pos + strlen($match[0]))];
	}//end link()

	/**
	 * Text between a pair of delimiters, with the delimiter's mark.
	 *
	 * @param string $text The Markdown.
	 * @param int    $pos  The position of the opening delimiter.
	 *
	 * @return array{nodes:array<int,array<string,mixed>>,end:int}|null The marked text, or null.
	 */
	private function delimited(string $text, int $pos): array|null {
		foreach (self::DELIMITERS as $delimiter => $type) {
			if (substr($text, $pos, strlen($delimiter)) !== $delimiter) {
				continue;
			}

			$close = $this->closing(text: $text, open: ['pos' => $pos, 'delimiter' => $delimiter]);
			if ($close === null) {
				return null;
			}

			$inner = substr($text, ($pos + strlen($delimiter)), ($close - $pos - strlen($delimiter)));

			return ['nodes' => $this->marked(nodes: $this->parse(text: $inner), mark: ['type' => $type]), 'end' => ($close + strlen($delimiter))];
		}

		return null;
	}//end delimited()

	/**
	 * Where a delimiter closes; an underscore pair must also stand between words.
	 *
	 * @param string                           $text The Markdown.
	 * @param array{pos: int, delimiter: string} $open The opening delimiter and its position.
	 *
	 * @return int|null The position of the closing delimiter, or null.
	 */
	private function closing(string $text, array $open): int|null {
		$close = $this->closeOf(text: $text, open: $open);
		if ($close === null || ($open['delimiter'] === '_' && $this->betweenWords(text: $text, pair: [$open['pos'], $close]) === false)) {
			return null;
		}

		return $close;
	}//end closing()

	/**
	 * Where a delimiter closes: not right after it and not after a space.
	 *
	 * @param string                           $text The Markdown.
	 * @param array{pos: int, delimiter: string} $open The opening delimiter and its position.
	 *
	 * @return int|null The position of the closing delimiter, or null.
	 */
	private function closeOf(string $text, array $open): int|null {
		$start = ($open['pos'] + strlen($open['delimiter']));
		if (isset($text[$start]) === false || ctype_space($text[$start]) === true) {
			return null;
		}

		$close = strpos($text, $open['delimiter'], ($start + 1));
		if ($close === false || ctype_space($text[$close - 1]) === true) {
			return null;
		}

		return $close;
	}//end closeOf()

	/**
	 * Whether an underscore pair stands between words, so snake_case stays text.
	 *
	 * @param string              $text The Markdown.
	 * @param array{0: int, 1: int} $pair The opening and the closing underscore.
	 *
	 * @return bool True when no letter or digit touches the pair from outside.
	 */
	private function betweenWords(string $text, array $pair): bool {
		[$open, $close] = $pair;
		$before = ($open > 0 && ctype_alnum($text[$open - 1]) === true);
		$after  = (isset($text[$close + 1]) === true && ctype_alnum($text[$close + 1]) === true);

		return $before === false && $after === false;
	}//end betweenWords()

	/**
	 * Nodes with one more mark; a code node keeps only links, as ADF allows.
	 *
	 * @param array<int,array<string,mixed>> $nodes The nodes.
	 * @param array<string,mixed>            $mark  The mark.
	 *
	 * @return array<int,array<string,mixed>> The marked nodes.
	 */
	private function marked(array $nodes, array $mark): array {
		foreach ($nodes as $index => $node) {
			$marks = ($node['marks'] ?? []);
			if ($mark['type'] !== 'link' && in_array(['type' => 'code'], $marks, true) === true) {
				continue;
			}

			$marks[] = $mark;
			$nodes[$index]['marks'] = $marks;
		}

		return $nodes;
	}//end marked()

	/**
	 * Plain text as a node, none for an empty string.
	 *
	 * @param string $text The text.
	 *
	 * @return array<int,array<string,mixed>> Zero or one node.
	 */
	private function text(string $text): array {
		if ($text === '') {
			return [];
		}

		return [['type' => 'text', 'text' => $text]];
	}//end text()

	/**
	 * Adjacent text nodes with the same marks as one node.
	 *
	 * @param array<int,array<string,mixed>> $nodes The nodes.
	 *
	 * @return array<int,array<string,mixed>> The joined nodes.
	 */
	private function joined(array $nodes): array {
		$out = [];
		foreach ($nodes as $node) {
			$last = (count($out) - 1);
			if ($last >= 0 && ($out[$last]['marks'] ?? []) === ($node['marks'] ?? [])) {
				$out[$last]['text'] .= $node['text'];
				continue;
			}

			$out[] = $node;
		}

		return $out;
	}//end joined()
}//end class
