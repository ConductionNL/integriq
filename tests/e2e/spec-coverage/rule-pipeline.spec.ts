/*!
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Spec coverage: openspec/specs/rule-pipeline/spec.md
 *
 * REQ-RULE-UI-001 (Rule Management UI) — real Playwright UI tests covering
 * the Rules SPA section: list, modal, detail.
 *
 * REQ-RULE-001 through REQ-RULE-005 describe backend rule pipeline execution
 * that carry @e2e exclude and are covered by PHPUnit.
 *
 * NOTE: /index.php/apps/integriq/* redirects to /apps/integriq/ (loses
 * the deep-link path). Always use the /apps/ prefix.
 */

import { expect, test } from '@playwright/test'
// APP_BASE comes from _helpers.ts, the one place that knows both that the
// router is hash-mode and that the URL needs the `/index.php/` prefix (without
// it, PHP's built-in server on CI 404s the app directory and every assertion
// below runs against a 404 page). This file used to keep a private copy of
// that string that was missing the prefix.
import { APP_BASE } from './_helpers.ts'

// ---------------------------------------------------------------------------
// REQ-RULE-UI-001: Rule Management UI
// ---------------------------------------------------------------------------

const OR_RULES = '/index.php/apps/openregister/api/objects/integriq/rule'

test.describe('REQ-RULE-UI-001: Rule detail page of an existing rule', () => {
	const RUN = `e2e-rule-${Date.now().toString(36)}`
	let ruleId = ''

	test.use({ extraHTTPHeaders: { 'OCS-APIRequest': 'true' } })

	test.beforeAll(async ({ request }) => {
		const resp = await request.post(OR_RULES, {
			data: {
				name: `${RUN} rule`,
				description: 'Created by the rule detail e2e',
				action: 'GET',
				timing: 'before',
				type: 'error',
				configuration: { error: { code: 418, message: 'teapot' } },
				order: 7,
			},
			failOnStatusCode: false,
		})
		expect([200, 201]).toContain(resp.status())
		const body = await resp.json()
		ruleId = String(body.uuid ?? body.id ?? body['@self']?.id ?? '')
		expect(ruleId).not.toBe('')
	})

	test.afterAll(async ({ request }) => {
		if (ruleId) {
			await request.delete(`${OR_RULES}/${ruleId}`, {
				failOnStatusCode: false,
			})
		}
	})

	// @e2e rule-pipeline::rule-detail-page-renders-for-an-existing-rule
	test('Rule detail shows the stored rule name and order, not an error', async ({
		page,
	}) => {
		await page.goto(`${APP_BASE}/rules/${ruleId}`, {
			waitUntil: 'domcontentloaded',
		})
		await expect(page.getByLabel(/^Name/).first()).toHaveValue(`${RUN} rule`, {
			timeout: 30_000,
		})
		await expect(page.getByLabel(/^Order/).first()).toHaveValue('7')
		await expect(page.getByText(/not found|something went wrong/i)).toHaveCount(
			0,
		)
	})
})

test.describe('REQ-RULE-UI-001: Rule detail page', () => {
	// @e2e rule-pipeline::rule-detail-page-renders-for-an-existing-rule
	test('Rule detail URL renders app-content without crashing', async ({
		page,
		request,
	}) => {
		// An existing rule: take the first one the register holds.
		const resp = await request.get(
			'/index.php/apps/openregister/api/objects/integriq/rule?_limit=1',
		)
		expect(resp.status()).toBe(200)
		const rule = (await resp.json()).results?.[0]
		expect(rule, 'the seeded register must hold at least one rule').toBeTruthy()
		const id = rule.id ?? rule['@self']?.id
		expect(id).toBeTruthy()

		await page.goto(`${APP_BASE}/rules/${id}`, {
			waitUntil: 'domcontentloaded',
		})
		const main = page.locator('main').first()
		await expect(main).toBeVisible({ timeout: 15_000 })
		// The rule's own name is on screen (as a value or text), so the detail
		// page loaded THIS rule rather than an empty shell.
		await expect(
			main
				.getByText(rule.name, { exact: true })
				.or(main.locator(`input[value="${rule.name}"]`))
				.first(),
		).toBeVisible({ timeout: 20_000 })
	})
})

// ---------------------------------------------------------------------------
// HTTP-contract assertions for the rule OR list + endpoint dispatch surfaces
// are API-direct (no @e2e tag) and have been relocated to
// tests/e2e/api-direct/rule-pipeline.api.spec.ts (Newman-equivalent, excluded
// from the gate-19 UI run). gate-19: API-direct → Newman.
// ---------------------------------------------------------------------------
