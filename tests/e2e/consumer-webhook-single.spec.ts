/*!
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * An instance holds one consumer per signed webhook
 * (openspec/specs/consumer-management/spec.md, REQ-CM-020).
 */

import { expect, test } from '@playwright/test'

const OR_BASE = '/index.php/apps/openregister/api/objects/integriq'
const WEBHOOK_URL = '/index.php/apps/integriq/api/admin/webhook-connections'
const OCS = { 'OCS-APIRequest': 'true' }
const RUN = Date.now().toString(36)

test.describe('consumer management: one consumer per webhook', () => {
	// @e2e consumer-management::one-consumer-per-webhook
	test('a second peppol-webhook consumer is refused with a clear error', async ({
		request,
	}) => {
		// The admin connection save creates the webhook's one consumer when missing.
		const first = await request.put(`${WEBHOOK_URL}/peppol-webhook`, {
			headers: OCS,
			data: { userId: '' },
		})
		expect(first.status(), 'the webhook has its consumer').toBeLessThan(300)

		const count = async () => {
			const list = await request.get(
				`${OR_BASE}/consumer?authorizationType=peppol-webhook&_limit=50`,
				{ headers: OCS },
			)
			expect(list.status()).toBe(200)
			return ((await list.json()).results ?? []).length
		}
		const before = await count()
		expect(before).toBe(1)

		const second = await request.post(`${OR_BASE}/consumer`, {
			headers: OCS,
			failOnStatusCode: false,
			data: {
				name: `E2E second peppol ${RUN}`,
				authorizationType: 'peppol-webhook',
				userId: 'admin',
			},
		})
		if (second.status() < 300) {
			// The refusal is missing: remove what was created so the instance stays clean.
			const made = await second.json()
			await request.delete(`${OR_BASE}/consumer/${made.id ?? made.uuid}`, {
				headers: OCS,
				failOnStatusCode: false,
			})
		}
		expect(second.status(), 'the second consumer is refused').toBe(409)
		const body = await second.json()
		expect(JSON.stringify(body)).toContain(
			'Only one Peppol connection is allowed',
		)
		expect(await count(), 'nothing was created').toBe(before)
	})
})
