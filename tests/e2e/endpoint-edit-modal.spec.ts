/*!
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * The endpoint create/edit modal on the Endpoints index
 * (openspec/specs/endpoint-job-editor-ui/spec.md, REQ-EPJOBUI-001): the Schema
 * select follows the Register select, and filling the modal and saving persists
 * the endpoint and closes the modal.
 *
 * Every test removes the endpoints it created; nothing depends on demo data.
 */

import type { Locator, Page } from '@playwright/test'
import type { ApiClient } from './workflows/_fixture.ts'

import { expect, test } from '@playwright/test'
import { resolveAppRoot } from './support/appRoot.ts'
import { deleteObject, findAll, makeApiClient } from './workflows/_fixture.ts'

const runId = `epmodal-${Date.now().toString(36)}-${Math.random().toString(36).slice(2, 6)}`

test.describe('Endpoint edit modal', () => {
	let api: ApiClient
	const created: string[] = []

	test.beforeAll(async ({ browser, baseURL }) => {
		api = await makeApiClient(browser, baseURL!)
	})

	test.afterAll(async () => {
		for (const id of created.reverse()) {
			await deleteObject(api, 'endpoint', id)
		}
		const leftovers = (await findAll(api, 'endpoint')).filter(
			(endpoint: Record<string, any>) =>
				String(endpoint.name).startsWith(runId),
		)
		for (const endpoint of leftovers) {
			await deleteObject(api, 'endpoint', endpoint.id)
		}
		await api?.dispose()
	})

	async function openCreate(page: Page): Promise<Locator> {
		const root = await resolveAppRoot(page)
		await page.goto(`${root}/endpoints`, { waitUntil: 'domcontentloaded' })
		const add = page.getByRole('button', { name: 'Add Endpoint' })
		await expect(add).toBeVisible({ timeout: 30_000 })
		await add.click()
		const dialog = page.getByRole('dialog', { name: 'Create Endpoint' })
		await expect(dialog).toBeVisible({ timeout: 20_000 })
		return dialog
	}

	/** Type into a select and take the option with that label. */
	async function choose(
		page: Page,
		combobox: Locator,
		label: string,
	): Promise<void> {
		await combobox.click()
		await combobox.fill(label)
		await page.locator('[role="option"]', { hasText: label }).first().click()
	}

	/** Every option label a select offers, whitespace-normalised, read while its list is open. */
	async function optionsOf(page: Page, combobox: Locator): Promise<string[]> {
		await combobox.click()
		await expect(page.locator('[role="option"]').first()).toBeVisible({
			timeout: 10_000,
		})
		const labels = (await page.locator('[role="option"]').allInnerTexts()).map(
			(text) => text.replace(/\s+/g, ' ').trim(),
		)
		await combobox.press('Escape')
		return labels
	}

	test("picking a register fills the Schema select with that register's schemas", async ({
		page,
	}) => {
		// @e2e endpoint-job-editor-ui::register-selection-derives-schema-options
		const dialog = await openCreate(page)
		const register = dialog.getByRole('combobox', {
			name: 'Register',
			exact: true,
		})
		const schema = dialog.getByRole('combobox', { name: 'Schema', exact: true })

		// With no register there is nothing to derive schemas from.
		await expect(schema).toBeDisabled()

		await choose(page, register, 'OpenConnector')
		await expect(schema).toBeEnabled()
		const connectorSchemas = await optionsOf(page, schema)
		for (const label of [
			'Source',
			'Mapping',
			'Synchronization',
			'Endpoint',
			'Consumer',
		]) {
			expect(
				connectorSchemas.map((entry) => entry.replace(/\s/g, '')),
			).toContain(label)
		}

		// A different register offers its own schemas, not the first register's.
		await choose(page, register, 'Flows')
		const flowSchemas = await optionsOf(page, schema)
		expect(flowSchemas).not.toEqual(connectorSchemas)
		expect(flowSchemas.map((entry) => entry.replace(/\s/g, ''))).not.toContain(
			'Source',
		)
	})

	test('filling the modal and saving persists the endpoint and closes the modal', async ({
		page,
	}) => {
		// @e2e endpoint-job-editor-ui::editing-an-endpoint
		const name = `${runId} saved`
		const path = `/${runId}-saved`
		const dialog = await openCreate(page)

		// Nothing can be saved before the required fields are filled.
		await expect(
			dialog.getByRole('button', { name: 'Create', exact: true }),
		).toBeDisabled()

		await dialog.getByRole('textbox', { name: /^Name/ }).fill(name)
		await dialog.getByRole('textbox', { name: /^Endpoint Path \*/ }).fill(path)
		await choose(
			page,
			dialog.getByRole('combobox', { name: 'HTTP Method', exact: true }),
			'GET',
		)
		await choose(
			page,
			dialog.getByRole('combobox', { name: 'Register', exact: true }),
			'OpenConnector',
		)
		await choose(
			page,
			dialog.getByRole('combobox', { name: 'Schema', exact: true }),
			'Source',
		)

		const create = dialog.getByRole('button', { name: 'Create', exact: true })
		await expect(create).toBeEnabled()
		await create.click()
		await expect(dialog).toBeHidden({ timeout: 20_000 })

		await expect
			.poll(
				async () =>
					(await findAll(api, 'endpoint')).filter(
						(endpoint: Record<string, any>) => endpoint.name === name,
					).length,
				{ timeout: 20_000 },
			)
			.toBe(1)
		const [saved] = (await findAll(api, 'endpoint')).filter(
			(endpoint: Record<string, any>) => endpoint.name === name,
		)
		created.push(saved.id)
		expect(saved.endpoint).toBe(path)
		expect(String(saved.method).toUpperCase()).toBe('GET')
		expect(saved.targetType).toBe('register/schema')
		// The target id is "<register>/<schema>", composed from the two selects:
		// the register the user picked, then the schema they picked in it.
		const lookup = async (
			kind: 'registers' | 'schemas',
			title: string,
		): Promise<string> => {
			const response = await api.request.get(
				`/index.php/apps/openregister/api/${kind}?_limit=500`,
				{ headers: { 'OCS-APIRequest': 'true' } },
			)
			expect(response.ok()).toBe(true)
			const rows: Array<Record<string, any>> =
				(await response.json()).results ?? []
			const row = rows.find(
				(entry) =>
					String(entry.title ?? entry.name).toLowerCase()
					=== title.toLowerCase(),
			)
			expect(row, `${kind} entry ${title}`).toBeTruthy()
			return String(row!.id)
		}
		expect(String(saved.targetId).split('/')).toEqual([
			await lookup('registers', 'OpenConnector'),
			await lookup('schemas', 'Source'),
		])
	})
})
