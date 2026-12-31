/*!
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Spec coverage: openspec/specs/data-residency/spec.md
 * (a host nobody declared shows up).
 *
 * An outbound call to a host no source covers is listed on the outbound
 * destinations page with no source and zone `unknown`.
 */

import { expect, test } from '@playwright/test'
import { APP_BASE } from './spec-coverage/_helpers.ts'

const OR_BASE = '/index.php/apps/openregister/api/objects/integriq'
const OCS = { 'OCS-APIRequest': 'true' }
const RUN = Date.now().toString(36)
const HOST = `undeclared-${RUN}.e2e.invalid`

test.describe('outbound destinations: undeclared host', () => {
	let id = ''

	test.beforeAll(async ({ playwright, baseURL }) => {
		const api = await playwright.request.newContext({
			baseURL: baseURL!,
			httpCredentials: {
				username: process.env.NC_ADMIN_USER ?? 'admin',
				password: process.env.NC_ADMIN_PASS ?? 'admin',
			},
			extraHTTPHeaders: OCS,
		})
		const resp = await api.post(`${OR_BASE}/call_log`, {
			failOnStatusCode: false,
			data: {
				direction: 'outbound',
				sourceId: null,
				created: new Date().toISOString(),
				request: { url: `https://${HOST}/v1/ping`, method: 'GET' },
			},
		})
		expect(resp.status(), await resp.text()).toBeLessThan(300)
		const body = await resp.json()
		id = String(body.id ?? body.uuid ?? body['@self']?.id)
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
		if (id)
			await api.delete(`${OR_BASE}/call_log/${id}`, {
				failOnStatusCode: false,
			})
		await api.dispose()
	})

	// @e2e data-residency::a-host-nobody-declared-shows-up
	test('a call to an undeclared host is listed with zone unknown', async ({
		page,
	}) => {
		await page.goto(`${APP_BASE}/egress-destinations`, {
			waitUntil: 'domcontentloaded',
		})
		const row = page
			.getByTestId('egress-table')
			.getByRole('row')
			.filter({ hasText: HOST })
		await expect(row).toBeVisible({ timeout: 20_000 })
		await expect(row).toContainText(/unknown/i)
	})
})
