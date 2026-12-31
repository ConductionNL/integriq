/*!
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Spec coverage: openspec/specs/mapping-and-search/spec.md
 *
 * REQ-UI-001 (Mapping Management UI) — real Playwright UI tests covering
 * the Mappings SPA section: list, modal, detail.
 *
 * REQ-001 through REQ-005 describe backend mapping engine internals
 * (Twig/dot engine, cast directives, OR object shim, search helper) that
 * carry @e2e exclude and are covered by PHPUnit.
 *
 * NOTE: /index.php/apps/integriq/* redirects to /apps/integriq/ (loses
 * the deep-link path). Always use the /apps/ prefix.
 *
 * Known bug #996: Table view renders all cells as "—". Detail-page assertions
 * navigate directly to a detail URL rather than clicking a table row.
 */

import { expect, test } from '@playwright/test'
import { resolveAppRoot } from '../support/appRoot.ts'
import { createObject, deleteObject, makeApiClient } from '../workflows/_fixture.ts'

const OR_BASE = '/index.php/apps/openregister/api/objects/integriq'
const API_BASE = '/index.php/apps/integriq/api'

// ---------------------------------------------------------------------------
// REQ-UI-001: Mapping Management UI
// ---------------------------------------------------------------------------

test.describe('REQ-UI-001: Mapping detail page', () => {
	// @e2e mapping-and-search::mapping-detail-page-renders-for-an-existing-mapping
	test('an existing mapping opens with its own name and its rules', async ({
		page,
		browser,
		baseURL,
	}) => {
		const api = await makeApiClient(browser, baseURL!)
		const name = `E2E mapping detail ${Date.now().toString(36)}`
		const mapping = await createObject(api, 'mapping', {
			name,
			passThrough: false,
			mapping: { fullName: '{{ name }}' },
			cast: {},
			unset: [],
		})
		try {
			const root = await resolveAppRoot(page)
			await page.goto(`${root}/mappings/${mapping.id}`, {
				waitUntil: 'domcontentloaded',
			})
			const main = page.getByRole('main')
			// The page for THAT mapping: its name and the stored rule, not a shell.
			await expect(main.getByText(name).first()).toBeVisible({
				timeout: 30_000,
			})
			await expect(
				main.getByRole('heading', { name: 'Transformation rules' }),
			).toBeVisible({ timeout: 30_000 })
			await expect(
				main.locator('td.cn-rules-editor__cell-key', {
					hasText: 'fullName',
				}),
			).toBeVisible()
		} finally {
			await deleteObject(api, 'mapping', mapping.id)
			await api.dispose()
		}
	})
})

// ---------------------------------------------------------------------------
// API surface helpers (no @e2e spec tag — backend scenarios carry @e2e exclude)
// ---------------------------------------------------------------------------

test.describe('Mappings OR API — list', () => {
	test('GET mappings list from OR returns mapping objects', async ({
		request,
	}) => {
		const resp = await request.get(`${OR_BASE}/mapping?_limit=20`, {
			failOnStatusCode: false,
		})
		expect(resp.status()).toBe(200)
		const body = await resp.json()
		expect(body).toHaveProperty('results')
		expect(Array.isArray(body.results)).toBe(true)
	})
})

test.describe('Mapping test endpoint — HTTP surface', () => {
	test('POST /api/mappings/test is routable (not 404)', async ({ request }) => {
		const resp = await request.post(`${API_BASE}/mappings/test`, {
			data: { mappingId: 'nonexistent', input: { test: true } },
			failOnStatusCode: false,
		})
		// 400/422 = invalid input, 500 = OR unavailable; all non-crash responses. 404 = route missing.
		expect(resp.status()).not.toBe(404)
	})
})
