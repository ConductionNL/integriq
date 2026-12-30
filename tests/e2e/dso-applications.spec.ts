/*!
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Spec coverage: openspec/specs/dso-omgevingsloket/spec.md, "Received DSO
 * applications are visible in the app".
 *
 * A DSO handler (an account in dso-behandelaars, not an administrator) opens
 * the DSO applications page and finds an application whose mapping failed:
 * its row says failed, as an error badge, with the error detail beside it.
 * The application is seeded through OpenRegister's objects API, the way the
 * STAM intake stores it.
 */

import type { Browser, BrowserContext } from '@playwright/test'

import { seedFirstVisitOverlaysSeen } from '@conduction/nextcloud-vue/testing/playwright'
import { expect, test } from '@playwright/test'
import { APP_BASE } from './spec-coverage/_helpers.ts'
import { BASE_URL } from './support/baseUrl.ts'

test.use({ extraHTTPHeaders: { 'OCS-APIRequest': 'true' } })

const OR_BASE = '/index.php/apps/openregister/api/objects/integriq'
const OCS = { 'OCS-APIRequest': 'true' }
const HANDLER = 'e2e-dso-handler'
const HANDLER_GROUP = 'dso-behandelaars'
const PASSWORD = 'Dso-Handler-e2e-1!'

/**
 * A browser context logged in through the login form as one account.
 *
 * @param browser The `browser` fixture.
 * @param userId  The account id.
 * @return The logged-in context; the caller closes it.
 */
async function browserAs(browser: Browser, userId: string): Promise<BrowserContext> {
	const context = await browser.newContext({
		baseURL: BASE_URL,
		storageState: { cookies: [], origins: [] },
	})
	await seedFirstVisitOverlaysSeen(context, 'integriq')
	const page = await context.newPage()
	await page.goto('/index.php/login')
	await page.locator('input[name="user"]').fill(userId)
	await page.locator('input[name="password"]').fill(PASSWORD)
	await page.locator('button[type="submit"], input[type="submit"]').first().click()
	await page.waitForURL((url) => !/\/login/.test(url.pathname), {
		timeout: 30_000,
	})
	await page.close()
	return context
}

test.describe('DSO applications page', () => {
	// The handler account leaves with the test. A handler left in
	// dso-behandelaars is state other specs read: intake-handler-group-warning
	// asserts the group starts empty.
	test.afterAll(async ({ request }) => {
		await request.delete(`/ocs/v2.php/cloud/users/${HANDLER}?format=json`, {
			failOnStatusCode: false,
			headers: OCS,
		})
	})

	// @e2e dso-omgevingsloket::a-failed-application-shows-with-its-error
	test('a DSO handler sees a failed application in red with its error', async ({
		request,
		browser,
	}) => {
		const stamp = Date.now().toString(36)
		const failedId = `E2E-FAIL-${stamp}`
		const mappedId = `E2E-OK-${stamp}`
		const error = `Activiteit onbekend in de tabel (${stamp})`

		// The handler: a plain account in dso-behandelaars.
		await request.post('/ocs/v2.php/cloud/groups?format=json', {
			failOnStatusCode: false,
			headers: OCS,
			form: { groupid: HANDLER_GROUP },
		})
		await request.post('/ocs/v2.php/cloud/users?format=json', {
			failOnStatusCode: false,
			headers: OCS,
			form: { userid: HANDLER, password: PASSWORD },
		})
		const joined = await request.post(
			`/ocs/v2.php/cloud/users/${HANDLER}/groups?format=json`,
			{
				failOnStatusCode: false,
				headers: OCS,
				form: { groupid: HANDLER_GROUP },
			},
		)
		expect(joined.ok(), 'the handler joins dso-behandelaars').toBeTruthy()

		const now = Date.now()
		for (const [verzoekId, status, extra] of [
			[mappedId, 'mapped', { mappedTitle: 'Kappen van een houtopstand' }],
			[failedId, 'failed', { errorDetail: error }],
		] as const) {
			const resp = await request.post(`${OR_BASE}/dso_verzoek`, {
				failOnStatusCode: false,
				data: {
					verzoekId,
					status,
					bronorganisatie: '00000001234567890000',
					receivedAt: new Date(
						now - (status === 'mapped' ? 60_000 : 0),
					).toISOString(),
					...extra,
				},
			})
			expect(
				resp.ok(),
				`seeding ${verzoekId}: ${resp.status()} ${await resp.text()}`,
			).toBeTruthy()
		}

		const context = await browserAs(browser, HANDLER)
		try {
			const page = await context.newPage()
			await page.goto(`${APP_BASE}/messages/dso`, {
				waitUntil: 'domcontentloaded',
			})

			const failedRow = page
				.getByRole('row')
				.filter({ hasText: failedId })
				.first()
			await expect(failedRow).toBeVisible({ timeout: 30_000 })
			await expect(failedRow, 'the error detail is on the row').toContainText(
				error,
			)
			const badge = failedRow.getByText('failed', { exact: true })
			await expect(badge).toBeVisible()
			// Red: the badge takes the error variant, and the mapped row's badge does not.
			const failedColor = await badge.evaluate((el) => {
				const host = el.closest('[class*="badge"]') ?? el
				return {
					cls: host.className,
					bg: getComputedStyle(host).backgroundColor,
				}
			})
			expect(failedColor.cls).toMatch(/error/)

			const mappedRow = page
				.getByRole('row')
				.filter({ hasText: mappedId })
				.first()
			await expect(mappedRow).toBeVisible()
			const mappedBadge = mappedRow.getByText('mapped', { exact: true })
			const mappedColor = await mappedBadge.evaluate((el) => {
				const host = el.closest('[class*="badge"]') ?? el
				return {
					cls: host.className,
					bg: getComputedStyle(host).backgroundColor,
				}
			})
			expect(mappedColor.cls).not.toMatch(/error/)
			expect(mappedColor.bg).not.toBe(failedColor.bg)
		} finally {
			await context.close()
		}
	})
})
