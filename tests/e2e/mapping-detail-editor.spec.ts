/*!
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Mapping detail page (/mappings/:id): loading a mapping, the pass-through
 * switch, the mapping/cast rule tables with their add/edit dialog, reordering
 * and deleting rules, and the live preview with its result panel
 * (openspec/specs/mapping-editor-ui/spec.md REQ-MAPUI-001 to -005).
 *
 * Each test seeds its own mapping through the OpenRegister object API and
 * removes it afterwards; nothing depends on demo data. Every persisted change
 * is read back through the API, not only from the screen.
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

const runId = `mapui-${Date.now().toString(36)}-${Math.random().toString(36).slice(2, 6)}`

test.describe('Mapping detail page editor', () => {
	let api: ApiClient
	const created: string[] = []

	async function seedMapping(
		name: string,
		data: Record<string, unknown> = {},
	): Promise<string> {
		const mapping = await createObject(api, 'mapping', {
			name: `${runId} ${name}`,
			description: `Seeded by ${runId}`,
			passThrough: false,
			mapping: { fullName: '{{ name }}', city: '{{ address.city }}' },
			cast: {},
			unset: [],
			...data,
		})
		created.push(mapping.id)
		return mapping.id
	}

	async function stored(id: string): Promise<Record<string, any>> {
		const obj = await find(api, 'mapping', id)
		expect(obj, 'the mapping is still stored').toBeTruthy()
		return obj as Record<string, any>
	}

	async function openMapping(page: Page, id: string): Promise<Locator> {
		const root = await resolveAppRoot(page)
		await page.goto(`${root}/mappings/${id}`, { waitUntil: 'domcontentloaded' })
		const main = page.getByRole('main')
		await expect(
			main.getByRole('heading', { name: 'Transformation rules' }),
		).toBeVisible({ timeout: 30_000 })
		return main
	}

	/** Wait for the mapping object write a UI action triggers. */
	function mappingWrite(page: Page) {
		return page.waitForResponse(
			(r) =>
				/\/objects\/integriq\/mapping\//.test(r.url())
				&& ['PUT', 'PATCH', 'POST'].includes(r.request().method()),
		)
	}

	const ruleRow = (main: Locator, property: string) =>
		main.locator('tr.cn-rules-editor__row').filter({
			has: main.page().locator('td.cn-rules-editor__cell-key', {
				hasText: new RegExp(`^\\s*${property}\\s*$`),
			}),
		})

	test.beforeAll(async ({ browser, baseURL }) => {
		api = await makeApiClient(browser, baseURL!)
	})

	test.afterAll(async () => {
		for (const id of created) {
			await deleteObject(api, 'mapping', id)
		}
		await api?.dispose()
	})

	test('the detail page loads the mapping with its fields and rules', async ({
		page,
	}) => {
		// @e2e mapping-editor-ui::detail-page-loads-a-mapping
		const id = await seedMapping('loads')
		const main = await openMapping(page, id)

		await expect(main.getByText(`${runId} loads`).first()).toBeVisible()
		await expect(main.getByText(`Seeded by ${runId}`).first()).toBeVisible()
		await expect(ruleRow(main, 'fullName')).toBeVisible()
		await expect(ruleRow(main, 'fullName')).toContainText('{{ name }}')
		await expect(ruleRow(main, 'city')).toBeVisible()
		await expect(main.getByText('Pass through disabled')).toBeVisible()
	})

	test('a mapping that cannot be loaded says so and offers a retry', async ({
		page,
	}) => {
		// @e2e mapping-editor-ui::load-failure-surfaces-a-message
		const root = await resolveAppRoot(page)
		let fetches = 0
		page.on('request', (r) => {
			if (
				r.method() === 'GET'
				&& /\/objects\/integriq\/mapping\/00000000-0000-4000-8000-00000000dead/.test(
					r.url(),
				)
			) {
				fetches++
			}
		})
		await page.goto(`${root}/mappings/00000000-0000-4000-8000-00000000dead`, {
			waitUntil: 'domcontentloaded',
		})
		const main = page.getByRole('main')
		const retry = main.getByRole('button', { name: /Retry|Try again/ })
		await expect(retry).toBeVisible({ timeout: 30_000 })
		await expect(
			main.getByRole('heading', { name: 'Transformation rules' }),
		).toHaveCount(0)
		const before = fetches
		await retry.click()
		await expect
			.poll(() => fetches, { message: 'Retry fetches the mapping again' })
			.toBeGreaterThan(before)
	})

	test('toggling pass-through is written to the stored mapping', async ({
		page,
	}) => {
		// @e2e mapping-editor-ui::a-field-or-rule-change-is-persisted
		const id = await seedMapping('passthrough')
		const main = await openMapping(page, id)

		const written = mappingWrite(page)
		await main.getByText('Pass through disabled').click()
		expect((await written).ok()).toBeTruthy()
		await expect(main.getByText('Pass through enabled')).toBeVisible()
		expect((await stored(id)).passThrough).toBe(true)
		// The Unset tab's Add button only works with pass-through on.
		await main.getByRole('tab', { name: /Unset/ }).click()
		await expect(
			main.getByRole('button', { name: 'Add unset rule' }),
		).toBeEnabled()
	})

	test('adding a mapping rule through the dialog stores it', async ({ page }) => {
		// @e2e mapping-editor-ui::creating-a-rule
		const id = await seedMapping('create')
		const main = await openMapping(page, id)

		await main.getByRole('button', { name: 'Add mapping rule' }).click()
		const dialog = page.getByRole('dialog', { name: 'Add mapping rule' })
		await expect(dialog).toBeVisible()
		await dialog
			.getByRole('textbox', { name: 'Target property' })
			.fill('postcode')
		await dialog.locator('textarea').fill('{{ address.zip }}')
		const written = mappingWrite(page)
		await dialog.getByRole('button', { name: 'Add rule' }).click()
		expect((await written).ok()).toBeTruthy()

		await expect(ruleRow(main, 'postcode')).toContainText('{{ address.zip }}')
		const obj = await stored(id)
		expect(obj.mapping).toMatchObject({
			fullName: '{{ name }}',
			city: '{{ address.city }}',
			postcode: '{{ address.zip }}',
		})
	})

	test('the rule dialog refuses an empty or duplicate property', async ({
		page,
	}) => {
		// @e2e mapping-editor-ui::submit-guarded-by-validation
		const id = await seedMapping('validation')
		const main = await openMapping(page, id)

		await main.getByRole('button', { name: 'Add mapping rule' }).click()
		const dialog = page.getByRole('dialog', { name: 'Add mapping rule' })
		const submit = dialog.getByRole('button', { name: 'Add rule' })
		await expect(submit).toBeDisabled()

		// A template alone is not enough: the property is required.
		await dialog.locator('textarea').fill('{{ name }}')
		await expect(submit).toBeDisabled()

		const property = dialog.getByRole('textbox', { name: 'Target property' })
		await property.fill('fullName')
		await expect(
			dialog.getByText('Another rule already targets this property.'),
		).toBeVisible()
		await expect(submit).toBeDisabled()

		await property.fill('fullName2')
		await expect(
			dialog.getByText('Another rule already targets this property.'),
		).toHaveCount(0)
		await expect(submit).toBeEnabled()
	})

	test('a cast rule stores the cast type picked in the dialog', async ({
		page,
	}) => {
		// @e2e mapping-editor-ui::cast-type-selection
		const id = await seedMapping('cast')
		const main = await openMapping(page, id)

		await main.getByRole('tab', { name: /Cast/ }).click()
		await main.getByRole('button', { name: 'Add cast rule' }).click()
		const dialog = page.getByRole('dialog', { name: 'Add cast rule' })
		await dialog.getByRole('textbox', { name: 'Property' }).fill('age')
		await dialog.getByRole('combobox', { name: 'Cast type' }).click()
		await page.getByRole('option', { name: 'Integer' }).click()
		const written = mappingWrite(page)
		await dialog.getByRole('button', { name: 'Add rule' }).click()
		expect((await written).ok()).toBeTruthy()

		await expect(ruleRow(main, 'age')).toContainText('integer')
		expect((await stored(id)).cast).toMatchObject({ age: 'integer' })
	})

	test('deleting a rule removes it from the stored mapping', async ({ page }) => {
		// @e2e mapping-editor-ui::deleting-a-rule
		const id = await seedMapping('delete')
		const main = await openMapping(page, id)

		const written = mappingWrite(page)
		await ruleRow(main, 'city')
			.getByRole('button', { name: 'Delete rule' })
			.click()
		expect((await written).ok()).toBeTruthy()

		await expect(ruleRow(main, 'city')).toHaveCount(0)
		const obj = await stored(id)
		expect(Object.keys(obj.mapping ?? {})).toEqual(['fullName'])
	})

	test('moving a rule with the keyboard stores the new order', async ({
		page,
	}) => {
		// @e2e mapping-editor-ui::reordering-rules
		const id = await seedMapping('reorder')
		const main = await openMapping(page, id)

		const written = mappingWrite(page)
		await ruleRow(main, 'fullName').focus()
		await page.keyboard.press('ArrowDown')
		expect((await written).ok()).toBeTruthy()

		await expect(
			main
				.locator('tr.cn-rules-editor__row td.cn-rules-editor__cell-key')
				.first(),
		).toHaveText(/city/)
		expect(Object.keys((await stored(id)).mapping)).toEqual(['city', 'fullName'])
	})

	test('the live preview runs the mapping on the sample input', async ({
		page,
	}) => {
		// @e2e mapping-editor-ui::running-a-mapping-test
		const id = await seedMapping('preview')
		const main = await openMapping(page, id)

		const tested = page.waitForResponse(
			(r) =>
				r.url().includes('/api/mappings/test')
				&& (r.request().postData() ?? '').includes('Utrecht'),
		)
		await page.getByLabel('Sample input (JSON)').fill(
			JSON.stringify({
				name: 'Ada Lovelace',
				address: { city: 'Utrecht' },
			}),
		)
		expect((await tested).status()).toBe(200)

		const output = main.locator('pre.cn-mapping-result__pre')
		await expect(output).toContainText('Ada Lovelace')
		await expect(output).toContainText('Utrecht')
	})

	test('invalid sample JSON is reported and not sent to the backend', async ({
		page,
	}) => {
		// @e2e mapping-editor-ui::invalid-input-json-blocks-the-test
		const id = await seedMapping('badjson')
		const main = await openMapping(page, id)
		// Let the mount run settle first.
		await expect(main.locator('pre.cn-mapping-result__pre')).toBeVisible({
			timeout: 20_000,
		})

		const sent: string[] = []
		page.on('request', (r) => {
			if (r.url().includes('/api/mappings/test')) sent.push(r.postData() ?? '')
		})
		await page.getByLabel('Sample input (JSON)').fill('{"name": "Ada", oops')
		await expect(main.getByText(/Input is not valid JSON/)).toBeVisible()
		// The output still shows the last good run, not a result for the bad input.
		await expect(main.locator('pre.cn-mapping-result__pre')).not.toContainText(
			'Ada',
		)
		// Longer than the 400 ms debounce: no test call carrying the bad input.
		await page.waitForTimeout(1500)
		expect(sent.filter((body) => body.includes('oops'))).toEqual([])
	})

	test('saving the preview result needs a schema as well as a register', async ({
		page,
	}) => {
		// @e2e mapping-editor-ui::save-is-unavailable-without-a-schema
		const id = await seedMapping('saveguard')
		const main = await openMapping(page, id)

		const tested = page.waitForResponse(
			(r) =>
				r.url().includes('/api/mappings/test')
				&& (r.request().postData() ?? '').includes('Grace'),
		)
		await page
			.getByLabel('Sample input (JSON)')
			.fill(JSON.stringify({ name: 'Grace' }))
		expect((await tested).status()).toBe(200)

		const save = main.getByRole('button', { name: 'Save to register' })
		await expect(save).toBeVisible()
		await expect(save).toBeDisabled()
		await main.getByRole('combobox', { name: 'Register' }).click()
		await page.getByRole('option').first().click()
		await expect(
			main.getByText(
				'Pick a validation schema above. The result is stored against that schema.',
			),
		).toBeVisible()
		await expect(save).toBeDisabled()
	})
	test('the preview result is saved as an object in the picked register and schema', async ({
		page,
	}) => {
		// @e2e mapping-editor-ui::saving-the-mapped-result
		const OR = '/index.php/apps/openregister/api'
		const schemaResp = await api.request.post(`${OR}/schemas`, {
			data: {
				title: `${runId} person`,
				slug: `${runId}-person`,
				properties: {
					fullName: { type: 'string' },
					city: { type: 'string' },
				},
			},
			failOnStatusCode: false,
		})
		expect(schemaResp.ok(), await schemaResp.text()).toBeTruthy()
		const schemaObj = await schemaResp.json()
		const registerResp = await api.request.post(`${OR}/registers`, {
			data: {
				title: `${runId} people`,
				slug: `${runId}-people`,
				schemas: [schemaObj.id],
			},
			failOnStatusCode: false,
		})
		expect(registerResp.ok(), await registerResp.text()).toBeTruthy()
		const registerObj = await registerResp.json()

		try {
			const id = await seedMapping('saveresult')
			const main = await openMapping(page, id)

			const tested = page.waitForResponse(
				(r) =>
					r.url().includes('/api/mappings/test')
					&& (r.request().postData() ?? '').includes('Katherine'),
			)
			await page.getByLabel('Sample input (JSON)').fill(
				JSON.stringify({
					name: 'Katherine Johnson',
					address: { city: 'Leiden' },
				}),
			)
			expect((await tested).status()).toBe(200)

			const validated = page.waitForResponse(
				(r) =>
					r.url().includes('/api/mappings/test')
					&& (r.request().postData() ?? '').includes('"validation":true'),
			)
			await main
				.getByRole('combobox', { name: 'Validation schema (optional)' })
				.click()
			await page
				.getByRole('option')
				.filter({ hasText: `${runId} person` })
				.click()
			expect((await validated).status()).toBe(200)
			await expect(
				main.getByText('Result is valid against the selected schema.'),
			).toBeVisible()

			await main.getByRole('combobox', { name: 'Register' }).click()
			await page
				.getByRole('option')
				.filter({ hasText: `${runId} people` })
				.click()
			const save = main.getByRole('button', { name: 'Save to register' })
			await expect(save).toBeEnabled()
			const posted = page.waitForResponse(
				(r) =>
					r.url().includes('/api/mappings/objects')
					&& r.request().method() === 'POST',
			)
			await save.click()
			const resp = await posted
			expect(resp.ok(), await resp.text()).toBeTruthy()
			await expect(
				page.getByText('Result saved as object', { exact: true }),
			).toBeVisible()

			const list = await api.request.get(
				`${OR}/objects/${registerObj.id}/${schemaObj.id}`,
				{ failOnStatusCode: false },
			)
			expect(list.ok(), await list.text()).toBeTruthy()
			const body = await list.json()
			const rows = (body.results ?? body) as Array<Record<string, any>>
			expect(
				rows.some(
					(row) =>
						row.fullName === 'Katherine Johnson'
						&& row.city === 'Leiden',
				),
				JSON.stringify(rows).slice(0, 500),
			).toBe(true)
		} finally {
			const list = await api.request.get(
				`${OR}/objects/${registerObj.id}/${schemaObj.id}`,
				{ failOnStatusCode: false },
			)
			const rows = list.ok() ? ((await list.json()).results ?? []) : []
			for (const row of rows) {
				const rid = row?.['@self']?.id ?? row?.id
				if (rid)
					await api.request.delete(
						`${OR}/objects/${registerObj.id}/${schemaObj.id}/${rid}`,
						{ failOnStatusCode: false },
					)
			}
			await api.request.delete(`${OR}/registers/${registerObj.id}`, {
				failOnStatusCode: false,
			})
			await api.request.delete(`${OR}/schemas/${schemaObj.id}`, {
				failOnStatusCode: false,
			})
		}
	})
})
