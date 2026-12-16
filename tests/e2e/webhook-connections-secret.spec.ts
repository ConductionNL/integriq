/*
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Admin webhook connections never expose a stored secret
 * (openspec/specs/consumer-management/spec.md, REQ-CM-021).
 */
import { expect, test } from '@playwright/test'

const ADMIN_SETTINGS_URL = '/index.php/settings/admin/integriq#connections'
const LIST_URL = '/index.php/apps/integriq/api/admin/webhook-connections'
const OCS = { 'OCS-APIRequest': 'true' }
const SECRET = `e2e-webhook-secret-${Date.now().toString(36)}`

test.describe('admin webhook connections', () => {
	// @e2e consumer-management::the-settings-list-every-webhook-without-its-secret
	test('every webhook is listed with its state and a saved secret is never shown', async ({
		page,
		request,
	}) => {
		await page.goto(ADMIN_SETTINGS_URL, { waitUntil: 'domcontentloaded' })
		const section = page.getByTestId('admin-webhook-connections')
		await expect(section).toBeVisible({ timeout: 20_000 })

		const listed = await (await request.get(LIST_URL, { headers: OCS })).json()
		expect(listed.connections.length).toBeGreaterThan(3)
		for (const connection of listed.connections) {
			// Every webhook gets a row with its account state line.
			await expect(
				page.getByTestId(
					`admin-webhook-state-${connection.authorizationType}`,
				),
			).toBeVisible()
		}

		// Save a secret on the Peppol row; the answer and the page must not echo it.
		const row = page.getByTestId('admin-webhook-peppol-webhook')
		await row.getByLabel('Shared secret').fill(SECRET)
		const [response] = await Promise.all([
			page.waitForResponse(
				(r) =>
					r.url().includes('/api/admin/webhook-connections')
					&& r.request().method() !== 'GET',
			),
			row.getByRole('button', { name: 'Save' }).click(),
		])
		const text = await response.text()
		expect(text).not.toContain(SECRET)
		expect(JSON.parse(text).connection.secretConfigured).toBe(true)

		await page.reload({ waitUntil: 'domcontentloaded' })
		await expect(page.getByTestId('admin-webhook-peppol-webhook')).toBeVisible({
			timeout: 20_000,
		})
		const after = await (await request.get(LIST_URL, { headers: OCS })).json()
		expect(
			after.connections.find((c) => c.authorizationType === 'peppol-webhook')
				.secretConfigured,
		).toBe(true)
		expect(await page.content()).not.toContain(SECRET)
		expect(JSON.stringify(after)).not.toContain(SECRET)
	})
})

test.describe('admin webhook connections: account', () => {
	const ACCOUNT = `e2ewh${Date.now().toString(36)}`
	const USERS_URL = '/ocs/v2.php/cloud/users'

	test.beforeEach(async ({ request }) => {
		const created = await request.post(`${USERS_URL}?format=json`, {
			headers: OCS,
			failOnStatusCode: false,
			form: { userid: ACCOUNT, password: `Pw-${ACCOUNT}-9f3!kQ` },
		})
		expect(created.status(), 'creating the account to choose').toBeLessThan(300)
	})

	test.afterEach(async ({ request }) => {
		// Release the webhook from the account before the account goes, so a later save is not refused.
		await request.put(`${LIST_URL}/peppol-webhook`, {
			headers: OCS,
			failOnStatusCode: false,
			data: { userId: '' },
		})
		await request.delete(`${USERS_URL}/${ACCOUNT}?format=json`, {
			headers: OCS,
			failOnStatusCode: false,
		})
	})

	// @e2e consumer-management::an-administrator-chooses-a-webhooks-account
	test('an administrator names the account a webhook acts as and keeps its secret', async ({
		page,
		request,
	}) => {
		const secret = `e2e-webhook-account-${Date.now().toString(36)}`
		await page.goto(ADMIN_SETTINGS_URL, { waitUntil: 'domcontentloaded' })
		const row = page.getByTestId('admin-webhook-peppol-webhook')
		await expect(row).toBeVisible({ timeout: 20_000 })

		// Store a secret first, so the account save can prove it keeps it.
		await row.getByLabel('Shared secret').fill(secret)
		await Promise.all([
			page.waitForResponse(
				(r) =>
					r.url().includes('/api/admin/webhook-connections')
					&& r.request().method() !== 'GET',
			),
			row.getByRole('button', { name: 'Save' }).click(),
		])

		await row
			.getByRole('combobox', { name: 'Account the webhook acts as' })
			.fill(ACCOUNT)
		await page.getByRole('option', { name: new RegExp(ACCOUNT) }).first().click()
		const [response] = await Promise.all([
			page.waitForResponse(
				(r) =>
					r.url().includes('/api/admin/webhook-connections')
					&& r.request().method() !== 'GET',
			),
			row.getByRole('button', { name: 'Save' }).click(),
		])
		const answer = await response.text()
		expect(response.status()).toBeLessThan(300)

		const after = await (await request.get(LIST_URL, { headers: OCS })).json()
		const stored = after.connections.find(
			(c) => c.authorizationType === 'peppol-webhook',
		)
		expect(stored.userId, 'the consumer names the chosen account').toBe(ACCOUNT)
		expect(stored.secretConfigured, 'the secret is kept').toBe(true)
		expect(JSON.stringify(after)).not.toContain(secret)
	})
})
