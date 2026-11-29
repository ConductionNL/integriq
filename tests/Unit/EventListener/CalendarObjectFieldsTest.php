<?php

/**
 * Unit tests for CalendarObjectFields.
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\EventListener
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

namespace OCA\Integriq\Tests\Unit\EventListener;

use OCA\Integriq\EventListener\CalendarObjectFields;
use PHPUnit\Framework\TestCase;

/**
 * The summary, start and end read from a calendar object's iCalendar text.
 */
class CalendarObjectFieldsTest extends TestCase
{

	/**
	 * A VEVENT's fields, with folding undone and TEXT unescaped; the VALARM
	 * nested in it and the VTIMEZONE before it do not leak in.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-11-29-nextcloud-event-hub-verification/tasks.md
	 */
	public function testReadsTheEventAndSkipsNestedComponents(): void {
		$ics = implode(
			separator: "\r\n",
			array: [
				'BEGIN:VCALENDAR',
				'BEGIN:VTIMEZONE',
				'TZID:Europe/Amsterdam',
				'BEGIN:STANDARD',
				'DTSTART:19701025T030000',
				'END:STANDARD',
				'END:VTIMEZONE',
				'BEGIN:VEVENT',
				'UID:abc',
				'DTSTART:20261130T090000Z',
				'SUMMARY:Spreekuur\; wijk',
				' noord\\nmet koffie',
				'BEGIN:VALARM',
				'SUMMARY:Reminder',
				'TRIGGER:-PT15M',
				'END:VALARM',
				'DTEND:20261130T100000Z',
				'END:VEVENT',
				'END:VCALENDAR',
				'',
			]
		);

		$this->assertSame(
			expected: ['dtstart' => '20261130T090000Z', 'summary' => "Spreekuur; wijknoord\nmet koffie", 'dtend' => '20261130T100000Z'],
			actual: (new CalendarObjectFields())->read(calendarData: $ics)
		);

	}//end testReadsTheEventAndSkipsNestedComponents()

	/**
	 * A VTODO is read as well; a field it does not carry is left out.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-11-29-nextcloud-event-hub-verification/tasks.md
	 */
	public function testReadsATodoAndLeavesAbsentFieldsOut(): void {
		$ics = "BEGIN:VCALENDAR\nBEGIN:VTODO\nsummary:Call back\nEND:VTODO\nBEGIN:VEVENT\nSUMMARY:Second\nEND:VEVENT\nEND:VCALENDAR\n";

		$this->assertSame(expected: ['summary' => 'Call back'], actual: (new CalendarObjectFields())->read(calendarData: $ics));

	}//end testReadsATodoAndLeavesAbsentFieldsOut()

	/**
	 * Text without a VEVENT or VTODO, or that is not iCalendar, gives nothing.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-11-29-nextcloud-event-hub-verification/tasks.md
	 */
	public function testNoComponentGivesNoFields(): void {
		$this->assertSame(expected: [], actual: (new CalendarObjectFields())->read(calendarData: "BEGIN:VCALENDAR\nSUMMARY:Calendar\nEND:VCALENDAR\n"));
		$this->assertSame(expected: [], actual: (new CalendarObjectFields())->read(calendarData: 'not a calendar'));
		$this->assertSame(expected: [], actual: (new CalendarObjectFields())->read(calendarData: ''));

	}//end testNoComponentGivesNoFields()
}//end class
