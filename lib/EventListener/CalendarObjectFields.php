<?php

/**
 * Integriq calendar object fields.
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Reads the summary, start and end of the first VEVENT or VTODO from a
 * calendar object's iCalendar text (RFC 5545), so a calendar CloudEvent can
 * be filtered on what the appointment is and when it is. Line unfolding and
 * TEXT unescaping are done here; dates are kept exactly as stored (for
 * example `20261129T100000Z`, or a floating local time), because converting
 * a TZID-bound value needs the VTIMEZONE and a wrong conversion is worse than
 * the stored value. Properties of a nested component (a VALARM's own
 * SUMMARY) are not taken.
 *
 * @category EventListener
 * @package  OCA\Integriq\EventListener
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://www.Integriq.nl
 *
 * @spec openspec/changes/archive/2026-11-29-nextcloud-event-hub-verification/tasks.md
 */

declare(strict_types=1);

namespace OCA\Integriq\EventListener;

/**
 * Summary, start and end of a calendar object.
 *
 * @spec openspec/specs/nextcloud-event-triggers/spec.md#requirement-calendar-events-must-be-normalized-to-cloudevents-with-an-oca-stability-caveat-req-002
 */
final class CalendarObjectFields
{

	/**
	 * The iCalendar property each payload field reads.
	 */
	private const FIELDS = [
		'SUMMARY' => 'summary',
		'DTSTART' => 'dtstart',
		'DTEND'   => 'dtend',
	];

	/**
	 * The components whose fields are read.
	 */
	private const COMPONENTS = ['VEVENT', 'VTODO'];

	/**
	 * The fields found in the first VEVENT or VTODO. A field the component
	 * does not carry is left out, so an absent value is never sent as null.
	 *
	 * @param string $calendarData The calendar object's iCalendar text.
	 *
	 * @return array<string, string> Any of summary, dtstart and dtend.
	 *
	 * @spec openspec/changes/archive/2026-11-29-nextcloud-event-hub-verification/tasks.md
	 */
	public static function read(string $calendarData): array
	{
		$fields = [];
		// Depth inside the component being read: 0 outside it, 1 directly in it.
		$depth = 0;
		foreach (self::unfold(calendarData: $calendarData) as $line) {
			[$name, $value] = self::split(line: $line);
			if ($name === 'BEGIN') {
				$depth = self::enter(depth: $depth, component: strtoupper($value));
				continue;
			}

			if ($name === 'END' && $depth > 0) {
				$depth--;
				if ($depth === 0) {
					return $fields;
				}

				continue;
			}

			if ($depth === 1 && isset(self::FIELDS[$name]) === true && isset($fields[self::FIELDS[$name]]) === false) {
				$fields[self::FIELDS[$name]] = self::value(name: $name, value: $value);
			}
		}

		return $fields;

	}//end read()

	/**
	 * The depth after a BEGIN line.
	 *
	 * @param int    $depth     The depth before it.
	 * @param string $component The component it opens.
	 *
	 * @return int The depth after it.
	 */
	private static function enter(int $depth, string $component): int
	{
		if ($depth > 0) {
			return ($depth + 1);
		}

		if (in_array($component, self::COMPONENTS, true) === true) {
			return 1;
		}

		return 0;

	}//end enter()

	/**
	 * Content lines with folded continuations joined (RFC 5545 3.1).
	 *
	 * @param string $calendarData The iCalendar text.
	 *
	 * @return list<string> The unfolded lines.
	 */
	private static function unfold(string $calendarData): array
	{
		$text = preg_replace(pattern: "/\r?\n[ \t]/", replacement: '', subject: $calendarData);
		$lines = preg_split(pattern: "/\r?\n/", subject: (string) $text);

		return array_values(array_filter(array: (array) $lines, callback: static fn (string $line): bool => $line !== ''));

	}//end unfold()

	/**
	 * The upper-case property name and the raw value of a content line.
	 *
	 * @param string $line An unfolded content line.
	 *
	 * @return array{0: string, 1: string} Name (parameters dropped) and value.
	 */
	private static function split(string $line): array
	{
		$colon = strpos($line, ':');
		if ($colon === false) {
			return ['', ''];
		}

		$nameAndParameters = substr($line, 0, $colon);
		$name = explode(';', $nameAndParameters, 2)[0];

		return [strtoupper(trim($name)), substr($line, ($colon + 1))];

	}//end split()

	/**
	 * A property value as the payload carries it: SUMMARY unescaped (it is
	 * TEXT), dates as stored.
	 *
	 * @param string $name  The property name.
	 * @param string $value The raw value.
	 *
	 * @return string The value.
	 */
	private static function value(string $name, string $value): string
	{
		if ($name !== 'SUMMARY') {
			return trim($value);
		}

		return strtr($value, ['\\n' => "\n", '\\N' => "\n", '\\,' => ',', '\;' => ';', '\\\\' => '\\']);

	}//end value()
}//end class
