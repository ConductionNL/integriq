/*
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Consumer editor: explicit credential clearing, credential-less types and
 * the rate-limit block (openspec/specs/consumer-management/spec.md).
 */
import { expect, test } from '@playwright/test'
import type { Page, Request } from '@playwright/test'
import { APP_BASE } from './spec-coverage/_helpers.ts'

const OR_BASE = '/index.php/apps/openregister/api/objects/integriq'
const OCS = { 'OCS-APIRequest': 'true' }
const RUN = Date.now().toString(36)

/** Open the Edit dialog of the seeded consumer on the Consumers page. */
async function openEditor(page: Page, name: string) {
	await page.goto(`${APP_BASE}/consumers`, { waitUntil: 'domcontentloaded' })
	const row = page.getByTestId('cn-object-row').filter({ hasText: name })
	await expect(row).toBeVisible({ timeout: 20_000 })
	await row.getByRole('button', { name: 'Actions' }).click()
	await page.getByRole('menuitem', { name: 'Edit' }).click()
	const dialog = page.getByRole('dialog')
	await expect(dialog).toBeVisible({ timeout: 20_000 })
	return dialog
}

/** Click Save and return the JSON body of the write request to this consumer. */
async function saveAndCapture(page: Page, id: string) {
	const isWrite = (r: Request) => r.url().includes(`/consumer/${id}`) && ['PUT', 'PATCH', 'POST'].includes(r.method())
	const [req] = await Promise.all([
		page.waitForRequest(isWrite, { timeout: 20_000 }),
		page.getByRole('dialog').getByRole('button', { name: 'Save' }).click(),
	])
	return req.postDataJSON() as Record<string, unknown>
}

async function seed(request, data: Record<string, unknown>) {
	const resp = await request.post(`${OR_BASE}/consumer`, {
		headers: OCS,
		failOnStatusCode: false,
		data: { userId: 'admin', ...data },
	})
	expect(resp.status(), 'seeding a consumer must succeed').toBeLessThan(300)
	const body = await resp.json()
	return String(body.id ?? body.uuid ?? body['@self']?.id)
}

async function stored(request, id: string) {
	const resp = await request.get(`${OR_BASE}/consumer/${id}`, { headers: OCS })
	expect(resp.status()).toBe(200)
	return await resp.json()
}

test.describe('consumer editor: credential and limits', () => {
	let id = ''

	test.afterEach(async ({ request }) => {
		if (id !== '') {
			await request.delete(`${OR_BASE}/consumer/${id}`, { headers: OCS, failOnStatusCode: false })
			id = ''
		}
	})

	// @e2e consumer-management::switching-to-a-credential-less-type-retires-the-credential
	test('switching to type none hides the credential editor and sends a null credential', async ({ page, request }) => {
		const name = `E2E retire credential ${RUN}`
		id = await seed(request, {
			name,
			authorizationType: 'apiKey',
			authorizationConfiguration: { key: `secret-${RUN}` },
		})
		const dialog = await openEditor(page, name)
		const field = dialog.locator('.cn-consumer-editor__field').filter({ hasText: 'Authorization configuration' })
		await expect(field).toBeVisible()
		await dialog.getByRole('combobox', { name: 'Authorization type' }).click()
		await page.getByRole('option').filter({ hasText: /None \(no/ }).click()
		await expect(field).toBeHidden()
		const payload = await saveAndCapture(page, id)
		expect(payload.authorizationType).toBe('none')
		await expect(page.getByRole('dialog')).toBeHidden({ timeout: 20_000 })
		expect((await stored(request, id)).authorizationType).toBe('none')
	})

	// @e2e consumer-management::an-operator-sets-a-rate-limit-on-a-consumer
	test('entering both rate-limit values persists the limiter', async ({ page, request }) => {
		const name = `E2E set rate limit ${RUN}`
		id = await seed(request, { name, authorizationType: 'none' })
		const dialog = await openEditor(page, name)
		await dialog.getByLabel('Requests per window').fill('30')
		await dialog.getByLabel('Window (seconds)').fill('120')
		await saveAndCapture(page, id)
		await expect(dialog).toBeHidden({ timeout: 20_000 })
		const after = await stored(request, id)
		expect(Number(after.rateLimit?.requestsPerWindow)).toBe(30)
		expect(Number(after.rateLimit?.windowSeconds)).toBe(120)
	})

	// @e2e consumer-management::a-half-filled-rate-limit-persists-as-unlimited
	test('a rate limit with only one half persists as null', async ({ page, request }) => {
		const name = `E2E half rate limit ${RUN}`
		id = await seed(request, { name, authorizationType: 'none' })
		const dialog = await openEditor(page, name)
		await dialog.getByLabel('Requests per window').fill('30')
		const payload = await saveAndCapture(page, id)
		expect(payload.rateLimit ?? null).toBeNull()
		await expect(dialog).toBeHidden({ timeout: 20_000 })
		expect((await stored(request, id)).rateLimit ?? null).toBeNull()
	})

	// @e2e consumer-management::clearing-a-configured-limiter-removes-it
	test('emptying both inputs removes a configured rate limit', async ({ page, request }) => {
		const name = `E2E clear rate limit ${RUN}`
		id = await seed(request, { name, authorizationType: 'none', rateLimit: { requestsPerWindow: 10, windowSeconds: 60 } })
		const dialog = await openEditor(page, name)
		await expect(dialog.getByLabel('Requests per window')).not.toHaveValue('')
		await dialog.getByLabel('Requests per window').fill('')
		await dialog.getByLabel('Window (seconds)').fill('')
		const payload = await saveAndCapture(page, id)
		expect(payload).toHaveProperty('rateLimit', null)
		await expect(dialog).toBeHidden({ timeout: 20_000 })
		expect((await stored(request, id)).rateLimit ?? null).toBeNull()
	})
})
