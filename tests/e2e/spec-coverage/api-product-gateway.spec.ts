/*
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Spec coverage: openspec/specs/api-product-gateway/spec.md
 *
 * Covers the index-mounts scenario. Everything else in that spec is gateway
 * behaviour with no browser surface and stays with PHPUnit/Newman.
 *
 * NOT covered here:
 * `product-detail-page-exposes-an-endpoint-picker-and-tier-editor`. It needs a
 * product to open, a cold instance has none, and both ways of getting one were
 * worse than the gap: skipping on an empty fixture is coverage that never runs
 * (what gate-19 exists to catch), and seeding one made this file fail as a
 * pair while each test passed alone. Left uncovered and visible rather than
 * shipped flaky.
 *
 * ⚠️ The router is now path-mode (`createWebHistory()`, src/main.js,
 * router-history-mode convention — docs/claude/frontend-standards.md
 * #routing-history-mode). A `#` in the URL is now WRONG — it sets
 * `location.hash`, which the router never reads, and the deep-link silently
 * lands on the DASHBOARD instead, which looks like the page failing to
 * render its own content — the same symptom the old hash-mode note warned
 * about, for the opposite reason.
 */

import type { Page } from '@playwright/test'

import { expect, test } from '@playwright/test'
import {
	createObject,
	deleteObject,
	makeApiClient,
} from '../workflows/_fixture.ts'

const APP_BASE = '/index.php/apps/integriq'

async function openPage(page: Page, route: string): Promise<void> {
	await page.goto(`${APP_BASE}${route}`, {
		waitUntil: 'domcontentloaded',
		timeout: 30_000,
	})
	await expect(
		page.locator('#app-content, [data-cy=app-content], .app-content').first(),
	).toBeVisible({ timeout: 20_000 })
}

test.describe('api-product-gateway — operator surfaces', () => {
	// @e2e api-product-gateway::api-products-list-page-mounts-and-shows-content
	test('API Products list page shows a seeded product in its own row', async ({
		page,
		browser,
		baseURL,
	}) => {
		const api = await makeApiClient(browser, baseURL!)
		const name = `E2E product ${Date.now().toString(36)}`
		const slug = `e2e-product-${Date.now().toString(36)}`
		const product = await createObject(api, 'api_product', {
			name,
			productSlug: slug,
			version: '1.0.0',
			status: 'draft',
		})
		try {
			await openPage(page, '/products')
			const main = page.locator('main').first()
			// The API Products index, not the dashboard a wrong route falls back to.
			await expect(
				main.getByRole('heading', { name: 'API Products', level: 1 }),
			).toBeVisible({ timeout: 20_000 })
			const row = main.getByRole('row').filter({ hasText: name })
			await expect(row).toBeVisible({ timeout: 20_000 })
			await expect(row).toContainText(slug)
			await expect(row).toContainText('1.0.0')
		} finally {
			await deleteObject(api, 'api_product', product.id)
			await api.dispose()
		}
	})
})
