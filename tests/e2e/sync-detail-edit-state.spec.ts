/*!
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Spec coverage: openspec/specs/sync-editor-ui/spec.md (REQ-SYNCUI-001,
 * the synchronization detail page's edit state).
 *
 * The detail page keeps a working copy beside the stored record. Changing a
 * field marks the page dirty and shows "Save changes" and "Discard" in the
 * header; "Save changes" is blocked while the name is blank; "Discard"
 * restores the stored state and the buttons go away. Nothing is written until
 * Save is pressed.
 *
 * The synchronization is seeded through OpenRegister's object API and deleted
 * again; no sync is run.
 */

import type { ApiClient } from './workflows/_fixture.ts'

import { expect, test } from '@playwright/test'
import { APP_BASE } from './spec-coverage/_helpers.ts'
import {
	createObject,
	deleteObject,
	find,
	idOf,
	makeApiClient,
	makeRunId,
} from './workflows/_fixture.ts'

const RUN = makeRunId()
const NAME = `e2e-sync-edit-${RUN}`

let api: ApiClient
let syncId = ''

test.beforeAll(async ({ browser, baseURL }) => {
	api = await makeApiClient(browser, baseURL!)
	const sync = await createObject(api, 'synchronization', {
		name: NAME,
		description: 'Seeded by sync-detail-edit-state.spec.ts',
		sourceType: 'api',
		sourceConfig: { endpoint: '', resultsPosition: 'results' },
		targetType: 'register/schema',
		conditions: [],
		followUps: [],
		actions: [],
		configurations: [],
	})
	syncId = idOf(sync)
})

test.afterAll(async () => {
	if (syncId) {
		await deleteObject(api, 'synchronization', syncId).catch(() => undefined)
	}
	await api?.dispose()
})

test.describe('sync-editor-ui: the detail page edit state', () => {
	test.beforeEach(async ({ page }) => {
		await page.goto(`${APP_BASE}/synchronizations/${syncId}`)
		await expect(page.getByLabel('Name', { exact: true })).toHaveValue(NAME, {
			timeout: 30_000,
		})
	})

	// @e2e sync-editor-ui::editing-marks-the-page-dirty
	test('changing a field offers Save changes and Discard, and only then', async ({
		page,
	}) => {
		const save = page.getByRole('button', { name: 'Save changes' })
		const discard = page.getByRole('button', { name: 'Discard' })
		await expect(save).toHaveCount(0)
		await expect(discard).toHaveCount(0)

		await page.getByLabel('Name', { exact: true }).fill(`${NAME}-edited`)
		await expect(save).toBeVisible()
		await expect(discard).toBeVisible()

		// Putting the original value back is no change at all: the page is clean again.
		await page.getByLabel('Name', { exact: true }).fill(NAME)
		await expect(save).toHaveCount(0)
		await expect(discard).toHaveCount(0)
	})

	// @e2e sync-editor-ui::save-guarded-and-reset
	test('a blank name blocks Save and Discard restores the stored state', async ({
		page,
	}) => {
		const name = page.getByLabel('Name', { exact: true })
		const save = page.getByRole('button', { name: 'Save changes' })

		await name.fill('   ')
		await expect(save).toBeDisabled()

		await name.fill(`${NAME}-edited`)
		await expect(save).toBeEnabled()

		await page.getByRole('button', { name: 'Discard' }).click()
		await expect(name).toHaveValue(NAME)
		await expect(save).toHaveCount(0)
	})

	// @e2e sync-editor-ui::cancelling-discards-every-edit
	test('discarded edits never reach the stored record', async ({ page }) => {
		await page.getByLabel('Name', { exact: true }).fill(`${NAME}-edited`)
		await page.locator('#sync-description').fill('changed and then thrown away')
		await page.getByRole('button', { name: 'Discard' }).click()

		await expect(page.getByLabel('Name', { exact: true })).toHaveValue(NAME)
		await page.reload()
		await expect(page.getByLabel('Name', { exact: true })).toHaveValue(NAME, {
			timeout: 30_000,
		})

		const stored = await find(api, 'synchronization', syncId)
		expect(stored.name).toBe(NAME)
		expect(stored.description).toBe('Seeded by sync-detail-edit-state.spec.ts')
	})
})
