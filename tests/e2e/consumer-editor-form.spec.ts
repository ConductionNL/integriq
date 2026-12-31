/*!
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * The consumer editor on the Consumers page: allowlists, the write-only
 * credential and the rate-limit block, each asserted on what is stored
 * after Save (openspec/specs/consumer-management/spec.md).
 */

import type { APIRequestContext, Page, Request } from '@playwright/test'

import { expect, test } from '@playwright/test'
import { APP_BASE } from './spec-coverage/_helpers.ts'

const OR_BASE = '/index.php/apps/openregister/api/objects/integriq'
const OCS = { 'OCS-APIRequest': 'true' }
const RUN = Date.now().toString(36)

type Consumer = Record<string, unknown>

let created: string[] = []

async function seedConsumer(
	request: APIRequestContext,
	name: string,
	data: Consumer,
): Promise<string> {
	const resp = await request.post(`${OR_BASE}/consumer`, {
		headers: OCS,
		failOnStatusCode: false,
		data: {
			name,
			description: 'Seeded by tests/e2e/consumer-editor-form.spec.ts',
			userId: 'admin',
			...data,
		},
	})
	expect(resp.status(), `seeding ${name}`).toBeLessThan(300)
	const body = await resp.json()
	const id = String(body.id ?? body.uuid ?? body['@self']?.id)
	created.push(id)
	return id
}

async function stored(request: APIRequestContext, id: string): Promise<Consumer> {
	const resp = await request.get(`${OR_BASE}/consumer/${id}`, { headers: OCS })
	expect(resp.status()).toBe(200)
	return await resp.json()
}

/** Opens the consumer editor for a row of the Consumers page. */
async function openEditor(page: Page, name: string) {
	await page.goto(`${APP_BASE}/consumers`, { waitUntil: 'domcontentloaded' })
	const row = page.getByTestId('cn-object-row').filter({ hasText: name })
	await expect(row).toBeVisible({ timeout: 20_000 })
	await row.getByRole('button', { name: 'Actions' }).click()
	await page.getByRole('menuitem', { name: 'Edit' }).click()
	const dialog = page.getByRole('dialog')
	await expect(dialog.locator('.cn-consumer-editor')).toBeVisible({
		timeout: 20_000,
	})
	return dialog
}

/** Opens the create form from the Consumers page. */
async function openCreate(page: Page) {
	await page.goto(`${APP_BASE}/consumers`, { waitUntil: 'domcontentloaded' })
	await page
		.getByRole('button', { name: /^(\+ )?Add/ })
		.first()
		.click()
	const dialog = page.getByRole('dialog')
	await expect(dialog.locator('.cn-consumer-editor')).toBeVisible({
		timeout: 20_000,
	})
	return dialog
}

/** Clicks Save and returns the write request the editor sent. */
async function save(
	page: Page,
	dialog: ReturnType<Page['getByRole']>,
): Promise<Request> {
	const write = page.waitForRequest(
		(req) =>
			['POST', 'PUT', 'PATCH'].includes(req.method())
			&& /\/consumer(\/|$|\?)/.test(req.url()),
	)
	await dialog.getByRole('button', { name: /^(Save|Create)$/ }).click()
	const req = await write
	await expect(dialog).toBeHidden({ timeout: 20_000 })
	return req
}

/** Adds one entry to a taggable allowlist select. */
async function addEntry(
	page: Page,
	dialog: ReturnType<Page['getByRole']>,
	label: string,
	value: string,
) {
	const combo = dialog.getByRole('combobox', { name: label })
	await combo.click()
	await page.keyboard.type(value)
	await page.keyboard.press('Enter')
}

function limitField(dialog: ReturnType<Page['getByRole']>, label: string) {
	return dialog.getByLabel(label, { exact: true })
}

test.describe('consumer editor form', () => {
	test.beforeEach(() => {
		created = []
	})

	test.afterEach(async ({ request }) => {
		for (const id of created) {
			await request.delete(`${OR_BASE}/consumer/${id}`, {
				headers: OCS,
				failOnStatusCode: false,
			})
		}
	})

	// @e2e consumer-management::every-authorable-property-is-on-the-form
	test('the create form offers every authorable property in schema order', async ({
		page,
	}) => {
		const dialog = await openCreate(page)
		// The credential editor shows for a type that carries one.
		const type = dialog.getByRole('combobox', { name: 'Authorization type' })
		await type.click()
		await page
			.getByRole('option')
			.filter({ hasText: /^\s*API key\s*$/i })
			.first()
			.click()

		const fields = [
			['name', dialog.getByRole('textbox', { name: /^Name/ })],
			['description', dialog.getByRole('textbox', { name: 'Description' })],
			[
				'allowed domains',
				dialog.getByText('Allowed domains', { exact: true }),
			],
			['allowed IPs', dialog.getByText('Allowed IPs', { exact: true })],
			[
				'authorization type',
				dialog.getByText('Authorization type', { exact: true }),
			],
			[
				'authorization configuration',
				dialog.getByText('Authorization configuration', { exact: true }),
			],
			[
				'rate limit',
				dialog.getByLabel('Requests per window', { exact: true }),
			],
			['quota', dialog.getByLabel('Quota limit', { exact: true })],
		] as const
		const tops: number[] = []
		for (const [label, el] of fields) {
			await expect(el.first(), label).toBeVisible()
			tops.push((await el.first().boundingBox())!.y)
		}
		const sorted = [...tops].sort((a, b) => a - b)
		expect(tops, 'fields render in the schema order').toEqual(sorted)
	})

	// @e2e consumer-management::a-consumer-created-without-an-allowlist-is-unrestricted
	// @e2e consumer-management::allowlist-entries-persist-as-an-array-not-a-joined-string
	test('allowlists: empty is omitted, two entries persist as an array', async ({
		page,
		request,
	}) => {
		let dialog = await openCreate(page)
		await dialog.getByLabel('Name').first().fill(`E2E open ${RUN}`)
		let req = await save(page, dialog)
		let body = req.postDataJSON()
		expect(body).not.toHaveProperty('domains')
		expect(body).not.toHaveProperty('ips')
		const openId = String((await (await req.response())!.json()).id)
		created.push(openId)
		const open = await stored(request, openId)
		expect(open.domains ?? null).toBeNull()
		expect(open.ips ?? null).toBeNull()

		dialog = await openCreate(page)
		await dialog.getByLabel('Name').first().fill(`E2E two ${RUN}`)
		await addEntry(page, dialog, 'Allowed domains', 'example.com')
		await addEntry(page, dialog, 'Allowed domains', 'example.org')
		req = await save(page, dialog)
		body = req.postDataJSON()
		expect(body.domains).toEqual(['example.com', 'example.org'])
		const twoId = String((await (await req.response())!.json()).id)
		created.push(twoId)
		expect((await stored(request, twoId)).domains).toEqual([
			'example.com',
			'example.org',
		])
	})

	// @e2e consumer-management::the-type-select-preserves-an-off-list-value
	test('an authorization type the picker does not offer is shown and kept', async ({
		page,
		request,
	}) => {
		const name = `E2E off-list ${RUN}`
		const id = await seedConsumer(request, name, {
			authorizationType: 'hmac-legacy',
		})
		const dialog = await openEditor(page, name)
		const field = dialog
			.locator('.cn-consumer-editor__field')
			.filter({ hasText: 'Authorization type' })
		await expect(field).toContainText('hmac-legacy')
		await dialog.getByLabel('Description').fill('Off-list type kept')
		const req = await save(page, dialog)
		// The edit is a PATCH of the changed keys: the type is either not sent or sent unchanged.
		expect(req.postDataJSON().authorizationType ?? 'hmac-legacy').toBe(
			'hmac-legacy',
		)
		expect((await stored(request, id)).authorizationType).toBe('hmac-legacy')
	})

	// @e2e consumer-management::a-half-filled-rate-limit-persists-as-unlimited
	test('a rate limit with only the request count saves as unlimited', async ({
		page,
		request,
	}) => {
		const name = `E2E half limit ${RUN}`
		const id = await seedConsumer(request, name, { authorizationType: 'none' })
		const dialog = await openEditor(page, name)
		await limitField(dialog, 'Requests per window').fill('10')
		await dialog.getByLabel('Description').fill('Half a rate limit')
		const req = await save(page, dialog)
		// No partial block is written: the rate limit stays absent (null).
		expect(req.postDataJSON().rateLimit ?? null).toBeNull()
		expect((await stored(request, id)).rateLimit ?? null).toBeNull()
	})

	// @e2e consumer-management::clearing-a-configured-limiter-removes-it
	test('emptying a configured rate limit removes it', async ({
		page,
		request,
	}) => {
		const name = `E2E clear limit ${RUN}`
		const id = await seedConsumer(request, name, {
			authorizationType: 'none',
			rateLimit: { requestsPerWindow: 5, windowSeconds: 60 },
		})
		const dialog = await openEditor(page, name)
		await expect(limitField(dialog, 'Requests per window')).toHaveValue('5')
		await expect(limitField(dialog, 'Window (seconds)')).toHaveValue('60')
		await limitField(dialog, 'Requests per window').fill('')
		await limitField(dialog, 'Window (seconds)').fill('')
		const req = await save(page, dialog)
		expect(req.postDataJSON()).toHaveProperty('rateLimit', null)
		expect((await stored(request, id)).rateLimit ?? null).toBeNull()
	})

	test.describe('stored credential', () => {
		const SECRET = `stored-secret-${RUN}`

		// @e2e consumer-management::editing-an-unrelated-field-keeps-the-stored-credential
		test('editing only the description leaves the credential alone', async ({
			page,
			request,
		}) => {
			const name = `E2E keep key ${RUN}`
			const id = await seedConsumer(request, name, {
				authorizationType: 'apiKey',
				authorizationConfiguration: { key: SECRET },
			})
			const dialog = await openEditor(page, name)
			await dialog
				.getByLabel('Description')
				.fill('Only the description changed')
			const req = await save(page, dialog)
			// A PATCH without the credential: the stored key is left as it was.
			expect(req.method()).toBe('PATCH')
			expect(req.postDataJSON()).not.toHaveProperty(
				'authorizationConfiguration',
			)
			const after = await stored(request, id)
			expect(after.description).toBe('Only the description changed')
			expect(after.authorizationType).toBe('apiKey')
		})

		// @e2e consumer-management::invalid-credential-json-blocks-the-save
		test('text that is not a JSON object blocks Save with an inline error', async ({
			page,
			request,
		}) => {
			const name = `E2E bad json ${RUN}`
			await seedConsumer(request, name, {
				authorizationType: 'apiKey',
				authorizationConfiguration: { key: SECRET },
			})
			const dialog = await openEditor(page, name)
			const field = dialog
				.locator('.cn-consumer-editor__field')
				.filter({ hasText: 'Authorization configuration' })
			let writes = 0
			page.on('request', (req) => {
				if (
					['POST', 'PUT', 'PATCH'].includes(req.method())
					&& /\/consumer(\/|$|\?)/.test(req.url())
				)
					writes++
			})
			await field.locator('.cm-content').click()
			await page.keyboard.type('{"key": ')
			await expect(field).toContainText(/JSON/i)
			const saveButton = dialog.getByRole('button', {
				name: /^(Save|Create)$/,
			})
			await expect(saveButton).toBeDisabled()
			await saveButton.click({ force: true }).catch(() => undefined)
			expect(writes).toBe(0)
			await expect(dialog).toBeVisible()
		})
	})
})
