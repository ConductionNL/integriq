<?php

/**
 * Integriq MappingTransformRuntime.
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Backs the pure mapping functions `convertFormat`, `textChunks`,
 * `splitQuantity`, `sortBy`, `dedupeConsecutive` and `contentHash`. They need no service,
 * so they are contributed even when the service-backed runtime cannot be built.
 *
 * @category Twig
 * @package  OCA\Integriq\Twig
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git_id>
 *
 * @link https://www.Integriq.nl
 */

declare(strict_types=1);

namespace OCA\Integriq\Twig;

use DateTimeImmutable;
use Exception;
use InvalidArgumentException;
use OCA\Integriq\Flow\FlowTemplate;
use OCA\Integriq\Twig\Format\FormatConverterRegistry;
use Twig\Extension\RuntimeExtensionInterface;

/**
 * Format conversion, text and quantity splitting, and list ordering for mappings.
 *
 * @SuppressWarnings(PHPMD.StaticAccess) FlowTemplate::lookup() is the shared, pure dot-path reader.
 *
 * @spec openspec/changes/flow-mapping-functions-and-sync-nodes/specs/flow-sync-steps/spec.md#requirement-mappings-split-text-and-quantities-req-fss-003
 */
class MappingTransformRuntime implements RuntimeExtensionInterface {

	/**
	 * The mapping functions this runtime serves, in registration order.
	 *
	 * @var list<string>
	 */
	public const FUNCTIONS = ['convertFormat', 'textChunks', 'splitQuantity', 'sortBy', 'dedupeConsecutive', 'contentHash'];

	/**
	 * Constructor.
	 *
	 * @param FormatConverterRegistry $formats The document format converters.
	 *
	 * @spec openspec/changes/flow-mapping-functions-and-sync-nodes/specs/flow-sync-steps/spec.md#requirement-mappings-convert-between-document-formats-req-fss-002
	 */
	public function __construct(
		private readonly FormatConverterRegistry $formats = new FormatConverterRegistry(),
	) {
	}//end __construct()

	/**
	 * A value converted between two document formats: `{{ convertFormat(fields.description, 'adf', 'markdown') }}`.
	 *
	 * @param mixed  $value The value.
	 * @param string $from  The format it is in, e.g. `adf`.
	 * @param string $to    The format wanted, e.g. `markdown` or `text`.
	 *
	 * @return mixed The converted value.
	 *
	 * @throws InvalidArgumentException When no converter handles the pair.
	 *
	 * @spec openspec/changes/flow-mapping-functions-and-sync-nodes/specs/flow-sync-steps/spec.md#requirement-mappings-convert-between-document-formats-req-fss-002
	 */
	public function convertFormat(mixed $value, string $from, string $to): mixed {
		return $this->formats->convert(value: $value, from: $from, to: $to);
	}//end convertFormat()

	/**
	 * A text cut into labelled parts of at most `size` characters each, before the label.
	 *
	 * A part breaks at the last newline or space past half the size, else at the
	 * size; the break's whitespace is dropped. Each part is prefixed with the
	 * label format, `{n}` the part number and `{N}` the number of parts. A
	 * text that fits in one part comes back as it is, without a label.
	 *
	 * @param string $text        The text.
	 * @param int    $size        The most characters per part, label excluded.
	 * @param string $labelFormat The prefix of each part; empty for none.
	 *
	 * @return list<string> The parts.
	 *
	 * @throws InvalidArgumentException When the size is below 1.
	 *
	 * @spec openspec/changes/flow-mapping-functions-and-sync-nodes/specs/flow-sync-steps/spec.md#requirement-mappings-split-text-and-quantities-req-fss-003
	 */
	public function textChunks(string $text, int $size = 990, string $labelFormat = '({n}/{N}) '): array {
		if ($size < 1) {
			throw new InvalidArgumentException('textChunks() needs a size of at least 1.');
		}

		$chunks = self::chunks(text: $text, size: $size);
		if (count($chunks) === 1) {
			return $chunks;
		}

		$parts = [];
		foreach ($chunks as $index => $chunk) {
			$parts[] = strtr($labelFormat, ['{n}' => (string)($index + 1), '{N}' => (string)count($chunks)]) . $chunk;
		}

		return $parts;
	}//end textChunks()

	/**
	 * A quantity split into equal parts of at most `cap` each, rounded to `decimals`.
	 *
	 * There are ceil(total / cap) parts. Each part is rounded down to the unit
	 * (`10^-decimals`) and the units the rounding left over go one each to the
	 * earliest parts, so the parts add up to the total rounded to the unit. A
	 * part below `minimum` is raised to it. A part that is a whole number comes
	 * back as an integer, as PHP divides.
	 *
	 * @param float $total    The quantity.
	 * @param float $cap      The most one part may hold.
	 * @param int   $decimals The decimals of a part.
	 * @param float $minimum  The least one part holds.
	 *
	 * @return list<int|float> The parts.
	 *
	 * @throws InvalidArgumentException When the cap is not positive or the decimals negative.
	 *
	 * @spec openspec/changes/flow-mapping-functions-and-sync-nodes/specs/flow-sync-steps/spec.md#requirement-mappings-split-text-and-quantities-req-fss-003
	 */
	public function splitQuantity(float $total, float $cap, int $decimals = 2, float $minimum = 0.0): array {
		if ($cap <= 0 || $decimals < 0) {
			throw new InvalidArgumentException('splitQuantity() needs a positive cap and zero or more decimals.');
		}

		$parts = 1;
		if ($total > $cap) {
			$parts = (int)ceil($total / $cap);
		}

		$scale  = (10 ** $decimals);
		$exact  = (($total / $parts) * $scale);
		$floor  = (int)floor($exact);
		$extra  = ((int)round($exact * $parts) - ($floor * $parts));
		$least  = (int)round($minimum * $scale);
		$values = [];
		for ($index = 0; $index < $parts; $index++) {
			$values[] = (max(($floor + (int)($index < $extra)), $least) / $scale);
		}

		return $values;
	}//end splitQuantity()

	/**
	 * A list sorted by the value at a dot path of each item; equal values keep their order.
	 *
	 * @param array<mixed> $list The list.
	 * @param string       $path The dot path, e.g. `created` or `author.name`.
	 * @param string       $type How values compare: `value`, `number` or `date` (an unreadable date sorts first).
	 * @param string       $direction `asc` or `desc`.
	 *
	 * @return list<mixed> The sorted list.
	 *
	 * @throws InvalidArgumentException When the type or direction is unknown.
	 *
	 * @spec openspec/changes/flow-mapping-functions-and-sync-nodes/specs/flow-sync-steps/spec.md#requirement-mappings-split-text-and-quantities-req-fss-003
	 */
	public function sortBy(array $list, string $path, string $type = 'value', string $direction = 'asc'): array {
		if (in_array($type, ['value', 'number', 'date'], true) === false || in_array($direction, ['asc', 'desc'], true) === false) {
			throw new InvalidArgumentException('sortBy() compares as "value", "number" or "date", in direction "asc" or "desc".');
		}

		$sign  = 1;
		if ($direction === 'desc') {
			$sign = -1;
		}

		$keyed = [];
		foreach (array_values($list) as $item) {
			$keyed[] = ['key' => self::sortKey(value: self::valueAt(item: $item, path: $path), type: $type), 'item' => $item];
		}

		usort($keyed, static fn (array $one, array $two): int => ($sign * ($one['key'] <=> $two['key'])));

		return array_column($keyed, 'item');
	}//end sortBy()

	/**
	 * A list without the items whose value at a dot path equals that of the item kept before them.
	 *
	 * @param array<mixed> $list The list, in the order that counts.
	 * @param string       $path The dot path.
	 *
	 * @return list<mixed> The list without consecutive repeats.
	 *
	 * @spec openspec/changes/flow-mapping-functions-and-sync-nodes/specs/flow-sync-steps/spec.md#requirement-mappings-split-text-and-quantities-req-fss-003
	 */
	public function dedupeConsecutive(array $list, string $path): array {
		$kept = [];
		$last = null;
		foreach (array_values($list) as $index => $item) {
			$value = self::valueAt(item: $item, path: $path);
			if ($index > 0 && $value === $last) {
				continue;
			}

			$kept[] = $item;
			$last   = $value;
		}

		return $kept;
	}//end dedupeConsecutive()

	/**
	 * The SHA-256 of a value's canonical JSON, map keys sorted at every level: `{{ contentHash(record) }}`.
	 *
	 * The same content gives the same hash whatever the key order, so a record
	 * read again unchanged is recognised as unchanged.
	 *
	 * @param mixed $value The value.
	 *
	 * @return string The lowercase hex digest.
	 *
	 * @spec openspec/changes/eboekhouden-shillinq-package/specs/flow-sync-steps/spec.md#requirement-a-mapping-can-hash-a-records-content-req-fss-010
	 */
	public function contentHash(mixed $value): string {
		$json = json_encode(self::canonical(value: $value), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);

		return hash('sha256', (string)$json);
	}//end contentHash()

	/**
	 * A value with the keys of every map sorted, lists left in order.
	 *
	 * @param mixed $value The value.
	 *
	 * @return mixed The canonical value.
	 */
	private static function canonical(mixed $value): mixed {
		if (is_array($value) === false) {
			return $value;
		}

		if (array_is_list($value) === false) {
			ksort($value, SORT_STRING);
		}

		return array_map(static fn (mixed $item): mixed => self::canonical(value: $item), $value);
	}//end canonical()

	/**
	 * The chunks of a text, before labelling.
	 *
	 * @param string $text The text.
	 * @param int    $size The most characters per chunk.
	 *
	 * @return list<string> The chunks.
	 */
	private static function chunks(string $text, int $size): array {
		$chunks = [];
		$rest   = $text;
		while (mb_strlen($rest) > $size) {
			$cut      = self::cut(rest: $rest, size: $size);
			$chunks[] = (string)preg_replace('/\s+$/u', '', mb_substr($rest, 0, $cut));
			$rest     = (string)preg_replace('/^\s+/u', '', mb_substr($rest, $cut));
		}

		if ($rest !== '' || $chunks === []) {
			$chunks[] = $rest;
		}

		return $chunks;
	}//end chunks()

	/**
	 * Where to cut: the last newline or space past half the size, else the size.
	 *
	 * @param string $rest The text left.
	 * @param int    $size The most characters per chunk.
	 *
	 * @return int The cut, in characters.
	 */
	private static function cut(string $rest, int $size): int {
		$window = mb_substr($rest, 0, $size);
		$best   = -1;
		foreach (["\n", ' '] as $break) {
			$found = mb_strrpos($window, $break, intdiv($size, 2));
			if ($found !== false && $found > $best) {
				$best = $found;
			}
		}

		if ($best > 0) {
			return $best;
		}

		return $size;
	}//end cut()

	/**
	 * The value at a dot path of a list item; a scalar item is its own value at the path `.`.
	 *
	 * @param mixed  $item The item.
	 * @param string $path The dot path.
	 *
	 * @return mixed The value, or null.
	 */
	private static function valueAt(mixed $item, string $path): mixed {
		if ($path === '.') {
			return $item;
		}

		if (is_array($item) === false) {
			return null;
		}

		return FlowTemplate::lookup(path: $path, json: $item);
	}//end valueAt()

	/**
	 * The comparable form of a value.
	 *
	 * @param mixed  $value The value.
	 * @param string $type  `value`, `number` or `date`.
	 *
	 * @return mixed The sort key.
	 */
	private static function sortKey(mixed $value, string $type): mixed {
		if ($type === 'number') {
			if (is_numeric($value) === true) {
				return (float)$value;
			}

			return -INF;
		}

		if ($type === 'date') {
			return self::moment(value: $value);
		}

		return $value;
	}//end sortKey()

	/**
	 * A timestamp as seconds, for ordering across offsets; an unreadable one sorts first.
	 *
	 * @param mixed $value The timestamp, e.g. `2026-01-05T10:00:00.000+0100`.
	 *
	 * @return float The moment.
	 */
	private static function moment(mixed $value): float {
		if (is_string($value) === false || trim($value) === '') {
			return -INF;
		}

		try {
			$normal = (string)preg_replace('/([+-]\d{2})(\d{2})$/', '$1:$2', trim($value));
			return (float)(new DateTimeImmutable($normal))->format('U.u');
		} catch (Exception) {
			return -INF;
		}
	}//end moment()
}//end class
