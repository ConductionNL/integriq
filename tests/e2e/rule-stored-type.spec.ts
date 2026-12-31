/*!
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * A rule whose stored type the action-type picker does not list (e.g.
 * `audit_trail`) is shown as stored and survives an edit untouched
 * (openspec/specs/rule-editor-ui/spec.md REQ-RULEUI-009), on the rule detail
 * page.
 *
 * Not here: "closed vocabularies are offered as selects" and "error fields
 * appear only for the error type" are stated for the new-rule modal, whose
 * select lists do not open on main (the focus trap takes the focus back, see
 * rule-editor-modal.spec.ts); the detail page shows the error fields as
 * placeholders, not pre-filled values.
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

const runId = `rulevocab-${Date.now().toString(36)}-${Math.random().toString(36).slice(2, 6)}`

test.describe('Rule detail: stored action type', () => {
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

	async function openRule(page: Page, id: string): Promise<Locator> {
		const root = await resolveAppRoot(page)
		await page.goto(`${root}/rules/${id}`, { waitUntil: 'domcontentloaded' })
		const main = page.getByRole('main')
		await expect(
			main.getByRole('heading', { level: 2, name: /^Rule: / }),
		).toBeVisible({ timeout: 30_000 })
		return main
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

	test('a stored type the picker does not list is shown as stored and survives an edit', async ({
		page,
	}) => {
		// @e2e rule-editor-ui::a-stored-type-with-no-option-is-preserved-not-rewritten
		const name = `${runId} audit type`
		const id = await seed('rule', {
			name,
			type: 'audit_trail',
			action: 'post',
			timing: 'before',
			configuration: { type: 'audit_trail' },
		})
		const main = await openRule(page, id)

		const picker = main.getByRole('combobox', { name: 'Action type' })
		await expect(
			picker.locator('xpath=ancestor::*[contains(@class,"v-select")][1]'),
		).toContainText('audit_trail')

		await main.getByRole('textbox', { name: 'Name *' }).fill(`${name} renamed`)
		const written = page.waitForResponse(
			(r) =>
				/\/objects\/integriq\/rule\//.test(r.url())
				&& ['PUT', 'PATCH', 'POST'].includes(r.request().method()),
		)
		await main.getByRole('button', { name: 'Save', exact: true }).click()
		expect((await written).ok()).toBeTruthy()

		const stored = await find(api, 'rule', id)
		expect(stored.name).toBe(`${name} renamed`)
		expect(stored.type).toBe('audit_trail')
	})
})
