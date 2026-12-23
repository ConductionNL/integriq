/*!
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Spec coverage: openspec/specs/synchronization-engine/spec.md
 *
 * REQ-UI-001 (Synchronization Management UI) — real Playwright UI tests
 * covering the Synchronizations SPA section: list, modal, contracts, logs.
 *
 * REQ-001 through REQ-005 describe backend sync engine internals (97 methods)
 * that carry @e2e exclude and are covered by PHPUnit/Newman.
 *
 * NOTE: /index.php/apps/integriq/* redirects to /apps/integriq/ (loses
 * the deep-link path). Always use the /apps/ prefix.
 *
 * Known issue #996: Table view renders all cells as "—". Assertions avoid
 * relying on table cell content.
 */

import { expect, test } from '@playwright/test'
// APP_BASE comes from _helpers.ts, the one place that knows both that the
// router is hash-mode and that the URL needs the `/index.php/` prefix (without
// it, PHP's built-in server on CI 404s the app directory and every assertion
// below runs against a 404 page). This file used to keep a private copy of
// that string that was missing the prefix.
import { APP_BASE } from './_helpers.ts'

// ---------------------------------------------------------------------------
// REQ-UI-001: Synchronization Management UI
// ---------------------------------------------------------------------------

test.describe('REQ-UI-001: Synchronization contracts sub-page', () => {
	// @e2e synchronization-engine::synchronization-contracts-sub-page-mounts
	test('Synchronization contracts page mounts and shows main content', async ({
		page,
	}) => {
		await page.goto(`${APP_BASE}/synchronizations/contracts`, {
			waitUntil: 'domcontentloaded',
		})
		const main = page.locator('main').first()
		await expect(main).toBeVisible({ timeout: 15_000 })
		// The Contracts index itself, not the dashboard fallback: heading,
		// view switch, the add action and the (empty or filled) list state.
		await expect(
			main.getByRole('heading', { name: 'Contracts', exact: true }),
		).toBeVisible({ timeout: 15_000 })
		await expect(main.getByText('Cards', { exact: true })).toBeVisible()
		await expect(main.getByText('Table', { exact: true })).toBeVisible()
		await expect(
			main.getByRole('button', { name: /Add SynchronizationContract/i }),
		).toBeVisible()
	})
})

test.describe('REQ-UI-001: Synchronization logs sub-page', () => {
	// @e2e synchronization-engine::synchronization-logs-sub-page-mounts
	test('Synchronization logs page mounts and shows main content', async ({
		page,
	}) => {
		await page.goto(`${APP_BASE}/synchronizations/logs`, {
			waitUntil: 'domcontentloaded',
		})
		const main = page.locator('main').first()
		await expect(main).toBeVisible({ timeout: 15_000 })
		// The logs page itself: heading plus the Synchronization and Test run filters.
		await expect(
			main.getByRole('heading', { name: 'Synchronization Logs', exact: true }),
		).toBeVisible({ timeout: 15_000 })
		for (const filter of ['Synchronization', 'Test run', 'Time']) {
			await expect(
				main.getByText(filter, { exact: true }).first(),
				`filter "${filter}" must render`,
			).toBeVisible()
		}
	})
})

// ---------------------------------------------------------------------------
// HTTP-contract assertions for the synchronization OR list + run surfaces are
// API-direct (no @e2e tag) and have been relocated to
// tests/e2e/api-direct/synchronization-engine.api.spec.ts (Newman-equivalent,
// excluded from the gate-19 UI run). gate-19: API-direct → Newman.
// ---------------------------------------------------------------------------
