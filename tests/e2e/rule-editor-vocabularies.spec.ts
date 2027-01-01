/*!
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * The new-rule editor reached from an endpoint's "Add rule" dialog
 * (openspec/specs/rule-editor-ui/spec.md REQ-RULEUI-006 and -004): its
 * Timing / Action / Type selects and the error block that only belongs to the
 * `error` type.
 *
 * Not here: creating a runnable rule in one pass. Picking an Action from none
 * through the keyboard is not repeatable while the focus jump described below
 * closes the list, so that scenario waits for the app fix.
 *
 * Every test seeds its own endpoint through the OpenRegister object API and
 * removes it, and every rule it creates, afterwards.
 */

import type { Locator, Page } from '@playwright/test'
import type { ApiClient } from './workflows/_fixture.ts'

import { expect, test } from '@playwright/test'
import { resolveAppRoot } from './support/appRoot.ts'
import {
	createObject,
	deleteObject,
	findAll,
	makeApiClient,
} from './workflows/_fixture.ts'

const runId = `ruleeditor-${Date.now().toString(36)}-${Math.random().toString(36).slice(2, 6)}`

const ACTIONS = ['Post (Create)', 'Get (Read)', 'Put (Update)', 'Delete (Delete)']
/** The first types of the Type select, in order: enough to pick Mapping and return to Error. */
const TYPES = ['Error', 'Mapping', 'Synchronization']

test.describe('New-rule editor closed vocabularies', () => {
	let api: ApiClient
	const created: Array<[string, string]> = []

	async function seedEndpoint(
		label: string,
	): Promise<{ id: string; name: string }> {
		const name = `${runId} ${label}`
		const object = await createObject(api, 'endpoint', {
			name,
			endpoint: `/${runId}-${label}`,
			method: 'POST',
		})
		created.push(['endpoint', object.id])
		return { id: object.id, name }
	}

	async function openEditor(
		page: Page,
		endpointName: string,
	): Promise<{ add: Locator; editor: Locator }> {
		const root = await resolveAppRoot(page)
		await page.goto(`${root}/endpoints`, { waitUntil: 'domcontentloaded' })
		const row = page
			.getByTestId('cn-object-row')
			.filter({ hasText: endpointName })
		await expect(row).toBeVisible({ timeout: 30_000 })
		await row.getByRole('button', { name: 'Actions' }).click()
		await page.getByRole('menuitem', { name: 'Add rule' }).click()
		const add = page.getByRole('dialog', { name: 'Add rule to endpoint' })
		await expect(add).toBeVisible({ timeout: 20_000 })
		await add.getByTestId('add-endpoint-rule-new').click()
		const editor = page.getByRole('dialog', { name: 'Create rule' })
		await expect(editor).toBeVisible({ timeout: 20_000 })
		// The dialog moves the focus into itself shortly after it shows. Focus moved
		// to a select before that is taken away again, and the Enter that should pick
		// an option then lands on the Close button and closes the editor.
		await expect
			.poll(() =>
				editor.evaluate((dialog) => dialog.contains(document.activeElement)),
			)
			.toBe(true)
		return { add, editor }
	}

	/*
	 * The new-rule editor is a dialog over the Add rule dialog, and a click on one of
	 * its selects hands the focus to the editor's Close button within ~100 ms, which
	 * closes the list before an option can be clicked (see the header of
	 * rule-editor-modal.spec.ts). Keyboard input on the focused combobox does not
	 * wait on that, so the helpers below drive the selects the way a keyboard user
	 * does: focus, open with ArrowDown, read or type, Enter.
	 */

	/** The labels of every option a select offers, read while its list is open (it closes itself a moment later; Escape would close the whole dialog). */
	async function optionsOf(page: Page, combobox: Locator): Promise<string[]> {
		const listboxId = await combobox.getAttribute('aria-controls')
		for (let attempt = 0; attempt < 5; attempt++) {
			await combobox.focus()
			await page.keyboard.press('ArrowDown')
			const labels = await page.evaluate(
				(id) =>
					Array.from(
						document.querySelectorAll(`#${id} [role="option"]`),
					).map((el) =>
						(el.textContent || '').replace(/\s+/g, ' ').trim(),
					),
				listboxId,
			)
			if (labels.length > 0) {
				return labels
			}
			await page.waitForTimeout(300)
		}
		return []
	}

	/**
	 * Pick one option with the arrow keys, each press awaited in turn with nothing waited
	 * on in between: ArrowDown opens the list, each further press moves the highlight one
	 * option (from the current option; with none set the opening press already highlights the first), Enter
	 * takes it. Waiting inside the sequence lets the focus jump land on the Close button,
	 * and an Enter there closes the dialog. A press that raced the list opening leaves the
	 * old value in place, so the pick is checked on screen and repeated from what is shown.
	 *
	 * @param options the select's labels in order
	 */
	async function pick(
		page: Page,
		combobox: Locator,
		options: string[],
		label: string,
	): Promise<void> {
		const selected = combobox
			.locator('xpath=ancestor::div[contains(@class, "v-select")][1]')
			.locator('.vs__selected')
		const target = options.indexOf(label)
		for (let attempt = 0; attempt < 4; attempt++) {
			await expect(combobox).toHaveAttribute('aria-expanded', 'false', {
				timeout: 5_000,
			})
			const shown = (await selected.allInnerTexts())
				.join('')
				.replace(/\s+/g, ' ')
				.trim()
			if (shown === label && attempt >= 0) {
				return
			}
			const delta = target - Math.max(options.indexOf(shown), 0)
			await combobox.focus()
			await page.keyboard.press('ArrowDown')
			for (let step = 0; step < Math.abs(delta); step++) {
				await page.keyboard.press(delta >= 0 ? 'ArrowDown' : 'ArrowUp')
			}
			await page.keyboard.press('Enter')
			await page.waitForTimeout(400)
		}
		await expect(selected).toContainText(label)
	}

	test.beforeAll(async ({ browser, baseURL }) => {
		api = await makeApiClient(browser, baseURL!)
	})

	test.afterAll(async () => {
		for (const [schema, id] of created.reverse()) {
			await deleteObject(api, schema, id)
		}
		const leftovers = (await findAll(api, 'rule')).filter(
			(rule: Record<string, any>) => String(rule.name).startsWith(runId),
		)
		for (const rule of leftovers) {
			await deleteObject(api, 'rule', rule.id)
		}
		await api?.dispose()
	})

	test('Timing, Action and Type are selects with closed option lists', async ({
		page,
	}) => {
		// @e2e rule-editor-ui::closed-vocabularies-are-offered-as-selects
		const endpoint = await seedEndpoint('vocab')
		const { editor } = await openEditor(page, endpoint.name)

		// None of the three is a free-text input: each is a combobox.
		const timing = editor.getByRole('combobox', { name: 'Timing' })
		const action = editor.getByRole('combobox', { name: 'Action' })
		const type = editor.getByRole('combobox', { name: 'Type' })
		await expect(timing).toBeVisible()
		await expect(action).toBeVisible()
		await expect(type).toBeVisible()

		expect(await optionsOf(page, timing)).toEqual(['Before', 'After'])
		expect(await optionsOf(page, action)).toEqual(ACTIONS)

		const types = await optionsOf(page, type)
		for (const label of [
			'Error',
			'Mapping',
			'Synchronization',
			'Authentication',
			'Save object',
			'Flow',
		]) {
			expect(types).toContain(label)
		}
		expect(types.length).toBeGreaterThanOrEqual(17)
		expect(new Set(types).size).toBe(types.length)
	})

	test('The error fields show for the error type only', async ({ page }) => {
		// @e2e rule-editor-ui::error-fields-appear-only-for-the-error-type
		const endpoint = await seedEndpoint('errorfields')
		const { editor } = await openEditor(page, endpoint.name)
		const type = editor.getByRole('combobox', { name: 'Type' })

		// A fresh editor starts on `error`, with the four fields pre-filled.
		await expect(
			editor.getByRole('heading', { name: 'Error response' }),
		).toBeVisible()
		await expect(
			editor.getByRole('spinbutton', { name: 'Error Code' }),
		).toHaveValue('500')
		await expect(
			editor.getByRole('textbox', { name: 'Error Title' }),
		).toHaveValue('Something went wrong')
		await expect(
			editor.getByRole('textbox', { name: 'Error Message' }),
		).toHaveValue('We encountered an unexpected problem')
		await expect(
			editor.getByRole('checkbox', {
				name: 'Include JSON Logic results in errors array',
			}),
		).not.toBeChecked()

		await pick(page, type, TYPES, 'Mapping')
		await expect(editor).toBeVisible()
		await expect(
			editor.getByRole('heading', { name: 'Error response' }),
		).toHaveCount(0)
		await expect(
			editor.getByRole('spinbutton', { name: 'Error Code' }),
		).toHaveCount(0)
		await expect(
			editor.getByRole('textbox', { name: 'Error Title' }),
		).toHaveCount(0)

		await pick(page, type, TYPES, 'Error')
		await expect(
			editor.getByRole('heading', { name: 'Error response' }),
		).toBeVisible()
		await expect(
			editor.getByRole('spinbutton', { name: 'Error Code' }),
		).toHaveValue('500')
	})
})
