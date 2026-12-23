/*!
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Spec coverage: openspec/specs/outbound-call-log/spec.md (no investigation
 * window, no body). An administrator fires a call by hand, with a body, at a
 * source without an open window whose upstream answers an error with a body;
 * the record keeps the status and timing and stores neither body.
 */

import { expect, test } from '@playwright/test'
import { BASE_URL } from './support/baseUrl.ts'

const OBJECTS = '/index.php/apps/openregister/api/objects/integriq'

// A cookie-session API call without this header fails Nextcloud's CSRF check (412).
test.use({ extraHTTPHeaders: { 'OCS-APIRequest': 'true' } })

test.describe('call log without an investigation window', () => {
	let sourceId = ''

	test.afterEach(async ({ request }) => {
		if (sourceId !== '') {
			await request.delete(`${OBJECTS}/source/${sourceId}`, {
				failOnStatusCode: false,
			})
			sourceId = ''
		}
	})

	// @e2e outbound-call-log::a-failure-outside-a-window-keeps-no-body
	test('a failed call outside a window keeps status and timing, not bodies', async ({
		page,
		request,
	}) => {
		const name = `E2E no window ${Date.now()}`
		const marker = `e2e-body-marker-${Date.now()}`
		// The instance under test answers an unknown app route with an error and
		// a body (ci-seed puts this host on egress_allowed_hosts).
		const seed = await request.post(`${OBJECTS}/source`, {
			data: {
				name,
				version: '1.0.0',
				location: `${new URL(BASE_URL).origin}/index.php/apps/integriq/api`,
				type: 'api',
				isEnabled: true,
			},
			failOnStatusCode: false,
		})
		expect(seed.status(), 'seeding a source must succeed').toBeLessThan(300)
		const seeded = await seed.json()
		sourceId = String(seeded.id ?? seeded.uuid ?? seeded['@self']?.id)

		await page.goto('/index.php/apps/integriq/sources/logs')
		await page
			.getByRole('button', { name: 'Fire a call by hand' })
			.click({ timeout: 30_000 })
		const dialog = page.getByRole('dialog', { name: 'Fire a call by hand' })
		await expect(dialog).toBeVisible()

		await dialog.getByRole('combobox', { name: 'Source to call' }).click()
		await page.keyboard.type(name)
		await page.getByRole('option').filter({ hasText: name }).first().click()
		await dialog
			.getByRole('textbox', { name: 'Endpoint, relative to the source' })
			.fill('/e2e-no-such-route')
		await dialog
			.getByRole('textbox', { name: 'Body, as JSON' })
			.fill(JSON.stringify({ probe: marker }))
		await dialog.getByRole('button', { name: 'Send' }).click()
		await expect(dialog.getByRole('status')).toBeVisible({ timeout: 30_000 })

		const logs = await request.get(
			`${OBJECTS}/call_log?source=${sourceId}&_limit=10`,
		)
		expect(logs.ok()).toBeTruthy()
		const rows = (await logs.json()).results ?? []
		// The engine's own record and the hand-fired record both name the source.
		expect(rows.length, 'the hand-fired call is logged').toBeGreaterThan(0)
		const engine = rows.find(
			(row: { request?: { url?: string } }) => row.request?.url !== undefined,
		)
		expect(engine, 'the engine recorded the dispatched call').toBeTruthy()
		expect(Number(engine.statusCode)).toBeGreaterThanOrEqual(400)
		expect(Number(engine.response?.responseTime ?? 0)).toBeGreaterThan(0)

		for (const row of rows) {
			expect(row.bodyCaptured).toBe(false)
			expect(row.request?.body ?? null).toBeNull()
			expect(row.response?.body ?? null).toBeNull()
			expect(JSON.stringify(row.request ?? {})).not.toContain(marker)
			expect(JSON.stringify(row.response ?? {})).not.toContain(marker)
		}
	})
})
