/*!
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Synchronization detail page (/synchronizations/:id): the dirty state with
 * Save changes and Discard, the raw-JSON conditions editor, the source/target
 * configuration widgets, and the mapping picker with its live preview
 * (openspec/specs/sync-editor-ui/spec.md REQ-SYNCUI-001 to -003).
 *
 * Each test seeds its own synchronization (and mapping, register and schema
 * where it needs one) through the OpenRegister APIs and removes them
 * afterwards; nothing depends on demo data. Every save is read back through
 * the object API.
 */

import type { Locator, Page } from '@playwright/test'
import type { ApiClient } from './workflows/_fixture.ts'

import { expect, test } from '@playwright/test'
import { resolveAppRoot } from './support/appRoot.ts'
import {
	createObject,
	deleteObject,
	find,
	makeApiClient,
} from './workflows/_fixture.ts'

const runId = `syncui-${Date.now().toString(36)}-${Math.random().toString(36).slice(2, 6)}`
const OR = '/index.php/apps/openregister/api'

const STATUS_ACTIVE = { '==': [{ var: 'status' }, 'active'] }

test.describe('Synchronization detail page editor', () => {
	let api: ApiClient
	const created: Array<[string, string]> = []

	async function seed(
		schema: string,
		data: Record<string, unknown>,
	): Promise<string> {
		const obj = await createObject(api, schema, data)
		created.push([schema, obj.id])
		return obj.id
	}

	async function seedSync(
		name: string,
		data: Record<string, unknown> = {},
	): Promise<string> {
		return seed('synchronization', {
			name: `${runId} ${name}`,
			description: `Seeded by ${runId}`,
			sourceType: 'api',
			sourceConfig: {
				endpoint: '/people',
				idPosition: 'id',
				resultsPosition: 'results',
			},
			targetType: 'register/schema',
			targetConfig: {},
			conditions: [],
			...data,
		})
	}

	async function stored(id: string): Promise<Record<string, any>> {
		const obj = await find(api, 'synchronization', id)
		expect(obj, 'the synchronization is still stored').toBeTruthy()
		return obj as Record<string, any>
	}

	async function openSync(page: Page, id: string): Promise<Locator> {
		const root = await resolveAppRoot(page)
		await page.goto(`${root}/synchronizations/${id}`, {
			waitUntil: 'domcontentloaded',
		})
		const main = page.getByRole('main')
		await expect(
			main.getByRole('heading', { name: 'Conditions', exact: true }),
		).toBeVisible({ timeout: 30_000 })
		return main
	}

	/** Click Save changes and wait for the object write to come back. */
	async function save(page: Page, main: Locator): Promise<void> {
		const written = page.waitForResponse(
			(r) =>
				/\/objects\/integriq\/synchronization\//.test(r.url())
				&& ['PUT', 'PATCH', 'POST'].includes(r.request().method()),
		)
		await main.getByRole('button', { name: 'Save changes' }).click()
		const resp = await written
		expect(resp.ok(), await resp.text()).toBeTruthy()
		await expect(main.getByRole('button', { name: 'Save changes' })).toHaveCount(
			0,
		)
	}

	const nameField = (main: Locator) =>
		main.getByRole('textbox', { name: 'Name', exact: true })

	test.beforeAll(async ({ browser, baseURL }) => {
		api = await makeApiClient(browser, baseURL!)
	})

	test.afterAll(async () => {
		for (const [schema, id] of created.reverse()) {
			await deleteObject(api, schema, id)
		}
		await api?.dispose()
	})

	test('editing a field wakes Save changes and Discard', async ({ page }) => {
		// @e2e sync-editor-ui::editing-marks-the-page-dirty
		const id = await seedSync('dirty')
		const main = await openSync(page, id)

		await expect(main.getByRole('button', { name: 'Save changes' })).toHaveCount(
			0,
		)
		await expect(main.getByRole('button', { name: 'Discard' })).toHaveCount(0)
		await nameField(main).fill(`${runId} dirty renamed`)
		await expect(
			main.getByRole('button', { name: 'Save changes' }),
		).toBeEnabled()
		await expect(main.getByRole('button', { name: 'Discard' })).toBeVisible()

		await save(page, main)
		expect((await stored(id)).name).toBe(`${runId} dirty renamed`)
	})

	test('an empty name blocks the save and Discard restores the loaded state', async ({
		page,
	}) => {
		// @e2e sync-editor-ui::save-guarded-and-reset
		const id = await seedSync('guard')
		const main = await openSync(page, id)

		await nameField(main).fill('')
		await expect(
			main.getByRole('button', { name: 'Save changes' }),
		).toBeDisabled()

		await main.getByRole('button', { name: 'Discard' }).click()
		await expect(nameField(main)).toHaveValue(`${runId} guard`)
		await expect(main.getByRole('button', { name: 'Save changes' })).toHaveCount(
			0,
		)
		expect((await stored(id)).name).toBe(`${runId} guard`)
	})

	test('stored conditions open in the raw editor and save back as an array', async ({
		page,
	}) => {
		// @e2e sync-editor-ui::conditions-normalisation-and-serialisation
		const id = await seedSync('conditions', {
			conditions: [{ and: [STATUS_ACTIVE] }],
		})
		const main = await openSync(page, id)

		await main
			.getByRole('button', { name: 'Edit conditions as raw JSON' })
			.click()
		const raw = main.getByRole('textbox', { name: 'Conditions (JSON Logic)' })
		expect(JSON.parse(await raw.inputValue())).toEqual({ and: [STATUS_ACTIVE] })

		const next = { or: [STATUS_ACTIVE, { '>': [{ var: 'age' }, 17] }] }
		await raw.fill(JSON.stringify(next))
		await save(page, main)
		expect((await stored(id)).conditions).toEqual([next])

		// An emptied group is stored as no conditions at all (the raw editor
		// stays open after the save).
		await main
			.getByRole('textbox', { name: 'Conditions (JSON Logic)' })
			.fill(JSON.stringify({ and: [] }))
		await save(page, main)
		expect((await stored(id)).conditions ?? []).toEqual([])
	})

	test('an edited source config field is saved into the source config', async ({
		page,
	}) => {
		// @e2e sync-editor-ui::config-updates-are-relayed
		const id = await seedSync('config')
		const main = await openSync(page, id)

		const endpoint = main.getByRole('textbox', { name: 'Endpoint' })
		await expect(endpoint).toHaveValue('/people')
		await endpoint.fill('/persons')
		await save(page, main)
		expect((await stored(id)).sourceConfig).toMatchObject({
			endpoint: '/persons',
			idPosition: 'id',
			resultsPosition: 'results',
		})
	})

	test("picking a target register offers that register's schemas", async ({
		page,
	}) => {
		// @e2e sync-editor-ui::picking-a-register-populates-schema-options
		const schemaResp = await api.request.post(`${OR}/schemas`, {
			data: {
				title: `${runId} member`,
				slug: `${runId}-member`,
				properties: { name: { type: 'string' } },
			},
			failOnStatusCode: false,
		})
		expect(schemaResp.ok(), await schemaResp.text()).toBeTruthy()
		const schemaObj = await schemaResp.json()
		const registerResp = await api.request.post(`${OR}/registers`, {
			data: {
				title: `${runId} club`,
				slug: `${runId}-club`,
				schemas: [schemaObj.id],
			},
			failOnStatusCode: false,
		})
		expect(registerResp.ok(), await registerResp.text()).toBeTruthy()
		const registerObj = await registerResp.json()

		try {
			const id = await seedSync('target')
			const main = await openSync(page, id)

			await main.getByRole('combobox', { name: 'Register' }).click()
			await page
				.getByRole('option')
				.filter({ hasText: `${runId} club` })
				.click()
			await main.getByRole('combobox', { name: 'Schema', exact: true }).click()
			const options = page.getByRole('option')
			await expect(
				options.filter({ hasText: `${runId} member` }),
			).toBeVisible()
			await expect(options).toHaveCount(1)
			await options.filter({ hasText: `${runId} member` }).click()

			await save(page, main)
			// The target is stored as "<register id>/<schema id>".
			expect((await stored(id)).targetId).toBe(
				`${registerObj.id}/${schemaObj.id}`,
			)
		} finally {
			await api.request.delete(`${OR}/registers/${registerObj.id}`, {
				failOnStatusCode: false,
			})
			await api.request.delete(`${OR}/schemas/${schemaObj.id}`, {
				failOnStatusCode: false,
			})
		}
	})

	test('a picked mapping is saved and previews a sample input', async ({
		page,
	}) => {
		// @e2e sync-editor-ui::selecting-mappings
		// @e2e sync-editor-ui::debounced-preview
		const mappingId = await seed('mapping', {
			name: `${runId} person mapping`,
			passThrough: false,
			mapping: { fullName: '{{ name }}' },
			cast: {},
			unset: [],
		})
		const id = await seedSync('mapping')
		const main = await openSync(page, id)

		await main.getByRole('combobox', { name: 'Source → Target mapping' }).click()
		await page
			.getByRole('option')
			.filter({ hasText: `${runId} person mapping` })
			.click()

		const preview = main.locator('.sync-mapping-preview')
		if (
			await preview
				.getByRole('button', { name: 'Show mapping preview' })
				.count()
		) {
			await preview
				.getByRole('button', { name: 'Show mapping preview' })
				.click()
		}
		const tested = page.waitForResponse(
			(r) =>
				r.url().includes('/api/mappings/test')
				&& (r.request().postData() ?? '').includes('Hedy'),
		)
		await preview
			.getByLabel('Sample input (JSON)')
			.fill(JSON.stringify({ name: 'Hedy Lamarr' }))
		expect((await tested).status()).toBe(200)
		await expect(preview.locator('pre.sync-mapping-preview__pre')).toContainText(
			'"fullName": "Hedy Lamarr"',
		)

		await save(page, main)
		expect(String((await stored(id)).sourceTargetMapping)).toBe(
			String(mappingId),
		)
	})
})
