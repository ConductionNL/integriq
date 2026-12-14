/*
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * The consumer editor never shows a stored credential
 * (openspec/specs/consumer-management/spec.md, write-only credential).
 */
import { expect, test } from '@playwright/test'
import { APP_BASE } from './spec-coverage/_helpers.ts'

const OR_BASE = '/index.php/apps/openregister/api/objects/integriq'
const OCS = { 'OCS-APIRequest': 'true' }
const RUN = Date.now().toString(36)
const SECRET = `stored-secret-${RUN}`

test.describe('consumer editor: write-only credential', () => {
	let consumerId = ''

	test.beforeEach(async ({ request }) => {
		const resp = await request.post(`${OR_BASE}/consumer`, {
			headers: OCS,
			failOnStatusCode: false,
			data: {
				name: `E2E stored credential ${RUN}`,
				description: 'Seeded by tests/e2e/consumer-editor-credential.spec.ts',
				authorizationType: 'apiKey',
				authorizationConfiguration: { key: SECRET },
				userId: 'admin',
			},
		})
		expect(resp.status(), 'seeding a consumer with a credential must succeed').toBeLessThan(300)
		const body = await resp.json()
		consumerId = String(body.id ?? body.uuid ?? body['@self']?.id)
	})

	test.afterEach(async ({ request }) => {
		if (consumerId !== '') {
			await request.delete(`${OR_BASE}/consumer/${consumerId}`, { headers: OCS, failOnStatusCode: false })
		}
	})

	// @e2e consumer-management::the-credential-field-opens-empty-on-edit
	test('editing a consumer with a stored credential opens the credential editor empty and says why', async ({ page }) => {
		// The Consumers page opens its own consumer editor (slots['form-dialog']);
		// the detail page's Edit is the generic schema form.
		await page.goto(`${APP_BASE}/consumers`, { waitUntil: 'domcontentloaded' })
		const row = page.getByTestId('cn-object-row').filter({ hasText: `E2E stored credential ${RUN}` })
		await expect(row).toBeVisible({ timeout: 20_000 })
		await row.getByRole('button', { name: 'Actions' }).click()
		await page.getByRole('menuitem', { name: 'Edit' }).click()

		const dialog = page.getByRole('dialog')
		await expect(dialog).toBeVisible({ timeout: 20_000 })
		const field = dialog.locator('.cn-consumer-editor__field').filter({ hasText: 'Authorization configuration' })
		await expect(field).toBeVisible()

		// The editor is empty: the stored credential is never read back into it.
		const editor = field.locator('.cm-content')
		await expect(editor).toBeVisible()
		// CodeMirror renders its placeholder only while the document is empty,
		// so a visible placeholder is the editor saying it holds nothing.
		await expect(editor.locator('.cm-placeholder')).toBeVisible()
		await expect(editor).not.toContainText(SECRET)
		await expect(dialog).not.toContainText(SECRET)

		// The help text says this is the write-only boundary, not a missing value.
		await expect(field.locator('.cn-consumer-editor__helper')).toContainText(
			'Write-only, so it always opens empty. That is not a missing value.',
		)
	})
	// @e2e consumer-management::clearing-the-credential-is-explicit
	test('the clear control sends authorizationConfiguration: null on save', async ({ page }) => {
		await page.goto(`${APP_BASE}/consumers`, { waitUntil: 'domcontentloaded' })
		const row = page.getByTestId('cn-object-row').filter({ hasText: `E2E stored credential ${RUN}` })
		await expect(row).toBeVisible({ timeout: 20_000 })
		await row.getByRole('button', { name: 'Actions' }).click()
		await page.getByRole('menuitem', { name: 'Edit' }).click()
		const dialog = page.getByRole('dialog')
		await expect(dialog).toBeVisible({ timeout: 20_000 })

		// Saving without touching the credential leaves it alone: the payload does not name it.
		await expect(dialog.getByText('The stored credential will be removed when you save.')).toHaveCount(0)
		await dialog.getByRole('button', { name: 'Clear stored credential' }).click()
		await expect(dialog.getByText('The stored credential will be removed when you save.')).toBeVisible()
		await expect(dialog.getByRole('button', { name: 'Clear stored credential' })).toBeDisabled()

		// The consumer object write itself, not the scope sub-resource calls around it.
		const write = page.waitForRequest((req) =>
			['POST', 'PUT', 'PATCH'].includes(req.method())
			&& new RegExp(`/consumer/${consumerId}(\\?|$)`).test(req.url()))
		await dialog.getByRole('button', { name: /^Save$/ }).click()
		const body = (await write).postDataJSON()
		expect(body).toHaveProperty('authorizationConfiguration', null)
		await expect(dialog).toBeHidden({ timeout: 20_000 })
	})
})
