/*
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Spec coverage: openspec/specs/app-shell-and-logs-ui/spec.md
 * (REQ-SHELLUI-005, a log page whose rows carry no field linking back to the parent
 * lists everything: call_log declares no event FK, so a cloud event's "View logs"
 * opens the unfiltered Cloud event logs page and pushes no query param).
 *
 * One event is seeded through OpenRegister's object API as admin with a run-unique
 * subject, so its row can be found however many events the instance holds.
 */

import type { ApiClient } from './workflows/_fixture.ts'

import { expect, test } from '@playwright/test'
import { APP_BASE } from './spec-coverage/_helpers.ts'
import { createObject, makeApiClient, makeRunId } from './workflows/_fixture.ts'

const RUN = makeRunId()
const SUBJECT = `e2e-unfiltered-logs-${RUN}`

let api: ApiClient

test.beforeAll(async ({ browser, baseURL }) => {
	api = await makeApiClient(browser, baseURL!)
	await createObject(api, 'event', {
		source: `/e2e/${RUN}`,
		type: 'nl.conduction.e2e.unfiltered',
		specversion: '1.0',
		subject: SUBJECT,
		time: new Date().toISOString(),
		status: 'pending',
	})
})

test.afterAll(async () => {
	await api?.dispose()
})

test.describe('app-shell-and-logs-ui: an unfilterable log page', () => {
	// @e2e app-shell-and-logs-ui::an-unfilterable-log-page-lists-everything-rather-than-nothing
	test('"View logs" on a cloud event opens the unfiltered Cloud event logs page', async ({ page }) => {
		await page.goto(`${APP_BASE}/cloud-events/events`, { waitUntil: 'domcontentloaded' })

		const search = page.getByPlaceholder('Type to search…')
		if (!(await search.isVisible({ timeout: 10_000 }).catch(() => false))) {
			await page.getByRole('button', { name: 'Search and columns' }).click()
		}
		await search.fill(SUBJECT)

		const row = page.locator('tr', { hasText: SUBJECT }).first()
		await expect(row).toBeVisible({ timeout: 30_000 })
		await row.getByRole('button', { name: /Actions/i }).first().click()
		await page.getByRole('menuitem', { name: 'View logs' }).click()

		// The unfiltered page: the path, and no param scoping it to the event (one would
		// match no call_log row and render an empty table). The page's own default time
		// window (created[gte] / created[lte]) is the only query it may carry.
		await expect(page).toHaveURL(/\/cloud-events\/logs(\?|$)/, { timeout: 15_000 })
		const keys = [...new URL(page.url()).searchParams.keys()]
		expect(keys.filter((key) => !/^created\[(gte|lte)\]$/.test(key)), page.url()).toEqual([])
		await expect(page.getByTestId('cn-logs-page')).toBeVisible({ timeout: 30_000 })
	})
})
