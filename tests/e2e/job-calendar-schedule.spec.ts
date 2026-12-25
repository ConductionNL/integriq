/*!
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Spec coverage: openspec/changes/archive/2026-11-24-automation-job-calendar-schedules/specs/job-scheduling/spec.md
 * (REQ-JCAL-001, a pull runs at seven on working days; REQ-JCAL-003, the
 * preview answers "which days").
 *
 * What is asserted: a job stores a calendar (weekdays, a time, a time zone and
 * a day-of-month rule) and the preview route answers its next five run times.
 * The Jobs form that used to set the calendar left with the Jobs page on
 * 7 Dec 2026 (flow-native-synchronization 3.4), so the calendar is seeded
 * through OpenRegister's object API.
 *
 * The job's `nextRun` is written by the run loop on the cron worker, not on
 * save (D3 in the change), and a browser cannot tick that worker. So the first test
 * asserts the stored calendar, and asks the preview route, which runs the same
 * calculator the run loop does, for the first slot of that calendar. The run
 * loop itself (an interval job unchanged, a failure waiting for the next slot,
 * an edited calendar picked up on the next tick), the date calculations (last
 * working day, skipped dates, daylight saving) and the job to flow generator
 * (REQ-JCAL-002, REQ-JCAL-004) are covered by PHPUnit on JobService,
 * JobCalendarSchedule and JobToFlowGenerator; their scenarios carry
 * `@e2e exclude`.
 *
 * Each test seeds its own disabled job through OpenRegister's object API and
 * deletes it again, so nothing depends on the seed data and nothing runs.
 */

import type { APIRequestContext } from '@playwright/test'

import { expect, request as playwrightRequest, test } from '@playwright/test'
import { APP_BASE } from './spec-coverage/_helpers.ts'
import { BASE_URL } from './support/baseUrl.ts'

const OR_BASE = '/index.php/apps/openregister/api/objects/integriq'
const PREVIEW_URL = `${APP_BASE}/api/jobs/schedule-preview`
const HEADERS = { 'OCS-APIRequest': 'true' }
const ZONE = 'Europe/Amsterdam'
const SYNCHRONIZATION_ACTION = 'OCA\\Integriq\\Service\\Job\\SynchronizationAction'
const OUTSIDER = 'e2e-job-calendar-outsider'
const OUTSIDER_PASSWORD = process.env.INTEGRIQ_E2E_DEV_PASS ?? 'Calendar-e2e-1!'

/** A run time as it reads on the wall clock of the calendar's time zone. */
interface WallClock {
	date: string
	year: number
	month: number
	day: number
	weekday: number
	time: string
}

/**
 * Seed one disabled synchronization job.
 *
 * @param request  The request fixture.
 * @param name     The job's name.
 * @param schedule The job's schedule, or undefined for an interval job.
 * @return The job's OpenRegister id.
 */
async function seedJob(
	request: APIRequestContext,
	name: string,
	schedule?: Record<string, unknown>,
): Promise<string> {
	const resp = await request.post(`${OR_BASE}/job`, {
		failOnStatusCode: false,
		headers: HEADERS,
		data: {
			name,
			description: 'Seeded by job-calendar-schedule.spec.ts',
			jobClass: SYNCHRONIZATION_ACTION,
			interval: 3600,
			isEnabled: false,
			...(schedule ? { schedule } : {}),
		},
	})
	expect([200, 201], await resp.text()).toContain(resp.status())
	const body = await resp.json()
	const id = body.id ?? body.uuid ?? body['@self']?.id
	expect(typeof id, 'the seeded job has an id').toBe('string')

	return id as string
}

/**
 * The stored job.
 *
 * @param request The request fixture.
 * @param id      The job's OpenRegister id.
 * @return The job object.
 */
async function storedJob(
	request: APIRequestContext,
	id: string,
): Promise<Record<string, unknown>> {
	const resp = await request.get(`${OR_BASE}/job/${id}`, {
		failOnStatusCode: false,
		headers: HEADERS,
	})
	expect(resp.status()).toBe(200)

	return resp.json()
}

/**
 * Ask the preview route for the next five run times of a calendar.
 *
 * @param request  The request fixture.
 * @param schedule The calendar.
 * @return The run times, ISO 8601.
 */
async function previewRuns(
	request: APIRequestContext,
	schedule: unknown,
): Promise<string[]> {
	const resp = await request.post(PREVIEW_URL, {
		failOnStatusCode: false,
		headers: HEADERS,
		data: { schedule },
	})
	expect(resp.status(), await resp.text()).toBe(200)

	return (await resp.json()).runs as string[]
}

/**
 * The ISO weekday of a calendar date, 1 for Monday to 7 for Sunday.
 *
 * @param year  The year.
 * @param month The month, 1 to 12.
 * @param day   The day of the month.
 * @return The ISO weekday.
 */
function isoWeekday(year: number, month: number, day: number): number {
	const weekday = new Date(Date.UTC(year, month - 1, day)).getUTCDay()

	return weekday === 0 ? 7 : weekday
}

/**
 * A moment as it reads on the wall clock of a time zone.
 *
 * @param moment The moment, as a Date or an ISO 8601 string.
 * @param zone   The IANA time zone.
 * @return The wall clock reading.
 */
function wallClock(moment: Date | string, zone: string): WallClock {
	const parts = Object.fromEntries(
		new Intl.DateTimeFormat('en-GB', {
			timeZone: zone,
			year: 'numeric',
			month: '2-digit',
			day: '2-digit',
			hour: '2-digit',
			minute: '2-digit',
			hourCycle: 'h23',
		})
			.formatToParts(new Date(moment))
			.map((part) => [part.type, part.value]),
	)
	const year = Number(parts.year)
	const month = Number(parts.month)
	const day = Number(parts.day)

	return {
		date: `${parts.year}-${parts.month}-${parts.day}`,
		year,
		month,
		day,
		weekday: isoWeekday(year, month, day),
		time: `${parts.hour}:${parts.minute}`,
	}
}

/**
 * The date of the first Monday-to-Friday 07:00 slot after a moment, in a zone.
 *
 * @param now  The moment.
 * @param zone The IANA time zone.
 * @return The date, YYYY-MM-DD.
 */
function nextWorkingDayAtSeven(now: Date, zone: string): string {
	const today = wallClock(now, zone)
	for (let offset = 0; offset < 8; offset++) {
		const candidate = new Date(
			Date.UTC(today.year, today.month - 1, today.day + offset),
		)
		const weekday = candidate.getUTCDay()
		const isWorkingDay = weekday >= 1 && weekday <= 5
		const stillAhead = offset > 0 || today.time < '07:00'
		if (isWorkingDay && stillAhead) {
			return candidate.toISOString().slice(0, 10)
		}
	}

	throw new Error('no working day within a week')
}

/**
 * The first Monday-to-Friday day number of a month.
 *
 * @param year  The year.
 * @param month The month, 1 to 12.
 * @return The day number.
 */
function firstWorkingDay(year: number, month: number): number {
	let day = 1
	while (isoWeekday(year, month, day) > 5) {
		day++
	}

	return day
}

/**
 * A request context logged in as one account, with no admin session.
 *
 * @param userId The account id.
 * @return A context the caller must dispose.
 */
async function asAccount(userId: string): Promise<APIRequestContext> {
	return playwrightRequest.newContext({
		baseURL: BASE_URL,
		storageState: { cookies: [], origins: [] },
		httpCredentials: {
			username: userId,
			password: OUTSIDER_PASSWORD,
			send: 'always',
		},
		extraHTTPHeaders: HEADERS,
	})
}

test.describe('automation-job-calendar-schedules: the stored calendar and its preview', () => {
	const seeded: string[] = []

	test.afterEach(async ({ request }) => {
		for (const id of seeded.splice(0)) {
			await request.delete(`${OR_BASE}/job/${id}`, {
				failOnStatusCode: false,
				headers: HEADERS,
			})
		}
	})

	// The Jobs page that hosted the schedule section was retired on 7 Dec 2026
	// (flow-native-synchronization 3.4; a job runs as a trigger-schedule
	// flow). The calendar a job stores and the preview route that answers
	// "which days" are what these scenarios assert, so they now seed the
	// calendar through OpenRegister's object API instead of the form.

	// @e2e job-scheduling::a-pull-runs-at-seven-on-working-days
	test('a synchronization job set to working days at seven runs next on a weekday at 07:00 Amsterdam time', async ({
		request,
	}) => {
		const name = `e2e-calendar-weekdays-${Date.now()}`
		const id = await seedJob(request, name, {
			type: 'calendar',
			weekdays: [1, 2, 3, 4, 5],
			times: ['07:00'],
			timeZone: ZONE,
		})
		seeded.push(id)

		const schedule = (await storedJob(request, id)).schedule
		expect(schedule).toMatchObject({
			type: 'calendar',
			weekdays: [1, 2, 3, 4, 5],
			times: ['07:00'],
			timeZone: ZONE,
		})

		const expectedDate = nextWorkingDayAtSeven(new Date(), ZONE)
		const runs = await previewRuns(request, schedule)
		expect(runs).toHaveLength(5)

		const first = wallClock(runs[0], ZONE)
		expect(first.date, 'the first run is the next weekday').toBe(expectedDate)
		expect(first.time, 'at seven, Amsterdam time').toBe('07:00')
		for (const run of runs) {
			const slot = wallClock(run, ZONE)
			expect(
				slot.weekday,
				`${run} falls on a working day`,
			).toBeLessThanOrEqual(5)
			expect(slot.time, `${run} is at 07:00 Amsterdam time`).toBe('07:00')
		}
	})

	// @e2e job-scheduling::the-preview-answers-which-days
	test('a first-working-day rule previews the next five first working days at 06:00', async ({
		request,
	}) => {
		const schedule = {
			type: 'calendar',
			weekdays: [1, 2, 3, 4, 5, 6, 7],
			dayOfMonth: 'firstWorkingDay',
			times: ['06:00'],
			timeZone: ZONE,
			skipDates: [],
		}
		const runs = await previewRuns(request, schedule)
		expect(runs).toHaveLength(5)

		let previous: WallClock | null = null
		for (const run of runs) {
			const slot = wallClock(run, ZONE)
			expect(slot.time, `${run} is at 06:00 Amsterdam time`).toBe('06:00')
			expect(slot.day, `${run} is the first working day of its month`).toBe(
				firstWorkingDay(slot.year, slot.month),
			)
			if (previous !== null) {
				const monthsApart =
					(slot.year - previous.year) * 12 + (slot.month - previous.month)
				expect(monthsApart, 'no month is skipped').toBe(1)
			}
			previous = slot
		}
	})

	test('the preview route refuses an account without the preview action', async ({
		request,
	}) => {
		// The route-level gate; the action check itself is covered by PHPUnit
		// on JobsController. A plain account holds no `job.schedule-preview`.
		await request.post('/ocs/v2.php/cloud/users?format=json', {
			failOnStatusCode: false,
			headers: HEADERS,
			form: { userid: OUTSIDER, password: OUTSIDER_PASSWORD },
		})
		const outsider = await asAccount(OUTSIDER)
		try {
			const resp = await outsider.post(PREVIEW_URL, {
				failOnStatusCode: false,
				data: {
					schedule: {
						type: 'calendar',
						weekdays: [1],
						times: ['07:00'],
						timeZone: ZONE,
					},
				},
			})
			expect(resp.status()).toBe(403)
		} finally {
			await outsider.dispose()
			await request.delete(`/ocs/v2.php/cloud/users/${OUTSIDER}?format=json`, {
				failOnStatusCode: false,
				headers: HEADERS,
			})
		}
	})
})
