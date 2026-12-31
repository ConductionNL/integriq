/*!
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Two pages that were retired and must stay retired
 * (openspec/specs/openconnector-app-manifest/spec.md: "the Import page is
 * gone, and stays gone" and "settings live in the Nextcloud settings section,
 * not a page").
 */

import type { Page } from '@playwright/test'

import { expect, test } from '@playwright/test'

const APP_BASE = '/index.php/apps/integriq'

async function openApp(page: Page, path: string): Promise<void> {
	await page.goto(`${APP_BASE}${path}`, { waitUntil: 'domcontentloaded' })
	await expect(page.getByRole('main')).toBeVisible({ timeout: 30_000 })
}

test.describe('retired pages', () => {
	// @e2e openconnector-app-manifest::the-import-page-is-gone-and-stays-gone
	test('/import is not a route: the app shows the dashboard and the nav has no Import entry', async ({
		page,
	}) => {
		await openApp(page, '/import')
		const main = page.getByRole('main')
		await expect(
			main.getByRole('heading', { name: 'Dashboard', level: 2 }),
		).toBeVisible({ timeout: 30_000 })
		await expect(main.getByRole('heading', { name: /^Import/ })).toHaveCount(0)
		const nav = page.locator('[data-testid="cn-nav"]')
		await expect(nav).toBeVisible()
		await expect(nav.locator('[data-testid="cn-nav-entry-Import"]')).toHaveCount(
			0,
		)
	})

	// @e2e openconnector-app-manifest::settings-live-in-the-nextcloud-settings-section-not-a-page
	test('/settings leaves the SPA for the Nextcloud admin settings section and the nav has no Settings entry', async ({
		page,
	}) => {
		await page.goto(`${APP_BASE}/settings`, { waitUntil: 'domcontentloaded' })
		await expect(page).toHaveURL(/\/settings\/admin\/integriq$/, {
			timeout: 30_000,
		})
		await expect(
			page.getByRole('heading', { name: 'Integriq Settings', level: 1 }),
		).toBeVisible({ timeout: 30_000 })

		await openApp(page, '/')
		const nav = page.locator('[data-testid="cn-nav"]')
		await expect(nav).toBeVisible({ timeout: 30_000 })
		await expect(
			nav.locator('[data-testid="cn-nav-entry-Settings"]'),
		).toHaveCount(0)
	})
})
