/*!
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Spec coverage: openspec/specs/endpoint-runtime/spec.md
 *
 * REQ-EP-UI-001 (Endpoint Management UI) — real Playwright UI tests covering
 * the Endpoints SPA section: list, modal, detail, logs.
 *
 * REQ-EP-001 through REQ-EP-005 describe backend dispatch/cache/normalisation
 * internals that are covered by PHPUnit + Newman. Those scenarios carry
 * @e2e exclude in the spec. HTTP surface helpers are retained without @e2e tags.
 *
 * NOTE: /index.php/apps/integriq/* redirects to /apps/integriq/ (loses
 * the deep-link path). Always use the /apps/ prefix.
 */

import { expect, test } from '@playwright/test'
import { appDialog } from '../support/dialogs.ts'
// APP_BASE comes from _helpers.ts, the one place that knows both that the
// router is hash-mode and that the URL needs the `/index.php/` prefix (without
// it, PHP's built-in server on CI 404s the app directory and every assertion
// below runs against a 404 page). This file used to keep a private copy of
// that string that was missing the prefix.
import { APP_BASE } from './_helpers.ts'

// ---------------------------------------------------------------------------
// REQ-EP-UI-001: Endpoint Management UI
// ---------------------------------------------------------------------------

test.describe('REQ-EP-UI-001: Endpoints list page mounts', () => {
	// @e2e endpoint-runtime::endpoints-list-page-mounts-and-shows-navigation-item
	test('Endpoints index page renders inside app-content area', async ({
		page,
	}) => {
		await page.goto(`${APP_BASE}/endpoints`, { waitUntil: 'domcontentloaded' })
		const main = page.locator('main').first()
		await expect(main).toBeVisible({ timeout: 15_000 })
		// The navigation item is on screen, and the Endpoints index itself
		// (not a fallback page) shows its heading, manifest columns and rows.
		await expect(
			page
				.getByRole('navigation')
				.getByRole('link', { name: 'Endpoints', exact: true }),
		).toBeVisible({ timeout: 15_000 })
		await expect(
			main.getByRole('heading', { name: 'Endpoints', exact: true }),
		).toBeVisible({ timeout: 15_000 })
		for (const column of [
			'Name',
			'HTTP Method',
			'Endpoint Path',
			'Target Type',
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

test.describe('REQ-EP-UI-001: Add Endpoint modal', () => {
	// @e2e endpoint-runtime::add-endpoint-button-opens-the-creation-modal
	test('Add Endpoint button opens modal/dialog', async ({ page }) => {
		await page.goto(`${APP_BASE}/endpoints`, { waitUntil: 'domcontentloaded' })
		// Wait for Vue to mount the list view
		const addBtn = page.getByRole('button', { name: 'Add Endpoint' })
		await expect(addBtn, 'Add Endpoint button must be visible').toBeVisible({
			timeout: 20_000,
		})
		await addBtn.click()
		const dialog = appDialog(page)
		await expect(
			dialog,
			'Modal must open after clicking Add Endpoint',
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

test.describe('REQ-EP-UI-001: Endpoint detail page', () => {
	// @e2e endpoint-runtime::endpoint-detail-page-renders-for-an-existing-endpoint
	test('clicking an endpoint row opens its detail view', async ({
		page,
		request,
	}) => {
		const OR = '/index.php/apps/openregister/api/objects/integriq/endpoint'
		const name = `E2E detail endpoint ${Date.now().toString(36)}`
		const resp = await request.post(OR, {
			headers: { 'OCS-APIRequest': 'true' },
			failOnStatusCode: false,
			data: { name, endpoint: '/e2e/detail-probe', method: 'GET' },
		})
		expect(resp.status(), 'seeding the endpoint must succeed').toBeLessThan(300)
		const body = await resp.json()
		const id = String(body.id ?? body.uuid ?? body['@self']?.id)
		try {
			await page.goto(`${APP_BASE}/endpoints`, {
				waitUntil: 'domcontentloaded',
			})
			const main = page.locator('main').first()
			const row = main.getByRole('row').filter({ hasText: name })
			await expect(row).toBeVisible({ timeout: 20_000 })
			await row.click()
			// The detail view for THAT endpoint: its own route, its name and the
			// route-and-mapping panel the Endpoint detail manifest declares.
			await expect(page).toHaveURL(new RegExp(`/endpoints/${id}`), {
				timeout: 15_000,
			})
			await expect(main.getByText(name).first()).toBeVisible({
				timeout: 15_000,
			})
			await expect(
				main.getByText('Route & mapping', { exact: true }).first(),
			).toBeVisible({ timeout: 15_000 })
		} finally {
			await request.delete(`${OR}/${id}`, {
				headers: { 'OCS-APIRequest': 'true' },
				failOnStatusCode: false,
			})
		}
	})
})

test.describe('REQ-EP-UI-001: Endpoint logs sub-page', () => {
	// @e2e endpoint-runtime::endpoints-logs-sub-page-mounts
	test('Endpoint logs page mounts and shows main content area', async ({
		page,
	}) => {
		await page.goto(`${APP_BASE}/endpoints/logs`, {
			waitUntil: 'domcontentloaded',
		})
		const main = page.locator('main').first()
		await expect(main).toBeVisible({ timeout: 15_000 })
		// The logs page itself, not a fallback: its heading and filters render.
		await expect(
			main.getByRole('heading', { name: 'Endpoint Logs', exact: true }),
		).toBeVisible({ timeout: 15_000 })
		for (const filter of ['Status', 'Endpoint', 'Direction', 'Time']) {
			await expect(
				main.getByText(filter, { exact: true }).first(),
				`filter "${filter}" must render`,
			).toBeVisible()
		}
	})
})

// ---------------------------------------------------------------------------
// HTTP-contract assertions for the endpoint dispatch / OR list surfaces are
// API-direct (no @e2e tag) and have been relocated to
// tests/e2e/api-direct/endpoint-runtime.api.spec.ts (Newman-equivalent,
// excluded from the gate-19 UI run). gate-19: API-direct → Newman.
// ---------------------------------------------------------------------------
