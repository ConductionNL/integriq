/*!
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Spec coverage: openspec/specs/source-management/spec.md
 *
 * REQ-SRC-UI-001 (Source Management UI) — real Playwright UI tests covering
 * the Sources SPA section: list, modal, logs.
 *
 * REQ-SRC-001 and REQ-SRC-002 describe backend call/test internals that carry
 * @e2e exclude and are covered by PHPUnit/Newman.
 *
 * NOTE: /index.php/apps/integriq/* redirects to /apps/integriq/ (loses
 * the deep-link path). Always use the /apps/ prefix.
 *
 * Known bug #996: Table view renders all cells as "—". Assertions use
 * the main content area rather than relying on table cell content.
 * Use Cards view where the Add Item button is always visible.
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
// REQ-SRC-UI-001: Source Management UI
// ---------------------------------------------------------------------------

test.describe('REQ-SRC-UI-001: Sources list page mounts', () => {
	// @e2e source-management::sources-list-page-mounts-and-shows-content
	test('Sources index page renders inside main content area', async ({ page }) => {
		await page.goto(`${APP_BASE}/sources`, { waitUntil: 'domcontentloaded' })
		const main = page.locator('main').first()
		await expect(main).toBeVisible({ timeout: 15_000 })
		// The page is the Sources index, not the dashboard the router falls
		// back to: its heading and the manifest's column headers are on screen.
		await expect(
			main.getByRole('heading', { name: 'Sources', exact: true }),
		).toBeVisible({ timeout: 15_000 })
		for (const column of [
			'Name',
			'Version',
			'Location',
			'Documentation URL',
			'Last Call',
			'Circuit Breaker State',
		]) {
			await expect(
				main
					.getByRole('columnheader')
					.filter({ has: page.getByText(column, { exact: true }) })
					.first(),
				`column "${column}" must render`,
			).toBeVisible({ timeout: 15_000 })
		}
		// Content is visible: at least one source row, and the page's own count line.
		await expect(main.getByRole('row').nth(1)).toBeVisible({ timeout: 15_000 })
		await expect(main.getByText(/Showing \d+ of \d+/)).toBeVisible()
	})
})

test.describe('openconnector-frontend-vue-rewrite: Sources page lists the source objects', () => {
	// @e2e openconnector-frontend-vue-rewrite::sources-page-lists-the-source-objects-through-cnindexpage
	test('the Sources table shows the source objects the objects API returns', async ({
		page,
	}) => {
		// The list is fetched by CnIndexPage from OpenRegister's objects API
		// (the old /api/sources route is gone), so wait for that response.
		const listed = page.waitForResponse(
			(r) =>
				/\/apps\/openregister\/api\/v1\/objects\/integriq\/source\?/.test(
					r.url(),
				) && r.request().method() === 'GET',
			{ timeout: 30_000 },
		)
		await page.goto(`${APP_BASE}/sources`, { waitUntil: 'domcontentloaded' })
		const response = await listed
		expect(response.status()).toBe(200)
		const body = await response.json()
		const names: string[] = (body.results ?? []).map(
			(o: { name: string }) => o.name,
		)
		expect(
			names.length,
			'the instance must hold source objects',
		).toBeGreaterThan(0)

		const main = page.locator('main').first()
		await expect(
			main.getByRole('heading', { name: 'Sources', exact: true }),
		).toBeVisible({ timeout: 15_000 })
		// One table row per returned object (plus the header row), each named
		// after the object it was rendered from.
		await expect(main.getByRole('row')).toHaveCount(names.length + 1, {
			timeout: 15_000,
		})
		for (const name of names.slice(0, 5)) {
			await expect(
				main.getByRole('row').filter({ hasText: name }).first(),
				`source "${name}" must be listed`,
			).toBeVisible()
		}
		// The page's own count line agrees with the API's total.
		await expect(
			main.getByText(new RegExp(`Showing ${names.length} of ${body.total}`)),
		).toBeVisible()
	})
})

test.describe('REQ-SRC-UI-001: Add Source modal', () => {
	// @e2e source-management::add-source-button-opens-the-creation-modal
	test('Add Item button on Sources page opens modal/dialog', async ({ page }) => {
		await page.goto(`${APP_BASE}/sources`, { waitUntil: 'domcontentloaded' })
		const addBtn = page.getByRole('button', { name: /Add (Item|Source)/i })
		await expect(
			addBtn,
			'Add Item button must be visible on Sources page',
		).toBeVisible({ timeout: 20_000 })
		await addBtn.click()
		const dialog = appDialog(page)
		await expect(
			dialog,
			'Modal must open after clicking Add Item on Sources',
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

test.describe('REQ-SRC-UI-001: Source logs sub-page', () => {
	// @e2e source-management::source-logs-sub-page-mounts
	test('Source logs page mounts and shows main content area', async ({ page }) => {
		await page.goto(`${APP_BASE}/sources/logs`, {
			waitUntil: 'domcontentloaded',
		})
		const main = page.locator('main').first()
		await expect(main).toBeVisible({ timeout: 15_000 })
		// The logs page itself, not a fallback: its heading, its two actions
		// and its filter controls render.
		await expect(
			main.getByRole('heading', { name: 'Source logs', exact: true }),
		).toBeVisible({ timeout: 15_000 })
		await expect(
			main.getByRole('button', { name: /Replay failed calls/i }),
		).toBeVisible()
		await expect(
			main.getByRole('button', { name: /Fire a call by hand/i }),
		).toBeVisible()
		for (const filter of ['Status', 'Source', 'Direction']) {
			await expect(
				main.getByText(filter, { exact: true }).first(),
				`filter "${filter}" must render`,
			).toBeVisible()
		}
	})
})

// ---------------------------------------------------------------------------
// API surface helpers (no @e2e spec tag — backend scenarios carry @e2e exclude)
// ---------------------------------------------------------------------------

test.describe('Sources OR API — list', () => {
	test('OR returns source objects for the openconnector register', async ({
		request,
	}) => {
		const resp = await request.get(`${OR_BASE}/source?_limit=10`, {
			failOnStatusCode: false,
		})
		expect(resp.status()).toBe(200)
		const body = await resp.json()
		expect(body).toHaveProperty('results')
		expect(Array.isArray(body.results)).toBe(true)
	})
})
