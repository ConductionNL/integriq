/*!
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Spec coverage: openspec/specs/outbound-call-log/spec.md REQ-PDM-001 (an
 * administrator adds a personal data field). The administrator adds
 * `kenteken` under Personal data in logs on the admin settings page; a call
 * that carries a kenteken is then logged with that value masked, as the
 * default fields already are.
 */

import { expect, test } from '@playwright/test'
import { BASE_URL } from './support/baseUrl.ts'

const OBJECTS = '/index.php/apps/openregister/api/objects/integriq'
const API = '/index.php/apps/integriq/api'
const SETTING = `${API}/admin/personal-data-fields`

// A cookie-session API call without this header fails Nextcloud's CSRF check (412).
test.use({ extraHTTPHeaders: { 'OCS-APIRequest': 'true' } })

test.describe('personal data field added by an administrator', () => {
	let sourceId = ''
	let previous: string[] = []

	test.afterEach(async ({ request }) => {
		await request.put(SETTING, {
			data: { fields: previous },
			failOnStatusCode: false,
		})
		if (sourceId !== '') {
			await request.delete(`${OBJECTS}/source/${sourceId}`, {
				failOnStatusCode: false,
			})
			sourceId = ''
		}
	})

	// @e2e outbound-call-log::an-administrator-adds-a-field
	test('a field added in the settings is masked in the call log', async ({
		page,
		request,
	}) => {
		const stored = await (await request.get(SETTING)).json()
		previous = Array.isArray(stored?.added)
			? stored.added.filter((field: string) => field !== 'kenteken')
			: []

		await page.goto('/index.php/settings/admin/integriq', {
			waitUntil: 'domcontentloaded',
		})
		const section = page.getByTestId('admin-personal-data-fields-section')
		await expect(section).toBeVisible({ timeout: 30_000 })
		const input = section.getByRole('textbox', {
			name: 'Extra field names, separated by commas',
		})
		await input.fill([...previous, 'kenteken'].join(', '))
		await section.getByRole('button', { name: 'Save' }).click()
		await expect
			.poll(async () => (await (await request.get(SETTING)).json())?.added)
			.toContain('kenteken')

		// A source with an open investigation window, so the call is logged in
		// full; the instance under test answers the unknown route itself.
		const seed = await request.post(`${OBJECTS}/source`, {
			data: {
				name: `E2E kenteken ${Date.now()}`,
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
		const window = await request.post(
			`${API}/sources/${sourceId}/body-capture`,
			{
				data: { hours: 1, reason: 'E2E kenteken masking' },
			},
		)
		expect(window.ok(), 'opening a window must succeed').toBeTruthy()

		const fired = await request.post(`${API}/calls/fire`, {
			data: {
				target: sourceId,
				request: {
					method: 'GET',
					endpoint: '/e2e-pdm?kenteken=AB12CD&page=2',
				},
				dryRun: false,
			},
		})
		expect((await fired.json()).sent, 'the call is sent').toBe(true)

		const logs = await (
			await request.get(`${OBJECTS}/call_log?source=${sourceId}&_limit=10`)
		).json()
		const urls: string[] = (logs.results ?? [])
			.map((log: { request?: { url?: string } }) => log.request?.url)
			.filter((url: string | undefined): url is string => Boolean(url))
		expect(urls, 'the call is logged with its URL').toHaveLength(1)
		expect(urls[0]).not.toContain('AB12CD')
		expect(urls[0]).toContain('kenteken=')
		expect(urls[0]).toContain('page=2')
	})
})
