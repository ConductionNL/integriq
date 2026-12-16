import type { APIRequestContext } from '@playwright/test'

/*
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Consumer detail lists its API Product subscriptions
 * (openspec/specs/consumer-management/spec.md, REQ-CON-SUB-001).
 */
import { expect, test } from '@playwright/test'
import { APP_BASE } from './spec-coverage/_helpers.ts'

const OR_BASE = '/index.php/apps/openregister/api/objects/integriq'
const OCS = { 'OCS-APIRequest': 'true' }
const RUN = Date.now().toString(36)

async function create(
	request: APIRequestContext,
	schema: string,
	data: Record<string, unknown>,
): Promise<string> {
	const resp = await request.post(`${OR_BASE}/${schema}`, {
		headers: OCS,
		failOnStatusCode: false,
		data,
	})
	expect(resp.status(), `seeding ${schema} must succeed`).toBeLessThan(300)
	const body = await resp.json()
	return String(body.id ?? body.uuid ?? body['@self']?.id)
}

test.describe('consumer detail: API Product subscriptions', () => {
	const created: Array<[string, string]> = []

	test.afterEach(async ({ request }) => {
		for (const [schema, id] of created.splice(0).reverse()) {
			await request.delete(`${OR_BASE}/${schema}/${id}`, {
				headers: OCS,
				failOnStatusCode: false,
			})
		}
	})

	// @e2e consumer-management::an-operator-sees-a-consumers-active-and-pending-subscriptions
	test('active and pending subscriptions are listed with product, tier and status', async ({
		page,
		request,
	}) => {
		const consumer = await create(request, 'consumer', {
			name: `E2E subs consumer ${RUN}`,
			authorizationType: 'none',
			userId: 'admin',
		})
		created.push(['consumer', consumer])
		const woo = await create(request, 'api_product', {
			name: `E2E WOO ${RUN}`,
			productSlug: `e2e-woo-${RUN}`,
		})
		created.push(['api_product', woo])
		const kvk = await create(request, 'api_product', {
			name: `E2E KVK ${RUN}`,
			productSlug: `e2e-kvk-${RUN}`,
		})
		created.push(['api_product', kvk])
		created.push([
			'api_product_subscription',
			await create(request, 'api_product_subscription', {
				product: woo,
				consumer,
				tier: 'free',
				status: 'active',
			}),
		])
		created.push([
			'api_product_subscription',
			await create(request, 'api_product_subscription', {
				product: kvk,
				consumer,
				tier: 'gold',
				status: 'pending_approval',
			}),
		])

		await page.goto(`${APP_BASE}/consumers/${consumer}`, {
			waitUntil: 'domcontentloaded',
		})
		const table = page
			.getByRole('region', { name: 'API Product subscriptions' })
			.getByRole('table')
		const freeRow = table.getByRole('row').filter({ hasText: 'free' })
		const goldRow = table.getByRole('row').filter({ hasText: 'gold' })
		await expect(freeRow).toBeVisible({ timeout: 20_000 })
		await expect(freeRow).toContainText('active')
		await expect(goldRow).toBeVisible()
		await expect(goldRow).toContainText('pending_approval')
		await expect(table.getByRole('row')).toHaveCount(3) // header + the two subscriptions

		// KNOWN GAP: the spec asks for the product NAME; the list renders the
		// product's id (truncated). Flip this to a plain assertion when fixed.
		test.fail(
			true,
			'REQ-CON-SUB-001: Product column shows a truncated id, not the product name',
		)
		await expect(freeRow).toContainText(`E2E WOO ${RUN}`)
		await expect(goldRow).toContainText(`E2E KVK ${RUN}`)
	})

	// @e2e consumer-management::a-consumer-with-no-subscriptions-shows-an-empty-state
	test('a consumer without subscriptions shows the empty state', async ({
		page,
		request,
	}) => {
		const consumer = await create(request, 'consumer', {
			name: `E2E no subs consumer ${RUN}`,
			authorizationType: 'none',
			userId: 'admin',
		})
		created.push(['consumer', consumer])
		await page.goto(`${APP_BASE}/consumers/${consumer}`, {
			waitUntil: 'domcontentloaded',
		})
		await expect(
			page.getByText('This consumer has no API Product subscriptions yet.'),
		).toBeVisible({ timeout: 20_000 })
	})
})
