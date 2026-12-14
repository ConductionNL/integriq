/*
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Editing an existing consumer's allowlist: removing the last entry and
 * repairing a legacy comma-joined value (openspec/specs/consumer-management/spec.md).
 */
import type { APIRequestContext, Page, Request } from '@playwright/test'

import { expect, test } from '@playwright/test'
import { APP_BASE } from './spec-coverage/_helpers.ts'

const OR_BASE = '/index.php/apps/openregister/api/objects/integriq'
const OCS = { 'OCS-APIRequest': 'true' }
const RUN = Date.now().toString(36)

type Consumer = Record<string, unknown>

let created: string[] = []

async function seedConsumer(request: APIRequestContext, name: string, data: Consumer): Promise<string> {
	const resp = await request.post(`${OR_BASE}/consumer`, {
		headers: OCS,
		failOnStatusCode: false,
		data: { name, description: 'Seeded by tests/e2e/consumer-allowlist-edit.spec.ts', userId: 'admin', ...data },
	})
	expect(resp.status(), `seeding ${name}`).toBeLessThan(300)
	const body = await resp.json()
	const id = String(body.id ?? body.uuid ?? body['@self']?.id)
	created.push(id)
	return id
}

async function stored(request: APIRequestContext, id: string): Promise<Consumer> {
	const resp = await request.get(`${OR_BASE}/consumer/${id}`, { headers: OCS })
	expect(resp.status()).toBe(200)
	return await resp.json()
}

/** Opens the consumer editor for a row of the Consumers page. */
async function openEditor(page: Page, name: string) {
	await page.goto(`${APP_BASE}/consumers`, { waitUntil: 'domcontentloaded' })
	const row = page.getByTestId('cn-object-row').filter({ hasText: name })
	await expect(row).toBeVisible({ timeout: 20_000 })
	await row.getByRole('button', { name: 'Actions' }).click()
	await page.getByRole('menuitem', { name: 'Edit' }).click()
	const dialog = page.getByRole('dialog')
	await expect(dialog.locator('.cn-consumer-editor')).toBeVisible({ timeout: 20_000 })
	return dialog
}

/** Opens the create form from the Consumers page. */
async function openCreate(page: Page) {
	await page.goto(`${APP_BASE}/consumers`, { waitUntil: 'domcontentloaded' })
	await page.getByRole('button', { name: /^(\+ )?Add/ }).first().click()
	const dialog = page.getByRole('dialog')
	await expect(dialog.locator('.cn-consumer-editor')).toBeVisible({ timeout: 20_000 })
	return dialog
}

/** Clicks Save and returns the write request the editor sent. */
async function save(page: Page, dialog: ReturnType<Page['getByRole']>): Promise<Request> {
	const write = page.waitForRequest((req) =>
		['POST', 'PUT', 'PATCH'].includes(req.method()) && /\/consumer(\/|$|\?)/.test(req.url()))
	await dialog.getByRole('button', { name: /^(Save|Create)$/ }).click()
	const req = await write
	await expect(dialog).toBeHidden({ timeout: 20_000 })
	return req
}

/** Adds one entry to a taggable allowlist select. */
async function addEntry(page: Page, dialog: ReturnType<Page['getByRole']>, label: string, value: string) {
	const combo = dialog.getByRole('combobox', { name: label })
	await combo.click()
	await page.keyboard.type(value)
	await page.keyboard.press('Enter')
}


test.describe('consumer editor: editing an allowlist', () => {
	test.beforeEach(() => {
		created = []
	})

	test.afterEach(async ({ request }) => {
		for (const id of created) {
			await request.delete(`${OR_BASE}/consumer/${id}`, { headers: OCS, failOnStatusCode: false })
		}
	})

	// @e2e consumer-management::removing-the-last-allowlist-entry-stops-restricting-rather-than-denying-all
	test('removing the last allowed domain saves null, not an empty list', async ({ page, request }) => {
		const name = `E2E last domain ${RUN}`
		const id = await seedConsumer(request, name, { authorizationType: 'none', domains: ['example.com'] })
		const dialog = await openEditor(page, name)
		const chip = dialog.locator('.vs__selected').filter({ hasText: 'example.com' })
		await expect(chip).toBeVisible()
		await chip.getByRole('button').click()
		await expect(chip).toHaveCount(0)
		const req = await save(page, dialog)
		expect(req.postDataJSON()).toHaveProperty('domains', null)
		const after = await stored(request, id)
		expect(after.domains ?? null).toBeNull()
	})
})
