/*!
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Spec coverage: openspec/specs/consumer-management/spec.md
 *
 * REQ-CON-UI-001 (Consumer Management UI) — real Playwright UI tests covering
 * the Consumers SPA section: list, modal.
 *
 * REQ-WBHK-UI-001 (Webhook Management UI) — real Playwright UI tests covering
 * the Webhooks SPA section: list, modal.
 *
 * REQ-CON-001 describes backend consumer auth enforcement that carries
 * @e2e exclude and is covered by PHPUnit/Newman.
 *
 * NOTE: /index.php/apps/integriq/* redirects to /apps/integriq/ (loses
 * the deep-link path). Always use the /apps/ prefix.
 *
 * Known bug #996: Table view renders all cells as "—". Assertions use
 * the main content area rather than relying on table cell content.
 */

import { expect, test } from '@playwright/test'
import { appDialog } from '../support/dialogs.ts'
// APP_BASE comes from _helpers.ts, the one place that knows both that the
// router is hash-mode and that the URL needs the `/index.php/` prefix (without
// it, PHP's built-in server on CI 404s the app directory and every assertion
// below runs against a 404 page). This file used to keep a private copy of
// that string that was missing the prefix.
import { APP_BASE } from './_helpers.ts'

const OR_BASE = '/index.php/apps/openregister/api/objects/integriq'

// ---------------------------------------------------------------------------
// REQ-CON-UI-001: Consumer Management UI
// ---------------------------------------------------------------------------

test.describe('REQ-CON-UI-001: Consumers list page mounts', () => {
	// @e2e consumer-management::consumers-list-page-mounts-and-shows-content
	test('Consumers index page renders inside main content area', async ({
		page,
	}) => {
		await page.goto(`${APP_BASE}/consumers`, { waitUntil: 'domcontentloaded' })
		const main = page.locator('main').first()
		await expect(main).toBeVisible({ timeout: 15_000 })
		// The Consumers index itself, not the dashboard the router falls back
		// to: its heading, its manifest columns and its own count line render.
		await expect(
			main.getByRole('heading', { name: 'Consumers', exact: true }),
		).toBeVisible({ timeout: 15_000 })
		for (const column of [
			'Name',
			'Authorization Type',
			'Allowed Domains',
			'Updated At',
		]) {
			await expect(
				main
					.getByRole('columnheader')
					.filter({ has: page.getByText(column, { exact: true }) })
					.first(),
				`column "${column}" must render`,
			).toBeVisible({ timeout: 15_000 })
		}
		await expect(main.getByRole('row').nth(1)).toBeVisible({ timeout: 15_000 })
		await expect(main.getByText(/Showing \d+ of \d+/)).toBeVisible()
	})
})

test.describe('REQ-CON-UI-001: Add Consumer modal', () => {
	// @e2e consumer-management::add-consumer-button-opens-the-creation-modal
	test('Add Item button on Consumers page opens modal/dialog', async ({
		page,
	}) => {
		await page.goto(`${APP_BASE}/consumers`, { waitUntil: 'domcontentloaded' })
		const addBtn = page.getByRole('button', { name: /Add (Item|Consumer)/i })
		await expect(
			addBtn,
			'Add Item button must be visible on Consumers page',
		).toBeVisible({ timeout: 20_000 })
		await addBtn.click()
		const dialog = appDialog(page)
		await expect(
			dialog,
			'Modal must open after clicking Add Item on Consumers',
		).toBeVisible({ timeout: 10_000 })
		// Dismiss without saving
		const cancelBtn = dialog
			.getByRole('button', { name: /Cancel|Close/i })
			.first()
		if (await cancelBtn.isVisible({ timeout: 2_000 }).catch(() => false)) {
			await cancelBtn.click()
		} else {
			await page.keyboard.press('Escape')
		}
	})
})

// ---------------------------------------------------------------------------
// REQ-WBHK-UI-001: Webhook Management UI
// ---------------------------------------------------------------------------

test.describe('REQ-WBHK-UI-001: Webhooks list page mounts', () => {
	// @e2e consumer-management::webhooks-list-page-mounts-and-shows-content
	test('Webhooks index page renders inside main content area', async ({
		page,
	}) => {
		await page.goto(`${APP_BASE}/webhooks`, { waitUntil: 'domcontentloaded' })
		const main = page.locator('main').first()
		await expect(main).toBeVisible({ timeout: 15_000 })
		// The Webhooks index itself: heading, its create action and either
		// the list's own empty state or its rows (a fresh stack has none).
		await expect(
			main.getByRole('heading', { name: 'Webhooks', exact: true }),
		).toBeVisible({ timeout: 15_000 })
		await expect(
			main.getByRole('button', { name: 'Add Webhook', exact: true }),
		).toBeVisible({ timeout: 15_000 })
		await expect(
			main.getByText('No items found').or(main.getByRole('row').nth(1)),
		).toBeVisible({ timeout: 15_000 })
	})
})

test.describe('REQ-WBHK-UI-001: Add Webhook modal', () => {
	// @e2e consumer-management::add-webhook-button-opens-the-creation-modal
	test('Add Item button on Webhooks page opens modal/dialog', async ({ page }) => {
		await page.goto(`${APP_BASE}/webhooks`, { waitUntil: 'domcontentloaded' })
		const addBtn = page.getByRole('button', {
			name: /Add (Item|Webhook|Consumer)/i,
		})
		await expect(
			addBtn,
			'Add Item button must be visible on Webhooks page',
		).toBeVisible({ timeout: 20_000 })
		await addBtn.click()
		const dialog = appDialog(page)
		await expect(
			dialog,
			'Modal must open after clicking Add Item on Webhooks',
		).toBeVisible({ timeout: 10_000 })
		// Dismiss without saving
		const cancelBtn = dialog
			.getByRole('button', { name: /Cancel|Close/i })
			.first()
		if (await cancelBtn.isVisible({ timeout: 2_000 }).catch(() => false)) {
			await cancelBtn.click()
		} else {
			await page.keyboard.press('Escape')
		}
	})
})

// ---------------------------------------------------------------------------
// API surface helpers (no @e2e spec tag — backend scenarios carry @e2e exclude)
// ---------------------------------------------------------------------------

test.describe('Consumers OR API — list', () => {
	test('OR returns consumer objects for the openconnector register', async ({
		request,
	}) => {
		const resp = await request.get(`${OR_BASE}/consumer?_limit=10`, {
			failOnStatusCode: false,
		})
		expect(resp.status()).toBe(200)
		const body = await resp.json()
		expect(body).toHaveProperty('results')
		expect(Array.isArray(body.results)).toBe(true)
	})
})
