<?php

/**
 * The cursor an incremental synchronization renders into its request.
 *
 * @category Service
 * @package  OCA\Integriq\Service\Synchronization
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * @link https://www.integriq.nl
 */

declare(strict_types=1);

namespace OCA\Integriq\Service\Synchronization;

use DateInterval;
use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use Adbar\Dot;
use Exception;
use InvalidArgumentException;
use UnexpectedValueException;

/**
 * The stored watermark becomes the request's cursor:
 *
 * - without a stored watermark, `sourceConfig.backfillFrom` is the cursor of the first run;
 * - `sourceConfig.cursorOverlap` (an ISO 8601 duration such as `PT5M`) is subtracted
 *   from a stored watermark that reads as a date, so a record changed while the
 *   previous run read is fetched again rather than missed.
 *
 * Templates get the cursor twice: `cursor` as a string (the stored value as
 * stored, or ISO 8601 once an overlap shifted it) and `cursorDate` as a date
 * (null when the cursor is not a date). Twig's `date` filter reads either, so
 * `{{ cursorDate|date('Y/m/d H:i', 'Europe/Amsterdam') }}` formats it for an API
 * that wants its own date shape. A non-date watermark (an id, a token) passes
 * through untouched.
 *
 * @spec openspec/changes/source-sync-generics/specs/source-management/spec.md#requirement-the-incremental-cursor-overlaps-and-backfills-req-src-cursor
 */
final class IncrementalCursor {

	/**
	 * The cursor as a string.
	 *
	 * @var string
	 */
	public readonly string $value;

	/**
	 * The cursor as a date, or null when it is not one.
	 *
	 * @var DateTimeImmutable|null
	 */
	public readonly ?DateTimeImmutable $date;

	/**
	 * Settle the cursor from the stored watermark and the synchronization's sourceConfig.
	 *
	 * @param string|null          $watermark    The stored `cursorWatermark`.
	 * @param array<string, mixed> $sourceConfig The synchronization's sourceConfig.
	 *
	 * @throws InvalidArgumentException When `cursorOverlap` is not an ISO 8601 duration.
	 */
	public function __construct(?string $watermark, array $sourceConfig) {
		$stored = trim((string)$watermark);
		if ($stored === '') {
			$backfill = trim((string)($sourceConfig['backfillFrom'] ?? ''));
			$this->value = $backfill;
			$this->date = self::parse(value: $backfill);
			return;
		}

		$date = self::parse(value: $stored);
		$overlap = self::overlap(sourceConfig: $sourceConfig);
		if ($date === null || $overlap === null) {
			$this->value = $stored;
			$this->date = $date;
			return;
		}

		$this->date = $date->sub($overlap);
		$this->value = $this->date->format(DateTimeInterface::ATOM);
	}//end __construct()

	/**
	 * The highest `sourceConfig.cursorField` value across the records read, or null when there is nothing to take it from.
	 *
	 * The maximum over every record, not the last one, so pages read out of
	 * order cannot move the watermark back. A record without the field fails
	 * loudly: skipping it could leave a watermark that skips its siblings on
	 * every later run.
	 *
	 * @param array<string, mixed> $sourceConfig The synchronization's sourceConfig.
	 * @param array<int, mixed>    $records      The records read.
	 *
	 * @return string|null The new watermark, or null without a `cursorField` or without records.
	 *
	 * @throws UnexpectedValueException When a record has no value at `cursorField`.
	 *
	 * @spec openspec/specs/synchronization-engine/spec.md#requirement-cursor-watermark-advances-only-after-a-complete-successful-fetch-req-017
	 */
	public static function highWatermark(array $sourceConfig, array $records): ?string {
		$cursorField = trim((string)($sourceConfig['cursorField'] ?? ''));
		if ($cursorField === '' || $records === []) {
			return null;
		}

		$highest = null;
		foreach ($records as $record) {
			if (is_array($record) === false) {
				continue;
			}

			$value = self::cursorValue(record: $record, cursorField: $cursorField);
			if ($highest === null || $value > $highest) {
				$highest = $value;
			}
		}

		return $highest;
	}//end highWatermark()

	/**
	 * The cursor field's value in one record, as a string.
	 *
	 * @param array<string, mixed> $record The record.
	 * @param string $cursorField The dotted path of the cursor field.
	 *
	 * @return string The value, JSON encoded when it is not a scalar.
	 *
	 * @throws UnexpectedValueException When the record has no value at the cursor field.
	 */
	private static function cursorValue(array $record, string $cursorField): string {
		$value = (new Dot($record))->get($cursorField);
		if ($value === null) {
			throw new UnexpectedValueException('Could not find cursor field in object for key: ' . $cursorField);
		}

		if (is_scalar($value) === false) {
			$value = json_encode($value);
		}

		return (string)$value;
	}//end cursorValue()

	/**
	 * The `{{ cursor }}` and `{{ cursorDate }}` template values.
	 *
	 * @return array{cursor: string, cursorDate: DateTimeImmutable|null}
	 */
	public function templateValues(): array {
		return ['cursor' => $this->value, 'cursorDate' => $this->date];
	}//end templateValues()

	/**
	 * A date from a cursor value that reads as one, or null.
	 *
	 * Only a value with a calendar date in it counts: a numeric id or an
	 * opaque token must not be read as a timestamp.
	 *
	 * @param string $value The value.
	 *
	 * @return DateTimeImmutable|null
	 */
	private static function parse(string $value): ?DateTimeImmutable {
		if (preg_match('/^\d{4}-\d{2}-\d{2}/', $value) !== 1) {
			return null;
		}

		try {
			return new DateTimeImmutable($value, new DateTimeZone('UTC'));
		} catch (Exception) {
			return null;
		}
	}//end parse()

	/**
	 * The configured overlap, or null when none is set.
	 *
	 * @param array<string, mixed> $sourceConfig The synchronization's sourceConfig.
	 *
	 * @return DateInterval|null
	 *
	 * @throws InvalidArgumentException When the overlap is not an ISO 8601 duration.
	 */
	private static function overlap(array $sourceConfig): ?DateInterval {
		$overlap = trim((string)($sourceConfig['cursorOverlap'] ?? ''));
		if ($overlap === '') {
			return null;
		}

		try {
			return new DateInterval($overlap);
		} catch (Exception) {
			throw new InvalidArgumentException('sourceConfig.cursorOverlap "' . $overlap . '" is not an ISO 8601 duration such as PT5M');
		}
	}//end overlap()
}//end class
