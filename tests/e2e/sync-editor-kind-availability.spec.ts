/*!
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Synchronization detail page: which source and target kinds the selectors
 * offer, depending on what the backend reports about the Tables and Forms apps
 * (openspec/specs/sync-editor-ui/spec.md, REQ-SYNCUI-006 and REQ-SYNCUI-008).
 *
 * The page asks `/api/synchronizations/{tables,forms}-bridge/status` once on
 * mount. These tests answer that request themselves, so the GIVEN of each
 * scenario ("the backend reports ...") holds whether or not Tables or Forms is
 * installed on the instance. The synchronization is seeded through the
 * OpenRegister object API (an API source and a register/schema target, so no
 * stored record already uses a Tables or Forms kind) and removed afterwards.
 */

import type { Page } from '@playwright/test'
import type { ApiClient } from './workflows/_fixture.ts'

import { expect, test } from '@playwright/test'
import { resolveAppRoot } from './support/appRoot.ts'
import { createObject, deleteObject, makeApiClient } from './workflows/_fixture.ts'

const runId = `kinds-${Date.now().toString(36)}-${Math.random().toString(36).slice(2, 6)}`

test.describe('Synchronization editor: source and target kinds follow the bridges', () => {
	let api: ApiClient
	let syncId = ''

	test.beforeAll(async ({ browser, baseURL }) => {
		api = await makeApiClient(browser, baseURL!)
		const obj = await createObject(api, 'synchronization', {
			name: `${runId} kinds`,
			sourceType: 'api',
			sourceConfig: {
				endpoint: '/people',
				idPosition: 'id',
				resultsPosition: 'results',
			},
			targetType: 'register/schema',
			targetConfig: {},
			conditions: [],
		})
		syncId = obj.id
	})

	test.afterAll(async () => {
		if (syncId) {
			await deleteObject(api, 'synchronization', syncId)
		}
		await api?.dispose()
	})

	/** Answer the two bridge status probes, then open the page and return a reader for a selector's options. */
	async function open(page: Page, tables: boolean, forms: boolean) {
		await page.route('**/api/synchronizations/tables-bridge/status', (route) =>
			route.fulfill({ json: { enabled: tables } }),
		)
		await page.route('**/api/synchronizations/forms-bridge/status', (route) =>
			route.fulfill({ json: { enabled: forms } }),
		)
		const root = await resolveAppRoot(page)
		const statuses = Promise.all([
			page.waitForResponse('**/api/synchronizations/tables-bridge/status'),
			page.waitForResponse('**/api/synchronizations/forms-bridge/status'),
		])
		await page.goto(`${root}/synchronizations/${syncId}`, {
			waitUntil: 'domcontentloaded',
		})
		await statuses
		const main = page.getByRole('main')
		await expect(
			main.getByRole('heading', { name: 'Conditions', exact: true }),
		).toBeVisible({
			timeout: 30_000,
		})
		return async (
			selector: 'Source type' | 'Target type',
		): Promise<string[]> => {
			await main.getByRole('combobox', { name: selector }).click()
			const options = await page
				.getByRole('option')
				.evaluateAll((els) =>
					els.map((el) =>
						(el.textContent ?? '').replace(/\s+/g, ' ').trim(),
					),
				)
			await page.keyboard.press('Escape')
			return options
		}
	}

	// @e2e sync-editor-ui::nextcloud-table-kind-is-hidden-when-tables-is-unavailable
	test('Nextcloud Table is not offered while the backend says Tables is unavailable', async ({
		page,
	}) => {
		const offered = await open(page, false, false)
		const source = await offered('Source type')
		const target = await offered('Target type')
		expect(source).toEqual(expect.arrayContaining(['API', 'Register/Schema']))
		expect(target).toEqual(expect.arrayContaining(['API', 'Register/Schema']))
		expect(source).not.toContain('Nextcloud Table')
		expect(target).not.toContain('Nextcloud Table')
	})

	// @e2e sync-editor-ui::nextcloud-form-kind-is-hidden-when-forms-is-unavailable
	test('Nextcloud Form is not offered as a source while the backend says Forms is unavailable', async ({
		page,
	}) => {
		const offered = await open(page, true, false)
		const source = await offered('Source type')
		// Tables is reported available, so the options really did come from the answered probes.
		expect(source).toContain('Nextcloud Table')
		expect(source).not.toContain('Nextcloud Form')
	})

	// @e2e sync-editor-ui::nextcloud-form-is-never-offered-as-a-target-kind
	test('Nextcloud Form is offered as a source but never as a target when Forms is available', async ({
		page,
	}) => {
		const offered = await open(page, true, true)
		expect(await offered('Source type')).toContain('Nextcloud Form')
		const target = await offered('Target type')
		expect(target).toContain('Nextcloud Table')
		expect(target).not.toContain('Nextcloud Form')
	})
})
