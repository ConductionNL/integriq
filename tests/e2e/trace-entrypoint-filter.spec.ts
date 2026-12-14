import { expect, test } from '@playwright/test'
/*
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Spec coverage: openspec/specs/execution-trace/spec.md (the entryPoint filter).
 *
 * The Traces list carries an "Entry point" select. It must be reachable by its
 * accessible name, and choosing an entry point must narrow the list to the
 * traces of that kind.
 */
import { randomUUID } from 'node:crypto'
import { APP_BASE } from './spec-coverage/_helpers.ts'

const OR_BASE = '/index.php/apps/openregister/api/objects/integriq'
const OCS = { 'OCS-APIRequest': 'true' }

test.describe('traces list: entry point filter', () => {
	const created: string[] = []
	const jobTrace = randomUUID()
	const eventTrace = randomUUID()

	test.beforeAll(async ({ playwright, baseURL }) => {
		const api = await playwright.request.newContext({
			baseURL: baseURL!,
			httpCredentials: {
				username: process.env.NC_ADMIN_USER ?? 'admin',
				password: process.env.NC_ADMIN_PASS ?? 'admin',
			},
			extraHTTPHeaders: OCS,
		})
		for (const [traceId, entryPoint] of [
			[jobTrace, 'job'],
			[eventTrace, 'event'],
		]) {
			const resp = await api.post(`${OR_BASE}/execution_trace`, {
				failOnStatusCode: false,
				data: {
					traceId,
					entryPoint,
					status: 'success',
					startedAt: new Date().toISOString(),
				},
			})
			expect(resp.status(), `seeding ${entryPoint} trace`).toBeLessThan(300)
			const body = await resp.json()
			created.push(String(body.id ?? body.uuid ?? body['@self']?.id))
		}
		await api.dispose()
	})

	test.afterAll(async ({ playwright, baseURL }) => {
		const api = await playwright.request.newContext({
			baseURL: baseURL!,
			httpCredentials: {
				username: process.env.NC_ADMIN_USER ?? 'admin',
				password: process.env.NC_ADMIN_PASS ?? 'admin',
			},
			extraHTTPHeaders: OCS,
		})
		for (const id of created) {
			await api.delete(`${OR_BASE}/execution_trace/${id}`, {
				failOnStatusCode: false,
			})
		}
		await api.dispose()
	})

	// @e2e execution-trace::the-entrypoint-filter-uses-a-labeled-ncselect
	test('the Entry point filter is labelled and narrows the list to that entry point', async ({
		page,
	}) => {
		await page.goto(`${APP_BASE}/traces`, { waitUntil: 'domcontentloaded' })
		const filter = page.getByRole('combobox', { name: 'Entry point' })
		await expect(filter).toBeVisible({ timeout: 20_000 })
		const table = page.getByRole('table')
		// Both seeded traces are listed before the filter is used.
		await expect(
			table.getByRole('row').filter({ hasText: 'event' }).first(),
		).toBeVisible({ timeout: 20_000 })
		await expect(
			table.getByRole('row').filter({ hasText: 'job' }).first(),
		).toBeVisible()
		await filter.click()
		await page.getByRole('option', { name: 'Job' }).click()
		await expect(
			table.getByRole('row').filter({ hasText: 'event' }),
		).toHaveCount(0, { timeout: 20_000 })
		await expect(
			table.getByRole('row').filter({ hasText: 'job' }).first(),
		).toBeVisible()
	})
})
