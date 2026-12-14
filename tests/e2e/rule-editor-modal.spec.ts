/*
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
 */
import type { Locator, Page } from '@playwright/test'
import type { ApiClient } from './workflows/_fixture.ts'

import { expect, test } from '@playwright/test'
import { resolveAppRoot } from './support/appRoot.ts'
import { createObject, deleteObject, find, findAll, makeApiClient } from './workflows/_fixture.ts'

const runId = `rulemodal-${Date.now().toString(36)}-${Math.random().toString(36).slice(2, 6)}`

test.describe('Add rule dialog and the new-rule editor', () => {
	let api: ApiClient
	const created: Array<[string, string]> = []

	async function seed(schema: string, data: Record<string, unknown>): Promise<string> {
		const object = await createObject(api, schema, data)
		created.push([schema, object.id])
		return object.id
	}

	async function seedEndpoint(label: string): Promise<{ id: string, name: string }> {
		const name = `${runId} ${label}`
		const id = await seed('endpoint', { name, endpoint: `/${runId}-${label.replace(/\s+/g, '-')}`, method: 'POST' })
		return { id, name }
	}

	async function seedRule(label: string): Promise<{ id: string, name: string }> {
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
		const row = page.getByTestId('cn-object-row').filter({ hasText: endpointName })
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

	async function pick(page: Page, combobox: Locator, word: string | RegExp): Promise<void> {
		await combobox.click()
		await page.getByRole('option').filter({ hasText: word }).first().click()
	}

	async function optionsOf(page: Page, combobox: Locator): Promise<string[]> {
		await combobox.click()
		const options = page.getByRole('option')
		await expect(options.first()).toBeVisible()
		const texts = (await options.allInnerTexts()).map((text) => text.replace(/\s+/g, ' ').trim())
		await page.keyboard.press('Escape')
		return texts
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

	test('Save stays unavailable until a rule is picked, then attaches it', async ({ page }) => {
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

		const patch = page.waitForRequest((r) => r.method() === 'PATCH' && r.url().includes(`/objects/integriq/endpoint/${endpoint.id}`))
		await saveButton.click()
		expect((await patch).postDataJSON().rules.sort()).toEqual([first.id, second.id].sort())
		await expect(dialog).toContainText('2 rules added to the endpoint.')

		const stored = (await find(api, 'endpoint', endpoint.id)).rules.map((r: unknown) => (typeof r === 'object' && r !== null ? (r as Record<string, string>).id : String(r)))
		expect(stored.sort()).toEqual([first.id, second.id].sort())
	})

	test('timing, action and type are closed selects with the documented options', async ({ page }) => {
		// @e2e rule-editor-ui::closed-vocabularies-are-offered-as-selects
		const endpoint = await seedEndpoint('vocab')
		const editor = await openNewRule(page, await openAddRule(page, endpoint.name))

		expect(await optionsOf(page, editor.getByRole('combobox', { name: 'Timing' }))).toEqual([
			expect.stringMatching(/^Before/), expect.stringMatching(/^After/),
		])
		const actions = await optionsOf(page, editor.getByRole('combobox', { name: 'Action', exact: true }))
		expect(actions.map((a) => a.replace(/\s+/g, ''))).toEqual(['Post(Create)', 'Get(Read)', 'Put(Update)', 'Delete(Delete)'])
		const types = await optionsOf(page, editor.getByRole('combobox', { name: 'Type', exact: true }))
		expect(types).toEqual(expect.arrayContaining(['Error', 'Mapping', 'Flow']))
		expect(types.length).toBeGreaterThan(5)

		// None of the three is a free-text input.
		for (const label of ['Timing', 'Action', 'Type']) {
			await expect(editor.getByRole('textbox', { name: label, exact: true })).toHaveCount(0)
		}
	})

	test('the error response block shows only while the type is Error', async ({ page }) => {
		// @e2e rule-editor-ui::error-fields-appear-only-for-the-error-type
		const endpoint = await seedEndpoint('error block')
		const editor = await openNewRule(page, await openAddRule(page, endpoint.name))
		const type = editor.getByRole('combobox', { name: 'Type', exact: true })
		await expect(editor.getByRole('heading', { name: 'Error response' })).toHaveCount(0)

		await pick(page, type, /^Error$/)
		await expect(editor.getByRole('heading', { name: 'Error response' })).toBeVisible()
		await expect(editor.getByRole('spinbutton', { name: 'Error Code' })).toHaveValue('500')
		await expect(editor.getByRole('textbox', { name: 'Error Title' })).not.toHaveValue('')
		await expect(editor.getByRole('textbox', { name: 'Error Message' })).not.toHaveValue('')
		await expect(editor.getByRole('checkbox', { name: 'Include JSON Logic results in errors array' })).toHaveCount(1)

		await pick(page, type, /^Mapping$/)
		await expect(editor.getByRole('heading', { name: 'Error response' })).toHaveCount(0)
		await expect(editor.getByRole('spinbutton', { name: 'Error Code' })).toHaveCount(0)
	})

	test('cancelling the new-rule editor leaves no draft and no rule behind', async ({ page }) => {
		// @e2e rule-editor-ui::cancelling-leaves-nothing-behind
		const endpoint = await seedEndpoint('cancel')
		const addDialog = await openAddRule(page, endpoint.name)
		let editor = await openNewRule(page, addDialog)
		const abandoned = `${runId} abandoned`
		await editor.getByRole('textbox', { name: /^Name/ }).fill(abandoned)
		await editor.getByRole('textbox', { name: 'Description' }).fill('should not survive')
		await pick(page, editor.getByRole('combobox', { name: 'Type', exact: true }), /^Error$/)

		await editor.getByRole('button', { name: 'Cancel', exact: true }).click()
		await expect(editor).toBeHidden()

		editor = await openNewRule(page, addDialog)
		await expect(editor.getByRole('textbox', { name: /^Name/ })).toHaveValue('')
		await expect(editor.getByRole('textbox', { name: 'Description' })).toHaveValue('')
		await expect(editor.getByRole('heading', { name: 'Error response' })).toHaveCount(0)
		expect(await rulesNamed(abandoned)).toHaveLength(0)
	})

	test('a new rule is created runnable, comes back selected and one Save attaches it', async ({ page }) => {
		// @e2e rule-editor-ui::creating-a-runnable-rule-without-a-second-screen
		const endpoint = await seedEndpoint('create')
		const addDialog = await openAddRule(page, endpoint.name)
		const editor = await openNewRule(page, addDialog)
		const name = `${runId} created in the modal`

		const createButton = editor.getByRole('button', { name: 'Create', exact: true })
		await expect(createButton).toBeDisabled()
		await editor.getByRole('textbox', { name: /^Name/ }).fill(name)
		await pick(page, editor.getByRole('combobox', { name: 'Timing' }), /^After/)
		await editor.getByRole('spinbutton', { name: 'Order' }).fill('7')
		await pick(page, editor.getByRole('combobox', { name: 'Action', exact: true }), 'Update')
		await pick(page, editor.getByRole('combobox', { name: 'Type', exact: true }), /^Error$/)

		const post = page.waitForResponse((r) => r.request().method() === 'POST' && /\/objects\/integriq\/rule(\?|$)/.test(r.url()))
		await createButton.click()
		expect((await post).ok()).toBeTruthy()
		await expect(editor).toBeHidden()

		const [rule] = await rulesNamed(name)
		expect(rule, 'the rule was persisted').toBeTruthy()
		created.push(['rule', rule.id])
		expect(rule.type).toBe('error')
		expect(rule.action).toBe('put')
		expect(rule.timing).toBe('after')
		expect(rule.order).toBe(7)

		// Selected in the Add rule dialog, without a reload.
		await expect(addDialog.locator('.vs__selected').filter({ hasText: name })).toBeVisible()
		await addDialog.getByRole('button', { name: 'Save', exact: true }).click()
		await expect(addDialog).toContainText('1 rule added to the endpoint.')
		const stored = (await find(api, 'endpoint', endpoint.id)).rules.map((r: unknown) => (typeof r === 'object' && r !== null ? (r as Record<string, string>).id : String(r)))
		expect(stored).toEqual([rule.id])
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
		expect(resp.status(), `setting the admin language to ${language}`).toBeLessThan(300)
	}

	test.beforeAll(async ({ browser, baseURL }) => {
		api = await makeApiClient(browser, baseURL!)
		endpointId = (await createObject(api, 'endpoint', { name: endpointName, endpoint: `/${runId}-dutch`, method: 'POST' })).id
		ruleId = (await createObject(api, 'rule', {
			name: `${runId} dutch rule`,
			type: 'mapping',
			action: 'post',
			timing: 'before',
			configuration: { type: 'mapping', mapping: '' },
		})).id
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
		await expect(main.getByRole('button', { name: 'Opslaan', exact: true })).toBeVisible({ timeout: 30_000 })
		await expect(main.getByRole('button', { name: 'Save', exact: true })).toHaveCount(0)

		// The rule editor modal: its Cancel action.
		await page.goto(`${root}/endpoints`, { waitUntil: 'domcontentloaded' })
		const row = page.getByTestId('cn-object-row').filter({ hasText: endpointName })
		await expect(row).toBeVisible({ timeout: 30_000 })
		await row.getByRole('button', { name: 'Acties' }).click()
		await page.getByRole('menuitem', { name: 'Regel toevoegen' }).click()
		await page.getByTestId('add-endpoint-rule-new').click()
		const editor = page.getByRole('dialog').filter({ has: page.locator('.cn-rule-editor') })
		await expect(editor.locator('.cn-rule-editor')).toBeVisible({ timeout: 20_000 })
		await expect(editor.getByRole('button', { name: 'Annuleren', exact: true })).toBeVisible()
		await expect(editor.getByRole('button', { name: 'Cancel', exact: true })).toHaveCount(0)
	})
})
