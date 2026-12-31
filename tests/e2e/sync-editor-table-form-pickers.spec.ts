/*!
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Synchronization detail page: the Nextcloud Table and Nextcloud Form pickers
 * and the helpers they unlock (openspec/specs/sync-editor-ui/spec.md,
 * REQ-SYNCUI-006 to REQ-SYNCUI-009).
 *
 * The Tables and Forms discovery endpoints need those apps installed and a
 * reachable Nextcloud source, so the tests answer them themselves: the GIVEN of
 * each scenario is the backend's reply, and what is under test is what the editor
 * does with it. The synchronization and its source are seeded through the
 * OpenRegister object API and removed afterwards. Every save is read back
 * through the object API.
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

const runId = `pickers-${Date.now().toString(36)}-${Math.random().toString(36).slice(2, 6)}`
const BRIDGE = '**/api/synchronizations'

test.describe('Synchronization editor: Table and Form pickers', () => {
	let api: ApiClient
	let sourceId = ''
	const syncIds: string[] = []

	async function seedSync(
		sourceType: string,
		targetType: string,
	): Promise<string> {
		const obj = await createObject(api, 'synchronization', {
			name: `${runId} ${sourceType} to ${targetType}`,
			sourceType,
			sourceConfig: {},
			targetType,
			targetConfig: {},
			conditions: [],
		})
		syncIds.push(obj.id)
		return obj.id
	}

	async function open(page: Page, id: string): Promise<Locator> {
		const root = await resolveAppRoot(page)
		await page.goto(`${root}/synchronizations/${id}`, {
			waitUntil: 'domcontentloaded',
		})
		const main = page.getByRole('main')
		await expect(
			main.getByRole('heading', { name: 'Conditions', exact: true }),
		).toBeVisible({
			timeout: 30_000,
		})
		return main
	}

	/** Pick the seeded source in the "Source (Nextcloud instance)" selector. */
	async function pickSource(page: Page, main: Locator): Promise<void> {
		await main
			.getByRole('combobox', { name: 'Source (Nextcloud instance)' })
			.click()
		await page
			.getByRole('option')
			.filter({ hasText: `${runId} nextcloud` })
			.click()
	}

	test.beforeAll(async ({ browser, baseURL }) => {
		api = await makeApiClient(browser, baseURL!)
		const source = await createObject(api, 'source', {
			name: `${runId} nextcloud`,
			location: 'https://nextcloud.invalid',
			type: 'api',
		})
		sourceId = source.id
	})

	test.afterAll(async () => {
		for (const id of syncIds) {
			await deleteObject(api, 'synchronization', id).catch(() => undefined)
		}
		if (sourceId) {
			await deleteObject(api, 'source', sourceId).catch(() => undefined)
		}
		await api?.dispose()
	})

	// @e2e sync-editor-ui::picking-a-source-populates-the-table-list
	// @e2e sync-editor-ui::column-mapping-helper-lists-columns-with-type-hints
	test('a picked source lists its tables, and a picked table lists its columns with type hints', async ({
		page,
	}) => {
		const asked: string[] = []
		await page.route(`${BRIDGE}/tables-bridge/tables?*`, (route) => {
			asked.push(route.request().url())
			return route.fulfill({
				json: {
					results: [
						{ id: 11, title: 'Invoices' },
						{ id: 12, title: 'Customers' },
					],
				},
			})
		})
		await page.route(`${BRIDGE}/tables-bridge/tables/11/columns?*`, (route) =>
			route.fulfill({
				json: {
					results: [
						{
							id: 1,
							title: 'Amount',
							type: 'number',
							mandatory: true,
							constraints: { numberDecimals: 2 },
						},
						{
							id: 2,
							title: 'Status',
							type: 'selection',
							constraints: {
								selectionOptions: ['open', 'paid', 'overdue'],
							},
						},
					],
				},
			}),
		)
		const id = await seedSync('api', 'nextcloud-table')
		const main = await open(page, id)

		// Nothing to list until a source is picked.
		await expect(main.getByRole('combobox', { name: 'Table' })).toBeDisabled()
		await pickSource(page, main)
		await expect(main.getByRole('combobox', { name: 'Table' })).toBeEnabled()
		await main.getByRole('combobox', { name: 'Table' }).click()
		await expect(page.getByRole('option', { name: 'Invoices' })).toBeVisible()
		await expect(page.getByRole('option', { name: 'Customers' })).toBeVisible()
		expect(asked.some((u) => u.includes(`sourceId=${sourceId}`))).toBeTruthy()
		await page.getByRole('option', { name: 'Invoices' }).click()

		const helper = main.locator('.tables-column-mapping')
		const amount = helper.locator('.tables-column-mapping__row', {
			hasText: 'Amount',
		})
		const status = helper.locator('.tables-column-mapping__row', {
			hasText: 'Status',
		})
		await expect(amount.locator('.tables-column-mapping__col-type')).toHaveText(
			'number (2 decimals)',
		)
		await expect(status.locator('.tables-column-mapping__col-type')).toHaveText(
			'selection: open, paid, overdue',
		)

		// The table choice is what is stored, as a number, beside the source.
		await main.getByRole('button', { name: 'Save changes' }).click()
		await expect(main.getByRole('button', { name: 'Save changes' })).toHaveCount(
			0,
		)
		const stored = await find(api, 'synchronization', id)
		expect(stored.targetConfig.tableId).toBe(11)
	})

	// @e2e sync-editor-ui::saved-mapping-is-stored-by-column-title
	test('a column mapped in the helper is saved under the column title, not its id', async ({
		page,
	}) => {
		await page.route(`${BRIDGE}/tables-bridge/tables?*`, (route) =>
			route.fulfill({ json: { results: [{ id: 11, title: 'Invoices' }] } }),
		)
		await page.route(`${BRIDGE}/tables-bridge/tables/11/columns?*`, (route) =>
			route.fulfill({
				json: {
					results: [
						{
							id: 41,
							title: 'Amount',
							type: 'number',
							constraints: { numberDecimals: 2 },
						},
						{ id: 42, title: 'Note', type: 'text' },
					],
				},
			}),
		)
		const id = await seedSync('api', 'nextcloud-table')
		const main = await open(page, id)
		await pickSource(page, main)
		await main.getByRole('combobox', { name: 'Table' }).click()
		await page.getByRole('option', { name: 'Invoices' }).click()

		await main
			.getByRole('textbox', { name: 'Value for Amount' })
			.fill('{{ total }}')
		await main.getByRole('button', { name: 'Save changes' }).click()
		await expect(main.getByRole('button', { name: 'Save changes' })).toHaveCount(
			0,
		)

		const mapping = (await find(api, 'synchronization', id)).targetConfig
			.columnMapping
		expect(mapping).toEqual([{ column: 'Amount', value: '{{ total }}' }])
		expect(JSON.stringify(mapping)).not.toContain('41')
	})

	// @e2e sync-editor-ui::picking-a-source-populates-the-form-list
	// @e2e sync-editor-ui::field-reference-list-shows-question-text-id-and-type
	// @e2e sync-editor-ui::an-ambiguous-question-text-is-flagged-in-the-helper-not-just-at-run-time
	test('a picked source lists its forms, and a picked form lists its questions with flags', async ({
		page,
	}) => {
		await page.route(`${BRIDGE}/forms-bridge/forms?*`, (route) =>
			route.fulfill({
				json: {
					results: [
						{ id: 5, title: 'Intake' },
						{ id: 6, title: 'Survey' },
					],
				},
			}),
		)
		await page.route(`${BRIDGE}/forms-bridge/forms/5/questions?*`, (route) =>
			route.fulfill({
				json: {
					results: [
						{
							id: 7,
							text: 'Company name',
							name: 'company',
							type: 'short',
						},
						{
							id: 12,
							text: 'Interested in',
							name: 'interest',
							type: 'multiple',
						},
						{ id: 20, text: 'Comments', name: 'c1', type: 'long' },
						{ id: 21, text: 'Comments', name: 'c2', type: 'long' },
					],
				},
			}),
		)
		const id = await seedSync('nextcloud-form', 'register/schema')
		const main = await open(page, id)

		await pickSource(page, main)
		await main.getByRole('combobox', { name: 'Form' }).click()
		await expect(page.getByRole('option', { name: 'Intake' })).toBeVisible()
		await expect(page.getByRole('option', { name: 'Survey' })).toBeVisible()
		await page.getByRole('option', { name: 'Intake' }).click()

		const row = (text: string) =>
			main.locator('.forms-field-mapping__row', { hasText: text })
		await expect(row('Company name')).toContainText('#7')
		await expect(row('Company name')).toContainText('short')
		await expect(row('Interested in')).toContainText('#12')
		await expect(row('Interested in')).toContainText('multiple')
		// Only the multiple-choice question is flagged as array-valued.
		await expect(
			row('Interested in').locator('.forms-field-mapping__badge--array'),
		).toBeVisible()
		await expect(
			row('Company name').locator('.forms-field-mapping__badge--array'),
		).toHaveCount(0)
		// Two questions share the text "Comments": both carry their own id and the warning.
		const comments = main.locator('.forms-field-mapping__row', {
			hasText: 'Comments',
		})
		await expect(comments).toHaveCount(2)
		await expect(comments.nth(0)).toContainText('#20')
		await expect(comments.nth(1)).toContainText('#21')
		await expect(
			main.locator('.forms-field-mapping__badge--ambiguous'),
		).toHaveCount(2)

		await main.getByRole('button', { name: 'Save changes' }).click()
		await expect(main.getByRole('button', { name: 'Save changes' })).toHaveCount(
			0,
		)
		expect((await find(api, 'synchronization', id)).sourceConfig.formId).toBe(5)
	})
})
