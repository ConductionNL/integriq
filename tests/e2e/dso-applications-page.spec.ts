/*
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Spec coverage: openspec/specs/dso-omgevingsloket/spec.md
 * (Requirement: Received DSO applications are visible in the app).
 *
 * What a DSO handler does here: open the DSO applications page and see an
 * application whose mapping failed, with its status and error detail.
 *
 * The page is read-only and lists `dso_verzoek` records. The test seeds a
 * failed record through OpenRegister's objects API with its own request id and
 * removes it again, so the page under test is the production one.
 */

import type { APIRequestContext } from '@playwright/test'

import { expect, test } from '@playwright/test'
import {
	APP_BASE,
	assertNoAppErrors,
	trackErrors,
} from './spec-coverage/_helpers.ts'

// Nextcloud refuses a cookie-session API call without a request token (412,
// "CSRF check failed"); the OCS header is how an API client says it is one.
test.use({ extraHTTPHeaders: { 'OCS-APIRequest': 'true' } })

const OR_BASE = '/index.php/apps/openregister/api/objects/integriq'

/**
 * Seed one DSO verzoek.
 *
 * @param request The request fixture.
 * @param data The record fields.
 * @return The record's OpenRegister id.
 */
async function seedVerzoek(
	request: APIRequestContext,
	data: Record<string, unknown>,
): Promise<string> {
	const resp = await request.post(`${OR_BASE}/dso_verzoek`, {
		failOnStatusCode: false,
		data: { receivedAt: new Date().toISOString(), ...data },
	})
	expect(resp.status(), 'seeding a DSO verzoek must succeed').toBeLessThan(300)
	const body = await resp.json()

	return String(body.id ?? body.uuid)
}

test.describe('dso applications page', () => {
	// @e2e dso-omgevingsloket::a-failed-application-shows-with-its-error
	test('a failed application shows with its error', async ({
		page,
		request,
	}) => {
		const verzoekId = `e2e-failed-${Date.now()}`
		const errorDetail = `No case type for activity e2e-${Date.now()}`
		const id = await seedVerzoek(request, {
			verzoekId,
			status: 'failed',
			errorDetail,
			mappedTitle: 'E2E failed application',
			bronorganisatie: '00000001003214345000',
		})

		try {
			const sink = trackErrors(page)
			await page.goto(`${APP_BASE}/messages/dso`, {
				waitUntil: 'domcontentloaded',
			})

			const row = page.getByRole('row').filter({ hasText: verzoekId }).first()
			await expect(row, 'the application is listed').toBeVisible({
				timeout: 20_000,
			})
			// The status cell on its own: the error text must not be able to satisfy it.
			await expect(
				row.getByRole('cell').filter({ hasText: /^\s*failed\s*$/i }),
				'the status cell shows failed',
			).toHaveCount(1)
			await expect(row, 'the row shows the error detail').toContainText(
				errorDetail,
			)

			assertNoAppErrors(sink)
		} finally {
			await request.delete(`${OR_BASE}/dso_verzoek/${id}`, {
				failOnStatusCode: false,
			})
		}
	})
})
