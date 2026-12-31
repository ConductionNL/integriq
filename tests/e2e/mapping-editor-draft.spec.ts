/*!
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Mapping detail page: cancelling a rule dialog persists nothing, and the live
 * output follows a rule change without a reload
 * (openspec/specs/mapping-editor-ui/spec.md, REQ-MAPUI).
 *
 * Each test seeds its own mapping through the OpenRegister object API and
 * removes it afterwards. Persistence is read back through the API.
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

const runId = `mapdraft-${Date.now().toString(36)}-${Math.random().toString(36).slice(2, 6)}`

test.describe('Mapping detail page: drafts and live output', () => {
	let api: ApiClient
	const created: string[] = []

	async function seedMapping(name: string): Promise<string> {
		const mapping = await createObject(api, 'mapping', {
			name: `${runId} ${name}`,
			passThrough: false,
			mapping: { fullName: '{{ name }}' },
			cast: {},
			unset: [],
		})
		created.push(mapping.id)
		return mapping.id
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

	test.beforeAll(async ({ browser, baseURL }) => {
		api = await makeApiClient(browser, baseURL!)
	})

	test.afterAll(async () => {
		for (const id of created) {
			await deleteObject(api, 'mapping', id)
		}
		await api?.dispose()
	})

	test('cancelling the rule dialog leaves the stored mapping unchanged', async ({
		page,
	}) => {
		// @e2e mapping-editor-ui::cancelling-discards-rule-edits
		const id = await seedMapping('cancel')
		const main = await openMapping(page, id)

		const writes: string[] = []
		page.on('request', (r) => {
			if (
				/\/objects\/integriq\/mapping\//.test(r.url())
				&& ['PUT', 'PATCH', 'POST'].includes(r.method())
			)
				writes.push(r.url())
		})

		await main.getByRole('button', { name: 'Add mapping rule' }).click()
		const dialog = page.getByRole('dialog', { name: 'Add mapping rule' })
		await expect(dialog).toBeVisible()
		await dialog
			.getByRole('textbox', { name: 'Target property' })
			.fill('postcode')
		await dialog.locator('textarea').fill('{{ address.zip }}')
		await dialog.getByRole('button', { name: 'Cancel' }).click()
		await expect(dialog).toBeHidden()

		await expect(
			main.locator('td.cn-rules-editor__cell-key', { hasText: 'postcode' }),
		).toHaveCount(0)
		await page.waitForTimeout(800)
		expect(writes).toEqual([])
		const obj = (await find(api, 'mapping', id)) as Record<string, any>
		expect(obj.mapping).toEqual({ fullName: '{{ name }}' })
	})

	test('the live output re-runs when a rule is added', async ({ page }) => {
		// @e2e mapping-editor-ui::live-output-follows-the-draft
		const id = await seedMapping('live')
		const main = await openMapping(page, id)

		await page
			.getByLabel('Sample input (JSON)')
			.fill(JSON.stringify({ name: 'Ada', address: { zip: '3511AB' } }))
		const output = main.locator('pre.cn-mapping-result__pre')
		await expect(output).toContainText('Ada')
		await expect(output).not.toContainText('3511AB')

		await main.getByRole('button', { name: 'Add mapping rule' }).click()
		const dialog = page.getByRole('dialog', { name: 'Add mapping rule' })
		await dialog
			.getByRole('textbox', { name: 'Target property' })
			.fill('postcode')
		await dialog.locator('textarea').fill('{{ address.zip }}')
		await dialog.getByRole('button', { name: 'Add rule' }).click()

		await expect(output).toContainText('3511AB', { timeout: 15_000 })
	})
})
