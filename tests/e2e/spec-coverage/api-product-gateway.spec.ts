/*!
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Spec coverage: openspec/specs/api-product-gateway/spec.md
 *
 * Covers the index-mounts scenario. Everything else in that spec is gateway
 * behaviour with no browser surface and stays with PHPUnit/Newman.
 *
 * `product-detail-page-exposes-an-endpoint-picker-and-tier-editor` seeds its
 * own endpoint and product inside the one test, drives the page, and removes
 * both in `finally`, so it depends on no data already on the instance and
 * shares none with the list test above.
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
	find,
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

	// @e2e api-product-gateway::product-detail-page-exposes-an-endpoint-picker-and-tier-editor
	test('the detail page adds and removes an endpoint and a tier, and each change is stored', async ({
		page,
		browser,
		baseURL,
	}) => {
		const api = await makeApiClient(browser, baseURL!)
		const run = Date.now().toString(36)
		const endpointName = `E2E picker endpoint ${run}`
		const endpoint = await createObject(api, 'endpoint', {
			name: endpointName,
			endpoint: `e2e/picker/${run}`,
			method: 'GET',
		})
		const product = await createObject(api, 'api_product', {
			name: `E2E product detail ${run}`,
			productSlug: `e2e-product-detail-${run}`,
			version: '1.0.0',
			status: 'draft',
		})
		try {
			await openPage(page, `/products/${product.id}`)
			const main = page.locator('main').first()
			await expect(
				main.getByRole('heading', { name: `E2E product detail ${run}` }),
			).toBeVisible({ timeout: 20_000 })
			await expect(main.getByText('No endpoints attached yet.')).toBeVisible()

			// Endpoint picker: pick the endpoint, add it, see it listed and stored.
			const picker = main.getByRole('combobox', { name: 'Add endpoints' })
			await picker.click()
			await picker.fill(endpointName)
			// The picker splits a matched label into highlighted spans, so match on text.
			await page
				.getByRole('option')
				.filter({ hasText: endpointName })
				.first()
				.click()
			await page.keyboard.press('Escape')
			// The Related group has an Add of its own; use the endpoints section's.
			await page
				.getByTestId('cn-body-section-component-apd-endpoints')
				.getByRole('button', { name: 'Add', exact: true })
				.click()
			const attached = main.locator('li').filter({ hasText: endpointName })
			await expect(attached).toBeVisible({ timeout: 15_000 })
			await expect
				.poll(
					async () =>
						(await find(api, 'api_product', product.id)).endpoints,
				)
				.toContain(endpoint.id)

			// Tier editor: add a named tier with its limit, see it in the table and stored.
			await main.getByLabel('Tier name').fill('gold')
			await main.getByLabel('Requests / window').fill('500')
			await main.getByLabel('Window (seconds)').fill('60')
			await main.getByRole('button', { name: 'Add tier' }).click()
			const tierRow = main.getByRole('row').filter({ hasText: 'gold' })
			await expect(tierRow).toBeVisible({ timeout: 15_000 })
			await expect(tierRow).toContainText('500')
			await expect
				.poll(
					async () =>
						(await find(api, 'api_product', product.id)).tiers?.gold
							?.rateLimit,
				)
				.toMatchObject({ requestsPerWindow: 500, windowSeconds: 60 })

			// Removal goes the same way: gone from the page and from the stored product.
			await tierRow.getByRole('button', { name: 'Remove tier' }).click()
			await expect(tierRow).toHaveCount(0, { timeout: 15_000 })
			await attached.getByRole('button', { name: 'Remove endpoint' }).click()
			await expect(attached).toHaveCount(0, { timeout: 15_000 })
			await expect
				.poll(
					async () =>
						(await find(api, 'api_product', product.id)).endpoints ?? [],
				)
				.not.toContain(endpoint.id)
		} finally {
			await deleteObject(api, 'api_product', product.id)
			await deleteObject(api, 'endpoint', endpoint.id)
			await api.dispose()
		}
	})
})
