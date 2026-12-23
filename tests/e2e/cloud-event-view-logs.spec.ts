/*!
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Spec coverage: openspec/specs/app-shell-and-logs-ui/spec.md
 * (an unfilterable log page lists everything rather than nothing).
 *
 * A cloud event row's "View logs" action lands on /cloud-events/logs with NO
 * query param (call_log declares no event field, so a param would match
 * nothing), and the page lists the stored call log rows instead of an empty table.
 */

import { expect, test } from '@playwright/test'
import { APP_BASE } from './spec-coverage/_helpers.ts'

const OR_BASE = '/index.php/apps/openregister/api/objects/integriq'
const HEADERS = { 'OCS-APIRequest': 'true' }
const RUN = `e2e-cevl-${Date.now()}`
const seeded: Array<[string, string]> = []

async function seed(
	request: any,
	schema: string,
	data: Record<string, unknown>,
): Promise<void> {
	const resp = await request.post(`${OR_BASE}/${schema}`, {
		failOnStatusCode: false,
		headers: HEADERS,
		data,
	})
	expect(resp.status(), `seeding a ${schema} must succeed`).toBeLessThan(300)
	const row = await resp.json()
	seeded.push([schema, String(row.id ?? row['@self']?.id)])
}

test.describe('app-shell-and-logs-ui: cloud event View logs', () => {
	test.beforeAll(async ({ request }) => {
		await seed(request, 'event', {
			source: 'e2e',
			type: 'e2e.viewlogs',
			subject: RUN,
		})
		await seed(request, 'call_log', {
			direction: 'outbound',
			statusCode: 200,
			statusMessage: `${RUN} unrelated call`,
			request: { method: 'GET', url: 'https://brp.e2e.invalid/ping' },
		})
	})

	test.afterAll(async ({ request }) => {
		for (const [schema, id] of seeded) {
			await request.delete(`${OR_BASE}/${schema}/${id}`, {
				failOnStatusCode: false,
				headers: HEADERS,
			})
		}
	})

	// @e2e app-shell-and-logs-ui::an-unfilterable-log-page-lists-everything-rather-than-nothing
	test('"View logs" on a cloud event opens the unfiltered logs page and it is not empty', async ({
		page,
	}) => {
		await page.goto(`${APP_BASE}/cloud-events/events`, {
			waitUntil: 'domcontentloaded',
		})
		const search = page.getByPlaceholder('Type to search…')
		if (!(await search.isVisible({ timeout: 10_000 }).catch(() => false))) {
			await page.getByRole('button', { name: 'Search and columns' }).click()
		}
		await search.fill(RUN)
		const row = page.locator('tr', { hasText: RUN }).first()
		await expect(row).toBeVisible({ timeout: 30_000 })
		await row
			.getByRole('button', { name: /Actions/i })
			.first()
			.click()
		await page.getByRole('menuitem', { name: 'View logs' }).click()

		await expect(page).toHaveURL(/\/cloud-events\/logs/, { timeout: 15_000 })
		// Only the page's default time window may ride along; nothing that scopes to the event.
		const params = [...new URL(page.url()).searchParams.keys()]
		expect(
			params.filter(
				(key) => !key.startsWith('created[') && !key.startsWith('_'),
			),
			page.url(),
		).toEqual([])
		const logs = page.getByTestId('cn-logs-page')
		await expect(logs).toBeVisible({ timeout: 30_000 })
		await expect(logs.getByText(`${RUN} unrelated call`)).toBeVisible({
			timeout: 30_000,
		})
	})
})
