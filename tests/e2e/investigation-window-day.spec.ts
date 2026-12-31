/*!
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Spec coverage: openspec/specs/outbound-call-log/spec.md (an administrator
 * investigates a partner for a day). From the source page she opens a
 * 24-hour investigation window with a reason; the next call to that source
 * keeps its bodies and says so, and the source's audit trail names her and
 * the reason.
 */

import { expect, test } from '@playwright/test'
import { BASE_URL } from './support/baseUrl.ts'

const OBJECTS = '/index.php/apps/openregister/api/objects/integriq'
const API = '/index.php/apps/integriq/api'

// A cookie-session API call without this header fails Nextcloud's CSRF check (412).
test.use({ extraHTTPHeaders: { 'OCS-APIRequest': 'true' } })

test.describe('investigation window for a day', () => {
	let sourceId = ''

	test.afterEach(async ({ request }) => {
		if (sourceId !== '') {
			await request.delete(`${API}/sources/${sourceId}/body-capture`, {
				failOnStatusCode: false,
			})
			await request.delete(`${OBJECTS}/source/${sourceId}`, {
				failOnStatusCode: false,
			})
			sourceId = ''
		}
	})

	// @e2e outbound-call-log::an-administrator-investigates-a-partner-for-a-day
	test('a 24-hour window keeps bodies and is on the source audit trail', async ({
		page,
		request,
	}) => {
		const reason = `melding 4711: verkeerde zaaktypen ${Date.now()}`
		const name = `E2E zgw-zaken ${Date.now()}`
		// The instance under test is the partner: its status.php answers with a body.
		const seed = await request.post(`${OBJECTS}/source`, {
			data: {
				name,
				version: '1.0.0',
				location: `${new URL(BASE_URL).origin}/status.php`,
				type: 'api',
				isEnabled: true,
			},
			failOnStatusCode: false,
		})
		expect(seed.status(), 'seeding a source must succeed').toBeLessThan(300)
		const seeded = await seed.json()
		sourceId = String(seeded.id ?? seeded.uuid ?? seeded['@self']?.id)

		await page.goto(`/index.php/apps/integriq/sources/${sourceId}`)
		await expect(page.getByTestId('body-capture-state')).toHaveText(
			/No investigation window is open/,
			{ timeout: 30_000 },
		)
		// Let the detail page load the source before the window is written: its
		// name renders only once the object read is back (ADR-074 rule 4:
		// networkidle never settles on Nextcloud).
		await expect(page.getByText(name).first()).toBeVisible({ timeout: 30_000 })
		await page.getByTestId('body-capture-open').click()
		await page.getByTestId('body-capture-hours').fill('24')
		await page.getByTestId('body-capture-reason').fill(reason)
		await page.getByTestId('body-capture-submit').click()
		await expect(page.getByTestId('body-capture-stop')).toBeVisible({
			timeout: 20_000,
		})
		await expect(page.locator('.body-capture')).toContainText(reason)

		const stored = await (
			await request.get(`${OBJECTS}/source/${sourceId}`)
		).json()
		const until = Date.parse(String(stored.bodyCaptureUntil))
		const hours = (until - Date.now()) / 3_600_000
		expect(hours, 'the window runs for a day').toBeGreaterThan(23.5)
		expect(hours).toBeLessThanOrEqual(24)

		const fired = await request.post(`${API}/calls/fire`, {
			data: {
				target: sourceId,
				request: { method: 'GET', endpoint: '' },
				dryRun: false,
			},
		})
		expect((await fired.json()).sent, 'the call is sent').toBe(true)
		const logs = await (
			await request.get(`${OBJECTS}/call_log?source=${sourceId}&_limit=10`)
		).json()
		const engine = (logs.results ?? []).find(
			(row: { request?: { url?: string } }) => row.request?.url !== undefined,
		)
		expect(engine, 'the call is logged').toBeTruthy()
		expect(engine.bodyCaptured).toBe(true)
		expect(String(engine.response?.body ?? '')).toContain('installed')

		const trail = await (
			await request.get(`${OBJECTS}/source/${sourceId}/audit-trails`)
		).json()
		const opened = (trail.results ?? []).find(
			(entry: { changed?: { bodyCaptureReason?: { new?: string } } }) =>
				entry.changed?.bodyCaptureReason?.new === reason,
		)
		expect(opened, 'the audit trail records the reason').toBeTruthy()
		expect(opened.user).toBe('admin')
		expect(opened.changed.bodyCaptureBy?.new).toBe('admin')
	})
})
