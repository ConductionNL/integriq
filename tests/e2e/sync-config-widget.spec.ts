/*!
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Spec coverage: openspec/specs/sync-editor-ui/spec.md (REQ-SYNCUI-002,
 * the source / target configuration widget on the synchronization detail page).
 *
 * The widget relays each config-key edit to the page, and in register/schema
 * mode a picked register unlocks a schema list derived from that register.
 * Both are asserted through what is saved: the stored record carries the
 * edited key beside its untouched siblings, and the stored targetId is the
 * `<registerId>/<schemaId>` pair the pickers chose.
 *
 * The synchronization is seeded through OpenRegister's object API and deleted
 * again; no sync is run.
 */

import type { ApiClient } from './workflows/_fixture.ts'

import { expect, test } from '@playwright/test'
import { APP_BASE } from './spec-coverage/_helpers.ts'
import {
	createObject,
	deleteObject,
	find,
	idOf,
	makeApiClient,
	makeRunId,
} from './workflows/_fixture.ts'

const RUN = makeRunId()
const NAME = `e2e-sync-config-${RUN}`

let api: ApiClient
let syncId = ''
let sourceId = ''

test.beforeAll(async ({ browser, baseURL }) => {
	api = await makeApiClient(browser, baseURL!)
	const source = await createObject(api, 'source', {
		name: `${NAME}-source`,
		location: 'https://example.invalid',
		type: 'api',
	})
	sourceId = idOf(source)
	const sync = await createObject(api, 'synchronization', {
		sourceId,
		name: NAME,
		description: 'Seeded by sync-config-widget.spec.ts',
		sourceType: 'api',
		sourceConfig: { endpoint: '/v1/items', resultsPosition: 'results' },
		targetType: 'register/schema',
		conditions: [],
		followUps: [],
		actions: [],
		configurations: [],
	})
	syncId = idOf(sync)
})

test.afterAll(async () => {
	if (syncId) {
		await deleteObject(api, 'synchronization', syncId).catch(() => undefined)
	}
	if (sourceId) {
		await deleteObject(api, 'source', sourceId).catch(() => undefined)
	}
	await api?.dispose()
})

test.describe('sync-editor-ui: the configuration widget', () => {
	test.beforeEach(async ({ page }) => {
		await page.goto(`${APP_BASE}/synchronizations/${syncId}`)
		await expect(page.getByLabel('Name', { exact: true })).toHaveValue(NAME, {
			timeout: 30_000,
		})
	})

	// @e2e sync-editor-ui::config-updates-are-relayed
	test('an edited config field reaches the stored record beside its siblings', async ({
		page,
	}) => {
		await page.getByLabel('Endpoint', { exact: true }).fill('/v2/changed')
		await page.getByRole('button', { name: 'Save changes' }).click()
		await expect
			.poll(
				async () =>
					(await find(api, 'synchronization', syncId)).sourceConfig
						.endpoint,
				{ timeout: 30_000 },
			)
			.toBe('/v2/changed')
		const stored = await find(api, 'synchronization', syncId)
		expect(stored.sourceConfig.endpoint).toBe('/v2/changed')
		expect(stored.sourceConfig.resultsPosition).toBe('results')
	})

	// @e2e sync-editor-ui::picking-a-register-populates-schema-options
	test('a picked register unlocks its schemas and the pair is what gets saved', async ({
		page,
	}) => {
		const registers = await (
			await api.request.get(
				'/index.php/apps/openregister/api/registers?_limit=200',
			)
		).json()
		const reg = (registers.results ?? registers).find(
			(r: any) => r.slug === 'integriq',
		)
		const schemas = await (
			await api.request.get(
				'/index.php/apps/openregister/api/schemas?_limit=500',
			)
		).json()
		const source = (schemas.results ?? schemas).find(
			(s: any) =>
				s.slug === 'source'
				&& reg.schemas.map(String).includes(String(s.id)),
		)
		expect(source, 'the integriq register carries a source schema').toBeTruthy()

		const register = page.getByRole('combobox', {
			name: 'Register',
			exact: true,
		})
		const schema = page.getByRole('combobox', { name: 'Schema', exact: true })
		await expect(schema).toBeDisabled()

		await register.fill(reg.title)
		// The search leaves the one register that matches.
		await expect(page.getByRole('option')).toHaveCount(1)
		await page.getByRole('option').click()
		await expect(schema).toBeEnabled()

		// The schema list is derived from the picked register: its source schema is on offer.
		await schema.fill(source.title)
		await expect(page.getByRole('option')).toHaveCount(1)
		await page.getByRole('option').click()

		await page.getByRole('button', { name: 'Save changes' }).click()
		await expect
			.poll(
				async () => (await find(api, 'synchronization', syncId)).targetId,
				{ timeout: 30_000 },
			)
			.toBe(`${reg.id}/${source.id}`)
	})
})
