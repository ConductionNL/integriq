/*!
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Spec coverage: openspec/specs/job-management/spec.md
 *
 * REQ-JOB-UI-001 (Job Management UI) — real Playwright UI tests covering
 * the Jobs SPA section: list, modal, logs.
 *
 * REQ-JOB-001 and REQ-JOB-002 describe backend job-execution and dry-run
 * internals that carry @e2e exclude and are covered by PHPUnit/Newman.
 *
 * NOTE: /index.php/apps/integriq/* redirects to /apps/integriq/ (loses
 * the deep-link path). Always use the /apps/ prefix.
 *
 * Known bug #996: Table view renders all cells as "—". Assertions use
 * the main content area rather than relying on table cell content.
 */

import { expect, test } from '@playwright/test'
// APP_BASE comes from _helpers.ts, the one place that knows both that the
// router is hash-mode and that the URL needs the `/index.php/` prefix (without
// it, PHP's built-in server on CI 404s the app directory and every assertion
// below runs against a 404 page). This file used to keep a private copy of
// that string that was missing the prefix.
import { APP_BASE } from './_helpers.ts'

const OR_BASE = '/index.php/apps/openregister/api/objects/integriq'

// ---------------------------------------------------------------------------
// REQ-JOB-UI-001: Job Management UI
// ---------------------------------------------------------------------------

test.describe('REQ-JOB-UI-001: Job logs sub-page', () => {
	// @e2e job-management::job-logs-sub-page-mounts
	test('Job logs page mounts and shows main content area', async ({ page }) => {
		await page.goto(`${APP_BASE}/jobs/logs`, { waitUntil: 'domcontentloaded' })
		const main = page.locator('main').first()
		await expect(main).toBeVisible({ timeout: 15_000 })
		// The logs page itself, not a fallback: its heading and filters render.
		await expect(
			main.getByRole('heading', { name: 'Job Logs', exact: true }),
		).toBeVisible({ timeout: 15_000 })
		for (const filter of ['Level', 'Job', 'Time']) {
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

test.describe('Jobs OR API — list', () => {
	test('OR returns job objects for the openconnector register', async ({
		request,
	}) => {
		const resp = await request.get(`${OR_BASE}/job?_limit=10`, {
			failOnStatusCode: false,
		})
		expect(resp.status()).toBe(200)
		const body = await resp.json()
		expect(body).toHaveProperty('results')
		expect(Array.isArray(body.results)).toBe(true)
	})
})
