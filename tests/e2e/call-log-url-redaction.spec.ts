/*!
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Spec coverage: openspec/specs/http-call-engine/spec.md (secret redaction in
 * the persisted call log). An administrator fires a call by hand from the
 * source logs page at an endpoint whose query string carries an api_key; the
 * call log that is kept holds the URL with the key replaced and the other
 * parameters untouched.
 */

import { expect, test } from '@playwright/test'

const OBJECTS = '/index.php/apps/openregister/api/objects/integriq'

// A cookie-session API call without this header fails Nextcloud's CSRF check (412).
test.use({ extraHTTPHeaders: { 'OCS-APIRequest': 'true' } })

test.describe('call log URL redaction', () => {
	let sourceId = ''

	test.afterEach(async ({ request }) => {
		if (sourceId !== '') {
			await request.delete(`${OBJECTS}/source/${sourceId}`, {
				failOnStatusCode: false,
			})
			sourceId = ''
		}
	})

	// @e2e http-call-engine::a-secret-bearing-query-string-parameter-is-redacted-from-the-persisted-url
	test('a hand-fired call keeps its api_key out of the stored URL', async ({
		page,
		request,
	}) => {
		const name = `E2E redaction ${Date.now()}`
		const seed = await request.post(`${OBJECTS}/source`, {
			data: {
				name,
				reference: name.toLowerCase().replace(/\s+/g, '-'),
				version: '1.0.0',
				// A closed local port: the call is dispatched and fails fast.
				location: 'http://127.0.0.1:9',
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
			.fill('/things?api_key=live_abc123&page=2')
		await dialog.getByRole('button', { name: 'Send' }).click()
		await expect(dialog.getByRole('status')).toBeVisible({ timeout: 30_000 })

		const logs = await request.get(
			`${OBJECTS}/call_log?source=${sourceId}&_limit=10`,
		)
		expect(logs.ok()).toBeTruthy()
		const urls: string[] = ((await logs.json()).results ?? [])
			.map((log: { request?: { url?: string } }) => log.request?.url)
			.filter((url: string | undefined): url is string => Boolean(url))
		expect(urls, 'the hand-fired call is logged').toHaveLength(1)

		const stored = decodeURIComponent(urls[0])
		expect(stored).toBe(
			'http://127.0.0.1:9/things?api_key=***REDACTED***&page=2',
		)
		expect(urls[0]).not.toContain('live_abc123')
	})
})
