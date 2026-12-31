/*!
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Spec coverage: openspec/specs/environments-and-promotion/spec.md
 * (a failed promotion shows in the history).
 *
 * Operations > Promotions is a read-only list of promotion_audit objects. A
 * failed promotion must read From, To, Outcome `failed` and its message.
 */

import { expect, test } from '@playwright/test'
import { APP_BASE } from './spec-coverage/_helpers.ts'

const OR_BASE = '/index.php/apps/openregister/api/objects/integriq'
const OCS = { 'OCS-APIRequest': 'true' }
const RUN = Date.now().toString(36)
const FROM = `e2e-test-${RUN}`
const TO = `e2e-prod-${RUN}`
const MESSAGE = `Target refused the bundle ${RUN}`

test.describe('promotions history', () => {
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
		const resp = await api.post(`${OR_BASE}/promotion_audit`, {
			failOnStatusCode: false,
			data: {
				configurationId: `e2e-config-${RUN}`,
				fromEnvironmentSlug: FROM,
				toEnvironmentSlug: TO,
				outcome: 'failed',
				message: MESSAGE,
				actorUid: 'admin',
				startedAt: new Date().toISOString(),
			},
		})
		expect(
			resp.status(),
			`seeding a failed promotion: ${await resp.text()}`,
		).toBeLessThan(300)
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
			await api.delete(`${OR_BASE}/promotion_audit/${id}`, {
				failOnStatusCode: false,
			})
		await api.dispose()
	})

	// @e2e environments-and-promotion::a-failed-promotion-shows-in-the-history
	test('a failed promotion shows From, To, Outcome failed and its message', async ({
		page,
	}) => {
		await page.goto(`${APP_BASE}/promotions`, { waitUntil: 'domcontentloaded' })
		const row = page.getByRole('row').filter({ hasText: MESSAGE })
		await expect(row).toBeVisible({ timeout: 20_000 })
		await expect(row).toContainText(FROM)
		await expect(row).toContainText(TO)
		await expect(row).toContainText('failed')
	})
})
