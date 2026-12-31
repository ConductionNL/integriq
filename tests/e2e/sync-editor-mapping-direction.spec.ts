/*!
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Synchronization detail page, mapping card: the editor offers exactly one
 * mapping direction (source to target) plus the hash mapping, and no
 * target-to-source mapping
 * (openspec/specs/synchronization-engine/spec.md, "the editor offers one
 * mapping direction").
 *
 * The synchronization is seeded through the OpenRegister object API and
 * removed afterwards; nothing depends on demo data.
 */

import type { ApiClient } from './workflows/_fixture.ts'

import { expect, test } from '@playwright/test'
import { resolveAppRoot } from './support/appRoot.ts'
import { createObject, deleteObject, makeApiClient } from './workflows/_fixture.ts'

const runId = `mapdir-${Date.now().toString(36)}-${Math.random().toString(36).slice(2, 6)}`

test.describe('Synchronization editor: mapping direction', () => {
	let api: ApiClient
	let syncId = ''

	test.beforeAll(async ({ browser, baseURL }) => {
		api = await makeApiClient(browser, baseURL!)
		const obj = await createObject(api, 'synchronization', {
			name: `${runId} one direction`,
			sourceType: 'api',
			sourceConfig: {
				endpoint: '/people',
				idPosition: 'id',
				resultsPosition: 'results',
			},
			targetType: 'register/schema',
			targetConfig: {},
			conditions: [],
		})
		syncId = obj.id
	})

	test.afterAll(async () => {
		if (syncId) {
			await deleteObject(api, 'synchronization', syncId)
		}
		await api?.dispose()
	})

	// @e2e synchronization-engine::the-editor-offers-one-mapping-direction
	test('the mapping card offers source to target and hash, and no target to source', async ({
		page,
	}) => {
		const root = await resolveAppRoot(page)
		await page.goto(`${root}/synchronizations/${syncId}`, {
			waitUntil: 'domcontentloaded',
		})
		const main = page.getByRole('main')
		await expect(
			main.getByRole('heading', { name: 'Mapping', exact: true }),
		).toBeVisible({ timeout: 30_000 })

		const card = main.locator('.sync-detail__mapping')
		await expect(
			card.getByRole('combobox', { name: 'Source → Target mapping' }),
		).toBeVisible()
		await expect(
			card.getByRole('combobox', { name: 'Hash mapping' }),
		).toBeVisible()

		// Exactly those two pickers, and nothing that names the reverse direction.
		await expect(card.getByRole('combobox')).toHaveCount(2)
		await expect(card.getByText(/target\s*(→|->|to)\s*source/i)).toHaveCount(0)
		await expect(
			main.getByRole('combobox', { name: /Target\s*→\s*Source/i }),
		).toHaveCount(0)
	})
})
