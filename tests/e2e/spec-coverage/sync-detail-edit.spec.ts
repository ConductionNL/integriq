/*!
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Spec coverage: openspec/specs/sync-editor-ui/spec.md, REQ-SYNCUI-001
 *   - Editing marks the page dirty
 *   - Save guarded and reset
 *
 * The synchronization detail page offers Save changes and Discard only while
 * the draft differs from the stored record. Each test drives the page as a
 * user would (type into Name / Description) and asserts what is on screen,
 * then the stored record where the scenario promises persistence.
 */

import type { Page } from '@playwright/test'
import type { ApiClient } from '../workflows/_fixture.ts'

import { expect, test } from '@playwright/test'
import {
	createObject,
	deleteObject,
	find,
	makeApiClient,
} from '../workflows/_fixture.ts'
import { APP_BASE } from './_helpers.ts'

const runId = `sde-${Date.now().toString(36)}-${Math.random().toString(36).slice(2, 6)}`

let api: ApiClient
let syncId = ''
let syncObjectId = ''
const NAME = `${runId} original`

async function openSync(page: Page): Promise<void> {
	await page.goto(`${APP_BASE}/synchronizations/${syncId}`, {
		waitUntil: 'domcontentloaded',
	})
	await expect(page.locator('#sync-source-type')).toBeVisible({ timeout: 25_000 })
}

const nameField = (page: Page) => page.getByLabel('Name', { exact: true })
const saveButton = (page: Page) => page.getByRole('button', { name: 'Save changes' })
const discardButton = (page: Page) => page.getByRole('button', { name: 'Discard' })

test.beforeAll(async ({ browser, baseURL }) => {
	api = await makeApiClient(browser, baseURL!)
	const obj = await createObject(api, 'synchronization', {
		name: NAME,
		description: 'seeded by sync-detail-edit.spec.ts',
		sourceType: 'api',
		targetType: 'register/schema',
	})
	syncObjectId = obj.id ?? obj.uuid
	syncId = obj.uuid ?? obj.id
})

test.afterAll(async () => {
	if (syncObjectId) await deleteObject(api, 'synchronization', syncObjectId)
	await api?.dispose()
})

test.describe('sync-editor-ui: synchronization detail page edit', () => {
	test('editing a field marks the page dirty, and restoring it clears the dirty state', async ({
		page,
	}) => {
		await openSync(page)
		await expect(nameField(page)).toHaveValue(NAME)
		// Pristine page: nothing to save or discard.
		await expect(saveButton(page)).toHaveCount(0)
		await expect(discardButton(page)).toHaveCount(0)

		await nameField(page).fill(`${NAME} edited`)
		await expect(saveButton(page)).toBeVisible()
		await expect(saveButton(page)).toBeEnabled()
		await expect(discardButton(page)).toBeVisible()

		// Typing the stored value back makes the normalised diff empty again.
		await nameField(page).fill(NAME)
		await expect(saveButton(page)).toHaveCount(0)
		await expect(discardButton(page)).toHaveCount(0)
	})

	test('editing the description also marks the page dirty', async ({ page }) => {
		await openSync(page)
		await page.locator('#sync-description').fill('a changed description')
		await expect(saveButton(page)).toBeVisible()
		await expect(discardButton(page)).toBeVisible()
	})

	test('save is blocked while the name is empty', async ({ page }) => {
		await openSync(page)
		await nameField(page).fill('')
		await expect(discardButton(page)).toBeVisible()
		await expect(saveButton(page)).toBeVisible()
		await expect(saveButton(page)).toBeDisabled()

		// Nothing was written while the button is disabled.
		const stored = await find(api, 'synchronization', syncObjectId)
		expect(stored.name).toBe(NAME)
	})

	test('discard resets the edits to the loaded state and nothing is persisted', async ({
		page,
	}) => {
		await openSync(page)
		await nameField(page).fill(`${NAME} thrown away`)
		await page.locator('#sync-description').fill('thrown away too')
		await expect(discardButton(page)).toBeVisible()

		await discardButton(page).click()

		await expect(nameField(page)).toHaveValue(NAME)
		await expect(page.locator('#sync-description')).toHaveValue(
			'seeded by sync-detail-edit.spec.ts',
		)
		await expect(saveButton(page)).toHaveCount(0)
		const stored = await find(api, 'synchronization', syncObjectId)
		expect(stored.name).toBe(NAME)
	})

	test('save persists the edit and the page is clean again', async ({ page }) => {
		await openSync(page)
		const renamed = `${NAME} saved`
		await nameField(page).fill(renamed)
		await saveButton(page).click()

		await expect(saveButton(page)).toHaveCount(0, { timeout: 15_000 })
		await expect(nameField(page)).toHaveValue(renamed)
		await expect
			.poll(
				async () => (await find(api, 'synchronization', syncObjectId)).name,
			)
			.toBe(renamed)

		// Put the record back for any later test.
		await api.request.put(
			`/index.php/apps/openregister/api/objects/integriq/synchronization/${syncObjectId}`,
			{
				data: {
					name: NAME,
					description: 'seeded by sync-detail-edit.spec.ts',
					sourceType: 'api',
					targetType: 'register/schema',
				},
				failOnStatusCode: false,
			},
		)
	})
})
