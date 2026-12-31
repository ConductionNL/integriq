/*!
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Rule detail page (/rules/:id): editing a rule's fields with Save and
 * Discard, the condition builder and its raw-JSON editor, and the action-type
 * forms (openspec/specs/rule-editor-ui/spec.md REQ-RULEUI-001, -002, -003 and
 * -007).
 *
 * Each test seeds its own rule through the OpenRegister object API and removes
 * it afterwards; nothing depends on demo data.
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

const runId = `ruleui-${Date.now().toString(36)}-${Math.random().toString(36).slice(2, 6)}`

const STATUS_ACTIVE = { '==': [{ var: 'status' }, 'active'] }

test.describe('Rule detail page editor', () => {
	let api: ApiClient
	const created: string[] = []

	async function seedRule(
		name: string,
		data: Record<string, unknown> = {},
	): Promise<string> {
		const rule = await createObject(api, 'rule', {
			name: `${runId} ${name}`,
			type: 'mapping',
			action: 'post',
			timing: 'before',
			conditions: { and: [STATUS_ACTIVE] },
			configuration: { type: 'mapping', mapping: '' },
			...data,
		})
		created.push(rule.id)
		return rule.id
	}

	async function openRule(page: Page, id: string): Promise<Locator> {
		const root = await resolveAppRoot(page)
		await page.goto(`${root}/rules/${id}`, { waitUntil: 'domcontentloaded' })
		const main = page.getByRole('main')
		await expect(
			main.getByRole('heading', { level: 2, name: /^Rule: / }),
		).toBeVisible({ timeout: 30_000 })
		return main
	}

	async function pick(page: Page, combobox: Locator, word: string): Promise<void> {
		await combobox.click()
		await page.getByRole('option').filter({ hasText: word }).first().click()
	}

	/** Save, and wait for the object PUT/PATCH to come back. */
	async function save(page: Page, main: Locator): Promise<void> {
		const written = page.waitForResponse(
			(r) =>
				/\/objects\/integriq\/rule\//.test(r.url())
				&& ['PUT', 'PATCH', 'POST'].includes(r.request().method()),
		)
		await main.getByRole('button', { name: 'Save', exact: true }).click()
		expect((await written).ok()).toBeTruthy()
		await expect(
			main.getByRole('button', { name: 'Save', exact: true }),
		).toBeDisabled()
	}

	const rawToggle = (main: Locator) =>
		main.getByRole('button', {
			name: /Edit conditions as raw JSON|Switch back to visual builder/,
		})
	const rawEditor = (main: Locator) =>
		main.getByRole('textbox', { name: 'Conditions (JSON Logic)' })

	test.beforeAll(async ({ browser, baseURL }) => {
		api = await makeApiClient(browser, baseURL!)
	})

	test.afterAll(async () => {
		for (const id of created) {
			await deleteObject(api, 'rule', id)
		}
		await api?.dispose()
	})

	test('Save and Discard wake up only once a field is edited', async ({
		page,
	}) => {
		// @e2e rule-editor-ui::discard-is-unavailable-with-no-unsaved-edits
		// @e2e rule-editor-ui::editing-a-field-marks-the-page-dirty
		const id = await seedRule('dirty')
		const main = await openRule(page, id)
		const discard = main.getByRole('button', { name: 'Discard', exact: true })
		const saveButton = main.getByRole('button', { name: 'Save', exact: true })
		await expect(discard).toBeDisabled()
		await expect(saveButton).toBeDisabled()

		await main
			.getByRole('textbox', { name: 'Description' })
			.fill('edited in the browser')
		await expect(discard).toBeEnabled()
		await expect(saveButton).toBeEnabled()
	})

	test('Discard puts back the stored rule, conditions included', async ({
		page,
	}) => {
		// @e2e rule-editor-ui::discard-restores-the-last-persisted-version
		const id = await seedRule('discard')
		const main = await openRule(page, id)
		const name = main.getByRole('textbox', { name: 'Name *' })
		await name.fill(`${runId} renamed`)
		await main.getByRole('textbox', { name: 'Value' }).fill('archived')

		await main.getByRole('button', { name: 'Discard', exact: true }).click()
		await expect(name).toHaveValue(`${runId} discard`)
		await expect(main.getByRole('textbox', { name: 'Value' })).toHaveValue(
			'active',
		)
		await expect(
			main.getByRole('button', { name: 'Discard', exact: true }),
		).toBeDisabled()

		// The raw editor is rendered from the restored tree, not the edited one.
		await rawToggle(main).click()
		const raw = JSON.parse(await rawEditor(main).inputValue())
		expect(JSON.stringify(raw)).toContain('"active"')
		expect(JSON.stringify(raw)).not.toContain('archived')
		expect((await find(api, 'rule', id)).name).toBe(`${runId} discard`)
	})

	test('a rule that cannot be loaded says so and Retry asks again', async ({
		page,
	}) => {
		// @e2e rule-editor-ui::load-failure-offers-retry
		const root = await resolveAppRoot(page)
		const missing = '00000000-0000-4000-8000-000000000000'
		await page.goto(`${root}/rules/${missing}`, {
			waitUntil: 'domcontentloaded',
		})
		const note = page
			.getByRole('main')
			.getByRole('note', { name: 'The requested rule could not be found' })
		await expect(note).toBeVisible({ timeout: 30_000 })

		const again = page.waitForRequest(
			(r) => r.method() === 'GET' && r.url().includes(missing),
		)
		await note.getByRole('button', { name: 'Retry' }).click()
		await again
		await expect(note).toBeVisible()
	})

	test('the action is a select over the four request methods and is saved', async ({
		page,
	}) => {
		// @e2e rule-editor-ui::the-required-action-field-is-editable
		const id = await seedRule('action')
		const main = await openRule(page, id)
		const action = main.getByRole('combobox', { name: 'Action', exact: true })
		await action.click()
		const options = (await page.getByRole('option').allInnerTexts()).map((o) =>
			o.replace(/\s+/g, ''),
		)
		expect(options).toEqual([
			'Post(Create)',
			'Get(Read)',
			'Put(Update)',
			'Delete(Delete)',
		])
		await page.getByRole('option').filter({ hasText: 'Read' }).click()

		await save(page, main)
		expect((await find(api, 'rule', id)).action).toBe('get')
	})

	test('adding a condition and a group grows the tree', async ({ page }) => {
		// @e2e rule-editor-ui::adding-a-child-to-a-group
		const id = await seedRule('children')
		const main = await openRule(page, id)
		await expect(main.getByRole('textbox', { name: 'Field' })).toHaveCount(1)

		await main.getByRole('button', { name: 'Add condition' }).first().click()
		await expect(main.getByRole('textbox', { name: 'Field' })).toHaveCount(2)
		await main.getByRole('button', { name: 'Add group' }).first().click()
		await expect(
			main.getByRole('combobox', { name: 'Group operator' }),
		).toHaveCount(2)
		await expect(
			main.getByRole('button', { name: 'Save', exact: true }),
		).toBeEnabled()

		await rawToggle(main).click()
		const tree = JSON.parse(await rawEditor(main).inputValue())
		const root = tree.and ?? tree.or
		expect(root).toHaveLength(3)
		expect(
			root.some(
				(child: Record<string, unknown>) => 'and' in child || 'or' in child,
			),
		).toBeTruthy()
	})

	test('a unary operator drops the value slot and keeps the field', async ({
		page,
	}) => {
		// @e2e rule-editor-ui::operator-change-reshapes-leaf-arguments
		const id = await seedRule('operator')
		const main = await openRule(page, id)
		const operator = main.getByRole('combobox', {
			name: 'Operator',
			exact: true,
		})
		await operator.click()
		const unary = page
			.getByRole('option')
			.filter({ hasText: /not set|is empty|missing|truthy|falsy|^not/i })
			.first()
		const unaryText = (await unary.innerText()).replace(/\s+/g, ' ')
		await unary.click()

		await expect(main.getByRole('textbox', { name: 'Value' })).toHaveCount(0)
		await expect(main.getByRole('textbox', { name: 'Field' })).toHaveValue(
			'status',
		)

		await rawToggle(main).click()
		const raw = await rawEditor(main).inputValue()
		expect(raw, `after picking ${unaryText}`).toContain('"status"')
		expect(raw).not.toContain('"active"')
	})

	test('picking an action type swaps the form below it', async ({ page }) => {
		// @e2e rule-editor-ui::selecting-an-action-type-swaps-the-form
		const id = await seedRule('swap')
		const main = await openRule(page, id)
		await expect(
			main.getByRole('combobox', { name: 'Mapping', exact: true }),
		).toBeVisible()
		await expect(
			main.getByRole('spinbutton', { name: 'HTTP status code' }),
		).toHaveCount(0)

		await pick(
			page,
			main.getByRole('combobox', { name: 'Action type' }),
			'Error',
		)
		await expect(
			main.getByRole('spinbutton', { name: 'HTTP status code' }),
		).toBeVisible()
		await expect(
			main.getByRole('textbox', { name: 'Error message' }),
		).toBeVisible()
		await expect(
			main.getByRole('combobox', { name: 'Mapping', exact: true }),
		).toHaveCount(0)
	})

	test('a rule with only a top-level type shows it in the picker', async ({
		page,
	}) => {
		// @e2e rule-editor-ui::a-legacy-rules-type-populates-the-picker
		const id = await seedRule('legacy type', {
			type: 'error',
			configuration: {},
		})
		const main = await openRule(page, id)
		const picker = main.getByRole('combobox', { name: 'Action type' })
		await expect(
			picker.locator('xpath=ancestor::*[contains(@class,"v-select")][1]'),
		).toContainText('Error')
		await expect(
			main.getByRole('spinbutton', { name: 'HTTP status code' }),
		).toBeVisible()
	})

	test('conditions stored as a bare leaf load as a group', async ({ page }) => {
		// @e2e rule-editor-ui::legacy-condition-shapes-normalise-on-load
		const id = await seedRule('bare leaf', { conditions: STATUS_ACTIVE })
		const main = await openRule(page, id)
		await expect(
			main.getByRole('combobox', { name: 'Group operator' }),
		).toHaveCount(1)
		await expect(main.getByRole('textbox', { name: 'Field' })).toHaveValue(
			'status',
		)
		await expect(main.getByRole('textbox', { name: 'Value' })).toHaveValue(
			'active',
		)
	})

	test('raw JSON and the visual builder show the same conditions', async ({
		page,
	}) => {
		// @e2e rule-editor-ui::raw-json-round-trips-through-the-visual-builder
		// @e2e rule-editor-ui::conditions-are-normalised-on-input
		const id = await seedRule('round trip', { conditions: {} })
		const main = await openRule(page, id)
		const pasted = {
			and: [
				{ '==': [{ var: 'status' }, 'active'] },
				{ '>=': [{ var: 'age' }, 18] },
			],
		}
		await rawToggle(main).click()
		await rawEditor(main).fill(JSON.stringify(pasted))
		await rawToggle(main).click()

		const fields = main.getByRole('textbox', { name: 'Field' })
		await expect(fields).toHaveCount(2)
		await expect(fields.nth(0)).toHaveValue('status')
		await expect(fields.nth(1)).toHaveValue('age')
		await expect(
			main.getByRole('combobox', { name: 'Group operator' }),
		).toHaveCount(1)

		await rawToggle(main).click()
		const back = JSON.parse(await rawEditor(main).inputValue())
		expect(back.and).toHaveLength(2)
		expect(back.and[0]).toEqual(pasted.and[0])
		expect(JSON.stringify(back.and[1])).toMatch(/"age"/)
		expect(JSON.stringify(back.and[1])).toMatch(/18/)
	})

	test('text that is not JSON shows an error and blocks Save', async ({
		page,
	}) => {
		// @e2e rule-editor-ui::invalid-json-blocks-the-save
		const id = await seedRule('invalid json')
		const main = await openRule(page, id)
		await rawToggle(main).click()
		await rawEditor(main).fill('{"and": [ {"==": ')
		await expect(main.locator('.rule-detail-page__helper--error')).toBeVisible()
		await expect(
			main.getByRole('button', { name: 'Save', exact: true }),
		).toBeDisabled()

		await rawEditor(main).fill(
			JSON.stringify({
				and: [STATUS_ACTIVE, { '==': [{ var: 'kind' }, 'melding'] }],
			}),
		)
		await expect(
			main.getByRole('button', { name: 'Save', exact: true }),
		).toBeEnabled()
	})

	test('clearing every condition stores an empty object', async ({ page }) => {
		// @e2e rule-editor-ui::an-empty-condition-set-is-stored-as-an-empty-object
		const id = await seedRule('empty')
		const main = await openRule(page, id)
		await main.getByRole('button', { name: 'Remove condition' }).click()
		await expect(main.getByRole('textbox', { name: 'Field' })).toHaveCount(0)
		const put = page.waitForRequest(
			(r) =>
				r.method() === 'PUT' && /\/objects\/integriq\/rule\//.test(r.url()),
		)
		await save(page, main)

		// The page writes a bare empty object, not an empty operator or an array.
		expect((await put).postDataJSON().conditions).toEqual({})
		// OpenRegister drops an empty object on write; what reads back must not
		// be the old tree, an operator or an array.
		const stored = (await find(api, 'rule', id)).conditions
		expect(
			stored === undefined
				|| stored === null
				|| JSON.stringify(stored) === '{}',
			JSON.stringify(stored),
		).toBeTruthy()
	})
	test('the picked action type is saved at the top-level type the engine dispatches on', async ({
		page,
	}) => {
		// @e2e rule-editor-ui::the-picked-type-reaches-the-property-the-engine-reads
		const id = await seedRule('top-level type')
		const main = await openRule(page, id)
		await pick(
			page,
			main.getByRole('combobox', { name: 'Action type' }),
			'Error',
		)
		await save(page, main)

		const stored = await find(api, 'rule', id)
		expect(stored.type).toBe('error')
		expect(stored.configuration?.type).toBe('error')
	})

	test('editing a mapping rule adds no error configuration', async ({ page }) => {
		// @e2e rule-editor-ui::a-non-error-rule-gains-no-error-configuration
		const id = await seedRule('no error bag')
		const main = await openRule(page, id)
		await main
			.getByRole('textbox', { name: 'Name *' })
			.fill(`${runId} no error bag renamed`)
		await save(page, main)

		const stored = await find(api, 'rule', id)
		expect(stored.name).toBe(`${runId} no error bag renamed`)
		expect(stored.type).toBe('mapping')
		expect(stored.configuration ?? {}).not.toHaveProperty('error')
	})

	test('configuration keys of other action types survive an edit', async ({
		page,
	}) => {
		// @e2e rule-editor-ui::sibling-configuration-keys-survive-an-edit
		const siblings = {
			// `authentication.keys` is left out on purpose: the rule lockdown
			// overlay redacts it from every read, so the page never holds it and
			// OpenRegister keeps the stored map on write. Only readable siblings
			// can be asserted from the browser.
			authentication: { type: 'apikey' },
			error: {
				code: 418,
				name: 'Teapot',
				message: 'kept',
				includeJsonLogicResult: true,
			},
			synchronization: 'sync-kept',
		}
		const id = await seedRule('siblings', {
			configuration: { type: 'mapping', mapping: '', ...siblings },
		})
		const main = await openRule(page, id)
		await main
			.getByRole('textbox', { name: 'Description' })
			.fill('only the description changes')
		const put = page.waitForRequest(
			(r) =>
				r.method() === 'PUT' && /\/objects\/integriq\/rule\//.test(r.url()),
		)
		await save(page, main)

		expect((await put).postDataJSON().configuration).toMatchObject(siblings)
		const stored = await find(api, 'rule', id)
		expect(stored.description).toBe('only the description changes')
		expect(stored.configuration).toMatchObject(siblings)
	})

	test('an action form writes only its own configuration slot', async ({
		page,
	}) => {
		// @e2e rule-editor-ui::a-form-edits-only-its-own-configuration-shape
		const id = await seedRule('own slot', {
			type: 'extend_input',
			configuration: {
				type: 'extend_input',
				extend_input: { properties: ['case.owner'] },
				mapping: 'mapping-kept',
			},
		})
		const main = await openRule(page, id)
		const property = main.getByRole('textbox', { name: 'Property (dot path)' })
		await expect(property).toHaveValue('case.owner')
		const put = page.waitForRequest(
			(r) =>
				r.method() === 'PUT' && /\/objects\/integriq\/rule\//.test(r.url()),
		)
		await property.fill('case.assignee')
		await save(page, main)

		const sent = (await put).postDataJSON().configuration
		expect(sent.extend_input).toEqual({ properties: ['case.assignee'] })
		expect(sent.mapping).toBe('mapping-kept')
		const stored = await find(api, 'rule', id)
		expect(stored.configuration.extend_input).toEqual({
			properties: ['case.assignee'],
		})
		expect(stored.configuration.mapping).toBe('mapping-kept')
	})

	test('each property row has a remove button named Remove row', async ({
		page,
	}) => {
		// @e2e rule-editor-ui::a-screen-reader-announces-the-remove-buttons-purpose
		const id = await seedRule('remove rows', {
			type: 'extend_input',
			configuration: {
				type: 'extend_input',
				extend_input: { properties: ['a.one', 'b.two'] },
			},
		})
		const main = await openRule(page, id)
		const remove = main.getByRole('button', { name: 'Remove row', exact: true })
		await expect(remove).toHaveCount(2)
		await remove.first().click()
		await expect(remove).toHaveCount(1)
		await expect(
			main.getByRole('textbox', { name: 'Property (dot path)' }),
		).toHaveValue('b.two')
	})

	test('text that is not a JSON array in the merge slot is refused, not stored', async ({
		page,
	}) => {
		// @e2e rule-editor-ui::invalid-json-slot-input-is-rejected-gracefully
		const merge = { merge: [[1], [2]] }
		const id = await seedRule('json slot', { conditions: { and: [merge] } })
		const main = await openRule(page, id)
		const slot = main.getByRole('textbox', { name: /Arrays to merge/ })
		await expect(slot).toBeVisible()

		await slot.fill('{"not": "an array"}')
		await expect(main.locator('.rule-condition-leaf__error')).toHaveText(
			'merge expects a JSON array',
		)
		await slot.fill('[[1], [2')
		await expect(main.locator('.rule-condition-leaf__error')).toContainText(
			'Invalid JSON',
		)

		// The tree still holds the last valid value.
		await rawToggle(main).click()
		const tree = JSON.parse(await rawEditor(main).inputValue())
		expect(tree.and[0]).toEqual(merge)
	})
})
