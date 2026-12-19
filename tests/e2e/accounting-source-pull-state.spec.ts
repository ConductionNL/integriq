/*
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Spec coverage: openspec/changes/accounting-source-eboekhouden/specs/accounting-source/spec.md
 * (REQ-ACS-007, task 3.3: the accounting source on the source page, board
 * integriq/IqAccountingSource).
 *
 * A mock-mode accounting source: the source is seeded disabled, with the pull
 * state AccountingSourcePullLog would have written after two pulls by shillinq,
 * so nothing calls the vendor. A second, ordinary source shows that the parts
 * are gated on the source's auth.
 *
 * Base URL comes from the environment (tests/e2e/playwright.config.ts).
 */

import type { APIRequestContext } from '@playwright/test'

import { expect, test } from '@playwright/test'
import { gotoAppRoute } from './support/appRoot.ts'

const OR_BASE = '/index.php/apps/openregister/api/objects/integriq'
const HEADERS = { 'OCS-APIRequest': 'true' }

/**
 * Create one object through OpenRegister's object API.
 *
 * @param request The Playwright request context.
 * @param schema The integriq schema slug.
 * @param data The object.
 * @return The object's id.
 */
async function create(
	request: APIRequestContext,
	schema: string,
	data: Record<string, unknown>,
): Promise<string> {
	const resp = await request.post(`${OR_BASE}/${schema}`, {
		failOnStatusCode: false,
		headers: HEADERS,
		data,
	})
	expect(resp.status(), await resp.text()).toBeLessThan(300)
	const body = (await resp.json()) as Record<string, unknown>

	return String(body.id ?? (body['@self'] as Record<string, string>)?.id)
}

test.describe.serial('accounting source on the source page', () => {
	const stamp = Date.now()
	let accountingId = ''
	let plainId = ''

	test.beforeAll(async ({ request }) => {
		accountingId = await create(request, 'source', {
			name: `E2E accounting source ${stamp}`,
			description: 'Seeded by tests/e2e/accounting-source-pull-state.spec.ts',
			type: 'api',
			isEnabled: false,
			auth: 'eboekhouden-session',
			location: `https://accounting-${stamp}.e2e.invalid/v1`,
			configuration: {
				authentication: { credentialId: `e2e-credential-${stamp}` },
				pullState: {
					cursor: 120,
					lastPullAt: '2026-12-19T18:00:00+00:00',
					history: [
						{
							at: '2026-12-19T18:00:00+00:00',
							app: 'shillinq',
							cursor: 100,
							nextCursor: 120,
							mutations: 20,
							findings: 1,
							outcome: 'ok',
						},
						{
							at: '2026-12-19T17:00:00+00:00',
							app: 'shillinq',
							cursor: 100,
							outcome: 'refused',
							code: 'source-disabled',
						},
					],
				},
			},
		})
		plainId = await create(request, 'source', {
			name: `E2E plain source ${stamp}`,
			description: 'Seeded by tests/e2e/accounting-source-pull-state.spec.ts',
			type: 'api',
			isEnabled: false,
			auth: 'none',
			location: `https://plain-${stamp}.e2e.invalid/api`,
		})
	})

	test.afterAll(async ({ request }) => {
		for (const id of [accountingId, plainId]) {
			await request.delete(`${OR_BASE}/source/${id}`, {
				failOnStatusCode: false,
				headers: HEADERS,
			})
		}
	})

	test('an administrator reads the cursor and the latest pulls', async ({
		page,
	}) => {
		// @e2e accounting-source-eboekhouden/accounting-source::an-administrator-reads-the-latest-pulls
		await gotoAppRoute(page, `/sources/${accountingId}`)
		await expect(
			page.getByText(`E2E accounting source ${stamp}`).first(),
		).toBeVisible({ timeout: 30_000 })

		// The dashboard widgets render as groups named after their manifest id.
		const state = page.getByRole('group', {
			name: 'src-accounting-pull',
			exact: true,
		})
		await expect(state).toBeVisible({ timeout: 30_000 })
		await state.scrollIntoViewIfNeeded()
		await expect(state).toContainText(/Cursor \(last mutation taken\)\s*120/)
		await expect(state).toContainText('Last pull')
		await expect(state).not.toContainText(`e2e-credential-${stamp}`)

		const pulls = page.getByRole('group', {
			name: 'src-accounting-pulls',
			exact: true,
		})
		await pulls.scrollIntoViewIfNeeded()
		await expect(pulls).toBeVisible()
		const rows = pulls.getByTestId('cn-record-list-item')
		await expect(rows).toHaveCount(2)
		await expect(rows.nth(0)).toContainText('ok')
		await expect(rows.nth(0)).toContainText('20')
		await expect(rows.nth(1)).toContainText('refused')
		await expect(rows.nth(1)).toContainText('source-disabled')
		await expect(
			pulls.getByRole('link', {
				name: 'Re-pull or reconcile a period in Shillinq',
			}),
		).toHaveAttribute(
			'href',
			/\/apps\/shillinq\/import\/accounting-source-reconciliation$/,
		)
	})

	test('another source shows no pull state', async ({ page }) => {
		// @e2e accounting-source-eboekhouden/accounting-source::another-source-shows-no-pull-state
		await gotoAppRoute(page, `/sources/${plainId}`)
		await expect(
			page.getByText(`E2E plain source ${stamp}`).first(),
		).toBeVisible({ timeout: 30_000 })
		await expect(page.getByRole('group', { name: 'src-data' })).toBeVisible({
			timeout: 30_000,
		})
		await expect(
			page.getByRole('group', { name: 'src-accounting-pull', exact: true }),
		).toHaveCount(0)
		await expect(
			page.getByRole('group', { name: 'src-accounting-pulls', exact: true }),
		).toHaveCount(0)
	})
})
