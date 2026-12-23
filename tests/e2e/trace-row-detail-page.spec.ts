/*!
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Spec coverage: openspec/specs/app-shell-and-logs-ui/spec.md
 * (REQ-SHELLUI-005, a log whose detail surface is a real page navigates to it:
 * an execution_trace row opens TraceDetail, not a read-only dialog).
 *
 * One execution_trace is seeded through OpenRegister's object API as admin with a run-unique
 * entryPointId so the row can be found however many other traces the instance holds.
 */

import type { ApiClient } from './workflows/_fixture.ts'

import { expect, test } from '@playwright/test'
import { randomUUID } from 'crypto'
import { APP_BASE } from './spec-coverage/_helpers.ts'
import { createObject, makeApiClient, makeRunId } from './workflows/_fixture.ts'

const RUN = makeRunId()
const ENTRY = `e2e-trace-entry-${RUN}`
const TRACE_ID = randomUUID()

let api: ApiClient

test.beforeAll(async ({ browser, baseURL }) => {
	api = await makeApiClient(browser, baseURL!)
	const now = new Date().toISOString()
	await createObject(api, 'execution_trace', {
		traceId: TRACE_ID,
		entryPoint: 'sync',
		entryPointId: ENTRY,
		status: 'failed',
		triggeredBy: 'manual',
		startedAt: now,
		finishedAt: now,
		durationMs: 12,
		steps: [],
		created: now,
	})
})

test.afterAll(async () => {
	await api?.dispose()
})

test.describe('app-shell-and-logs-ui: a log row with a purpose-built detail page', () => {
	// @e2e app-shell-and-logs-ui::a-log-whose-detail-surface-is-a-real-page-navigates-to-it
	test('clicking a trace row opens the Trace page, not a dialog', async ({
		page,
	}) => {
		await page.goto(`${APP_BASE}/traces`)
		await expect(page.getByTestId('cn-logs-page')).toBeVisible({
			timeout: 30_000,
		})
		const row = page.locator('tr', { hasText: 'Failed' }).first()
		await expect(row).toBeVisible({ timeout: 30_000 })

		await row.locator('td').nth(1).click()

		await expect(page).toHaveURL(/\/traces\/[^/?]+$/, { timeout: 30_000 })
		await expect(page.locator('[role="dialog"]')).toHaveCount(0)
		await expect(page.getByTestId('cn-logs-page')).toHaveCount(0)
		await expect(
			page.getByRole('button', { name: /replay/i }).first(),
		).toBeVisible({ timeout: 30_000 })
	})
})
