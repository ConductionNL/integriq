<?php

/**
 * The document format converters a mapping can call by format name.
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

use InvalidArgumentException;

/**
 * Converters keyed by their format pair. The built-in pairs are `adf` to
 * `markdown` and `adf` to `text`; another format joins by registering its
 * converter. Format names compare case-insensitively.
 *
 * @spec openspec/changes/flow-mapping-functions-and-sync-nodes/specs/flow-sync-steps/spec.md#requirement-mappings-convert-between-document-formats-req-fss-002
 */
final class FormatConverterRegistry {

	/**
	 * The converters by `from>to`.
	 *
	 * @var array<string, FormatConverter>
	 */
	private array $converters = [];

	/**
	 * A registry with the given converters, or the built-in ones when none are given.
	 *
	 * @param list<FormatConverter>|null $converters The converters; null for the built-in set.
	 *
	 * @spec openspec/changes/flow-mapping-functions-and-sync-nodes/specs/flow-sync-steps/spec.md#requirement-mappings-convert-between-document-formats-req-fss-002
	 */
	public function __construct(?array $converters = null) {
		foreach (($converters ?? [new AdfToMarkdown(), new AdfToText()]) as $converter) {
			$this->register(converter: $converter);
		}
	}//end __construct()

	/**
	 * Add a converter; a later one for the same pair replaces the earlier.
	 *
	 * @param FormatConverter $converter The converter.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/flow-mapping-functions-and-sync-nodes/specs/flow-sync-steps/spec.md#requirement-mappings-convert-between-document-formats-req-fss-002
	 */
	public function register(FormatConverter $converter): void {
		$this->converters[self::pair(from: $converter->sourceFormat(), to: $converter->targetFormat())] = $converter;
	}//end register()

	/**
	 * The format pairs this registry converts, as `from>to`.
	 *
	 * @return list<string> The pairs.
	 *
	 * @spec openspec/changes/flow-mapping-functions-and-sync-nodes/specs/flow-sync-steps/spec.md#requirement-mappings-convert-between-document-formats-req-fss-002
	 */
	public function pairs(): array {
		return array_keys($this->converters);
	}//end pairs()

	/**
	 * A value converted from one format to another.
	 *
	 * The same format on both sides returns the value as it is.
	 *
	 * @param mixed  $value The value.
	 * @param string $from  The format it is in.
	 * @param string $to    The format wanted.
	 *
	 * @return mixed The converted value.
	 *
	 * @throws InvalidArgumentException When no converter handles the pair.
	 *
	 * @spec openspec/changes/flow-mapping-functions-and-sync-nodes/specs/flow-sync-steps/spec.md#requirement-mappings-convert-between-document-formats-req-fss-002
	 */
	public function convert(mixed $value, string $from, string $to): mixed {
		$pair = self::pair(from: $from, to: $to);
		if (strtolower(trim($from)) === strtolower(trim($to))) {
			return $value;
		}

		if (isset($this->converters[$pair]) === false) {
			throw new InvalidArgumentException(
				sprintf('convertFormat() cannot convert "%s" to "%s"; known pairs: %s.', $from, $to, implode(', ', $this->pairs()))
			);
		}

		return $this->converters[$pair]->convert(value: $value);
	}//end convert()

	/**
	 * The registry key of a format pair.
	 *
	 * @param string $from The source format.
	 * @param string $to   The target format.
	 *
	 * @return string The key.
	 */
	private static function pair(string $from, string $to): string {
		return strtolower(trim($from)) . '>' . strtolower(trim($to));
	}//end pair()
}//end class
