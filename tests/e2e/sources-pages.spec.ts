/*!
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Spec coverage: openspec/specs/source-management/spec.md (UI scenarios: the
 * Sources index shows content, its Add button opens the creation form, and the
 * source logs sub-page mounts).
 */

import { expect, test } from '@playwright/test'

const OBJECTS = '/index.php/apps/openregister/api/objects/integriq'

// A cookie-session API call without this header fails Nextcloud's CSRF check (412).
test.use({ extraHTTPHeaders: { 'OCS-APIRequest': 'true' } })

test.describe('sources pages', () => {
	let sourceId = ''

	test.afterEach(async ({ request }) => {
		if (sourceId !== '') {
			await request.delete(`${OBJECTS}/source/${sourceId}`, {
				failOnStatusCode: false,
			})
			sourceId = ''
		}
	})

	// @e2e source-management::sources-list-page-mounts-and-shows-content
	test('the Sources page shows a seeded source in its list', async ({
		page,
		request,
	}) => {
		const name = `E2E sources page ${Date.now()}`
		const resp = await request.post(`${OBJECTS}/source`, {
			data: {
				name,
				version: '1.0.0',
				location: 'https://pages.example.org/api',
				type: 'api',
			},
			failOnStatusCode: false,
		})
		expect(resp.status(), 'seeding a source must succeed').toBeLessThan(300)
		const body = await resp.json()
		sourceId = String(body.id ?? body.uuid ?? body['@self']?.id)

		await page.goto('/index.php/apps/integriq/sources')
		await expect(
			page.getByRole('heading', { name: 'Sources', exact: true }).first(),
		).toBeVisible({ timeout: 30_000 })
		await page
			.getByRole('columnheader', { name: /Name/ })
			.getByRole('button')
			.last()
			.click()
		await page.getByLabel('Contains').fill(name)
		await page.getByRole('button', { name: 'Apply' }).click()
		await expect(page.getByRole('row').filter({ hasText: name })).toHaveCount(1)
	})

	// @e2e source-management::add-source-button-opens-the-creation-modal
	test('Add opens a dialog with the source creation fields', async ({ page }) => {
		await page.goto('/index.php/apps/integriq/sources')
		await page.getByRole('button', { name: /^Add/ }).first().click()
		const dialog = page.getByRole('dialog')
		await expect(dialog).toBeVisible({ timeout: 20_000 })
		await expect(dialog.getByLabel('Name').first()).toBeVisible()
		await expect(dialog.getByLabel('Location').first()).toBeVisible()
	})

	// @e2e source-management::source-logs-sub-page-mounts
	test('the source logs page mounts under Sources', async ({ page }) => {
		await page.goto('/index.php/apps/integriq/sources/logs')
		await expect(page).toHaveURL(/\/sources\/logs/)
		await expect(
			page.getByRole('heading', { name: /logs/i }).first(),
		).toBeVisible({ timeout: 30_000 })
	})
})
