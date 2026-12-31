/*!
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Admin webhook connections: choosing the account a webhook stores its
 * deliveries as
 * (openspec/specs/consumer-management/spec.md, REQ-CM-021).
 */

import type { APIRequestContext, Page } from '@playwright/test'

import { expect, test } from '@playwright/test'

const ADMIN_SETTINGS_URL = '/index.php/settings/admin/integriq#connections'
const LIST_URL = '/index.php/apps/integriq/api/admin/webhook-connections'
const OCS = { 'OCS-APIRequest': 'true' }
const SECRET = `e2e-account-secret-${Date.now().toString(36)}`
// A second administrator account (the picker never offers the signed-in one),
// created for the run through the provisioning API and removed afterwards.
const WRITER_USER = `e2ehookw${Date.now().toString(36)}`
// The picker filters on the display name, so that is what the test types.
const WRITER_NAME = `E2E Hook Writer ${WRITER_USER.slice(8)}`

async function connection(request: APIRequestContext, type: string) {
	const listed = await (await request.get(LIST_URL, { headers: OCS })).json()
	return listed.connections.find(
		(c: { authorizationType: string }) => c.authorizationType === type,
	)
}

/** Picks an account in a webhook row's account picker. */
async function pickAccount(
	page: Page,
	row: ReturnType<Page['getByTestId']>,
	user: string,
) {
	const picker = row.getByRole('combobox', { name: 'Account the webhook acts as' })
	await picker.click()
	await picker.pressSequentially(user, { delay: 60 })
	await page.getByRole('listbox').getByRole('option').first().click()
}

test.describe('admin webhook connections: the account', () => {
	test.beforeAll(async ({ request }) => {
		const made = await request.post('/ocs/v2.php/cloud/users?format=json', {
			headers: OCS,
			data: {
				userid: WRITER_USER,
				password: `Pw-${SECRET}-9!`,
				displayName: WRITER_NAME,
				groups: ['admin'],
			},
		})
		expect(made.status(), 'creating the writer account').toBe(200)
	})

	test.afterAll(async ({ request }) => {
		await request.delete(`/ocs/v2.php/cloud/users/${WRITER_USER}?format=json`, {
			headers: OCS,
			failOnStatusCode: false,
		})
	})

	test.afterEach(async ({ request }) => {
		for (const type of ['notifynl-webhook']) {
			await request.put(`${LIST_URL}/${type}`, {
				headers: OCS,
				failOnStatusCode: false,
				data: {
					userId: '',
					scheme: 'openconnector',
					secret: '',
					header: 'X-OpenConnector-Signature',
				},
			})
		}
	})

	// @e2e consumer-management::an-administrator-chooses-a-webhooks-account
	test('the chosen account is stored and the saved secret is kept', async ({
		page,
		request,
	}) => {
		await page.goto(ADMIN_SETTINGS_URL, { waitUntil: 'domcontentloaded' })
		const row = page.getByTestId('admin-webhook-notifynl-webhook')
		await expect(row).toBeVisible({ timeout: 20_000 })

		// First save: a secret only.
		await row.getByLabel('Shared secret').fill(SECRET)
		await row.getByRole('button', { name: 'Save' }).click()
		await expect
			.poll(
				async () =>
					(await connection(request, 'notifynl-webhook')).secretConfigured,
			)
			.toBe(true)

		// Second save: choose an account, leave the secret blank.
		await pickAccount(page, row, WRITER_NAME)
		const [response] = await Promise.all([
			page.waitForResponse(
				(r) =>
					r.url().includes('/api/admin/webhook-connections')
					&& r.request().method() === 'PUT',
			),
			row.getByRole('button', { name: 'Save' }).click(),
		])
		expect(response.status()).toBeLessThan(300)

		const after = await connection(request, 'notifynl-webhook')
		expect(after.userId).toBe(WRITER_USER)
		expect(after.secretConfigured).toBe(true)
		await expect(
			page.getByTestId('admin-webhook-state-notifynl-webhook'),
		).toContainText('Deliveries are stored as')
	})
})
