/*!
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Spec coverage: openspec/specs/openconnector-frontend-vue-rewrite/spec.md
 * (the Sources page lists the source objects through CnIndexPage).
 *
 * The page is the manifest's `Sources` index page over the `source` schema of
 * the `integriq` register. A source seeded through OpenRegister's object API
 * must show up as a row with its name, location and version.
 */

import { expect, test } from '@playwright/test'

const OBJECTS = '/index.php/apps/openregister/api/objects/integriq'

// A cookie-session API call without this header fails Nextcloud's CSRF check (412).
test.use({ extraHTTPHeaders: { 'OCS-APIRequest': 'true' } })

test.describe('sources list', () => {
	let sourceId = ''

	test.afterEach(async ({ request }) => {
		if (sourceId !== '') {
			await request.delete(`${OBJECTS}/source/${sourceId}`, {
				failOnStatusCode: false,
			})
			sourceId = ''
		}
	})

	// @e2e openconnector-frontend-vue-rewrite::sources-page-lists-the-source-objects-through-cnindexpage
	test('a seeded source is listed with its name, version and location', async ({
		page,
		request,
	}) => {
		const name = `E2E listed source ${Date.now()}`
		const resp = await request.post(`${OBJECTS}/source`, {
			data: {
				name,
				version: '7.3.1',
				location: 'https://listed.example.org/api',
				type: 'api',
			},
			failOnStatusCode: false,
		})
		expect(resp.status(), 'seeding a source must succeed').toBeLessThan(300)
		const body = await resp.json()
		sourceId = String(body.id ?? body.uuid ?? body['@self']?.id)

		await page.goto('/index.php/apps/integriq/sources')
		await page
			.getByRole('columnheader', { name: /Name/ })
			.getByRole('button')
			.last()
			.click()
		await page.getByLabel('Contains').fill(name)
		await page.getByRole('button', { name: 'Apply' }).click()

		const row = page.getByRole('row').filter({ hasText: name })
		await expect(row).toHaveCount(1)
		await expect(row).toContainText('7.3.1')
		await expect(row).toContainText('https://listed.example.org/api')
	})
})
