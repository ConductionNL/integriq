/*!
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * The endpoint's "Add rule" dialog and the "New rule" editor it opens
 * (openspec/specs/rule-editor-ui/spec.md REQ-RULEUI-005, -006, -008 and -009).
 * The dialog is reached the way a user reaches it: the Endpoints index, the
 * row's Actions menu, "Add rule".
 *
 * Each test seeds its own endpoint (and rules) through the OpenRegister object
 * API and removes them afterwards; nothing depends on demo data.
 *
 * Not here yet: the scenarios that pick Timing, Action or Type inside the
 * new-rule editor (closed vocabularies, error block toggle, creating a rule).
 * On main 375d2ac a click on one of those selects moves the focus to the
 * editor's Close button and the list closes before an option can be picked:
 * the editor is a dialog over the Add rule dialog and the focus trap takes the
 * focus back. That is an app defect, queued for a fix; the tests follow it.
 */

import type { Locator, Page } from '@playwright/test'
import type { ApiClient } from './workflows/_fixture.ts'

import { expect, test } from '@playwright/test'
import { resolveAppRoot } from './support/appRoot.ts'
import {
	createObject,
	deleteObject,
	find,
	findAll,
	makeApiClient,
} from './workflows/_fixture.ts'

const runId = `rulemodal-${Date.now().toString(36)}-${Math.random().toString(36).slice(2, 6)}`

test.describe('Add rule dialog and the new-rule editor', () => {
	let api: ApiClient
	const created: Array<[string, string]> = []

	async function seed(
		schema: string,
		data: Record<string, unknown>,
	): Promise<string> {
		const object = await createObject(api, schema, data)
		created.push([schema, object.id])
		return object.id
	}

	async function seedEndpoint(
		label: string,
	): Promise<{ id: string; name: string }> {
		const name = `${runId} ${label}`
		const id = await seed('endpoint', {
			name,
			endpoint: `/${runId}-${label.replace(/\s+/g, '-')}`,
			method: 'POST',
		})
		return { id, name }
	}

	async function seedRule(label: string): Promise<{ id: string; name: string }> {
		const name = `${runId} ${label}`
		const id = await seed('rule', {
			name,
			type: 'mapping',
			action: 'post',
			timing: 'before',
			configuration: { type: 'mapping', mapping: '' },
		})
		return { id, name }
	}

	/** The rules whose name carries this run's prefix and the given label. */
	async function rulesNamed(name: string): Promise<Array<Record<string, any>>> {
		const all = await findAll(api, 'rule')
		return all.filter((rule: Record<string, any>) => rule.name === name)
	}

	/** Endpoints index → row Actions → Add rule. Returns the dialog. */
	async function openAddRule(page: Page, endpointName: string): Promise<Locator> {
		const root = await resolveAppRoot(page)
		await page.goto(`${root}/endpoints`, { waitUntil: 'domcontentloaded' })
		const row = page
			.getByTestId('cn-object-row')
			.filter({ hasText: endpointName })
		await expect(row).toBeVisible({ timeout: 30_000 })
		await row.getByRole('button', { name: 'Actions' }).click()
		await page.getByRole('menuitem', { name: 'Add rule' }).click()
		const dialog = page.getByRole('dialog', { name: 'Add rule to endpoint' })
		await expect(dialog).toBeVisible({ timeout: 20_000 })
		await expect(dialog).toContainText(`Endpoint: ${endpointName}`)
		return dialog
	}

	/** "New rule" inside the Add rule dialog. Returns the editor dialog. */
	async function openNewRule(page: Page, addDialog: Locator): Promise<Locator> {
		await addDialog.getByTestId('add-endpoint-rule-new').click()
		const editor = page.getByRole('dialog', { name: 'Create rule' })
		await expect(editor).toBeVisible({ timeout: 20_000 })
		return editor
	}

	async function pick(
		page: Page,
		combobox: Locator,
		label: string,
	): Promise<void> {
		await combobox.click()
		const listbox = page.locator(
			`#${await combobox.getAttribute('aria-controls')}`,
		)
		await listbox.getByRole('option').filter({ hasText: label }).first().click()
	}

	test.beforeAll(async ({ browser, baseURL }) => {
		api = await makeApiClient(browser, baseURL!)
	})

	test.afterAll(async () => {
		for (const [schema, id] of created.reverse()) {
			await deleteObject(api, schema, id)
		}
		await api?.dispose()
	})

	test('Save stays unavailable until a rule is picked, then attaches it', async ({
		page,
	}) => {
		// @e2e rule-editor-ui::save-is-guarded
		// @e2e rule-editor-ui::save-attaches-selected-rules-to-the-endpoint
		const endpoint = await seedEndpoint('attach')
		const first = await seedRule('attach one')
		const second = await seedRule('attach two')
		const dialog = await openAddRule(page, endpoint.name)

		const saveButton = dialog.getByRole('button', { name: 'Save', exact: true })
		await expect(saveButton).toBeDisabled()

		const select = dialog.getByRole('combobox', { name: 'Select rules to add' })
		await pick(page, select, first.name)
		await pick(page, select, second.name)
		await expect(saveButton).toBeEnabled()

		const patch = page.waitForRequest(
			(r) =>
				r.method() === 'PATCH'
				&& r.url().includes(`/objects/integriq/endpoint/${endpoint.id}`),
		)
		await saveButton.click()
		expect((await patch).postDataJSON().rules.sort()).toEqual(
			[first.id, second.id].sort(),
		)
		await expect(dialog).toContainText('2 rules added to the endpoint.')

		const stored = (await find(api, 'endpoint', endpoint.id)).rules.map(
			(r: unknown) =>
				typeof r === 'object' && r !== null
					? (r as Record<string, string>).id
					: String(r),
		)
		expect(stored.sort()).toEqual([first.id, second.id].sort())
	})

	test('cancelling the new-rule editor leaves no draft and no rule behind', async ({
		page,
	}) => {
		// @e2e rule-editor-ui::cancelling-leaves-nothing-behind
		const endpoint = await seedEndpoint('cancel')
		const addDialog = await openAddRule(page, endpoint.name)
		let editor = await openNewRule(page, addDialog)
		const abandoned = `${runId} abandoned`
		await editor.getByRole('textbox', { name: /^Name/ }).fill(abandoned)
		await editor
			.getByRole('textbox', { name: 'Description' })
			.fill('should not survive')

		await editor.getByRole('button', { name: 'Cancel', exact: true }).click()
		await expect(editor).toBeHidden()

		editor = await openNewRule(page, addDialog)
		await expect(editor.getByRole('textbox', { name: /^Name/ })).toHaveValue('')
		await expect(
			editor.getByRole('textbox', { name: 'Description' }),
		).toHaveValue('')
		expect(await rulesNamed(abandoned)).toHaveLength(0)
	})
})

test.describe('Rule editor in Dutch', () => {
	let api: ApiClient
	let endpointId = ''
	let ruleId = ''
	const endpointName = `${runId} dutch`

	async function setLanguage(language: string): Promise<void> {
		const resp = await api.request.put('/ocs/v2.php/cloud/users/admin', {
			data: { key: 'language', value: language },
			failOnStatusCode: false,
		})
		expect(
			resp.status(),
			`setting the admin language to ${language}`,
		).toBeLessThan(300)
	}

	test.beforeAll(async ({ browser, baseURL }) => {
		api = await makeApiClient(browser, baseURL!)
		endpointId = (
			await createObject(api, 'endpoint', {
				name: endpointName,
				endpoint: `/${runId}-dutch`,
				method: 'POST',
			})
		).id
		ruleId = (
			await createObject(api, 'rule', {
				name: `${runId} dutch rule`,
				type: 'mapping',
				action: 'post',
				timing: 'before',
				configuration: { type: 'mapping', mapping: '' },
			})
		).id
		await setLanguage('nl')
	})

	test.afterAll(async () => {
		await setLanguage('en')
		await deleteObject(api, 'rule', ruleId)
		await deleteObject(api, 'endpoint', endpointId)
		await api?.dispose()
	})

	test('Save and Cancel read Opslaan and Annuleren', async ({ page }) => {
		// @e2e rule-editor-ui::a-non-english-locale-shows-translated-save-and-cancel
		const root = await resolveAppRoot(page)

		// Rule detail page: its Save action.
		await page.goto(`${root}/rules/${ruleId}`, { waitUntil: 'domcontentloaded' })
		const main = page.getByRole('main')
		await expect(
			main.getByRole('button', { name: 'Opslaan', exact: true }),
		).toBeVisible({ timeout: 30_000 })
		await expect(
			main.getByRole('button', { name: 'Save', exact: true }),
		).toHaveCount(0)

		// The rule editor modal: its Cancel action.
		await page.goto(`${root}/endpoints`, { waitUntil: 'domcontentloaded' })
		const row = page
			.getByTestId('cn-object-row')
			.filter({ hasText: endpointName })
		await expect(row).toBeVisible({ timeout: 30_000 })
		await row.getByRole('button', { name: 'Acties' }).click()
		await page.getByRole('menuitem', { name: 'Regel toevoegen' }).click()
		await page.getByTestId('add-endpoint-rule-new').click()
		const editor = page
			.getByRole('dialog')
			.filter({ has: page.locator('.cn-rule-editor') })
		await expect(editor.locator('.cn-rule-editor')).toBeVisible({
			timeout: 20_000,
		})
		await expect(
			editor.getByRole('button', { name: 'Annuleren', exact: true }),
		).toBeVisible()
		await expect(
			editor.getByRole('button', { name: 'Cancel', exact: true }),
		).toHaveCount(0)
	})
})
