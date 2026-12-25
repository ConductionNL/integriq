/*!
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Spec coverage: openspec/specs/environments-and-promotion/spec.md
 * (an environment created from the source page).
 *
 * A Source's detail page lists its environments (widget src-environments).
 * Adding one there goes through POST /api/environments, the form does not ask
 * for a sourceRef (the list's source supplies it),; the edit half of the scenario has no UI path in this build (a row click opens no editor).
 */

import type { Page } from '@playwright/test'
import type { ApiClient } from './workflows/_fixture.ts'

import { expect, test } from '@playwright/test'
import { APP_BASE } from './spec-coverage/_helpers.ts'
import {
	createObject,
	deleteObject,
	idOf,
	makeApiClient,
	makeRunId,
	OR_BASE,
} from './workflows/_fixture.ts'

const RUN = makeRunId()
const NAME = `e2e-env-source-${RUN}`

let api: ApiClient
let sourceId = ''

test.beforeAll(async ({ browser, baseURL }) => {
	api = await makeApiClient(browser, baseURL!)
	const source = await createObject(api, 'source', {
		name: NAME,
		location: 'https://example.invalid',
		type: 'api',
	})
	sourceId = idOf(source)
})

test.afterAll(async () => {
	if (sourceId) {
		const envs = await api.request.get(
			`${OR_BASE}/environment?sourceRef=${sourceId}`,
			{ failOnStatusCode: false },
		)
		for (const e of envs.ok() ? ((await envs.json()).results ?? []) : []) {
			await deleteObject(api, 'environment', idOf(e)).catch(() => undefined)
		}
		await deleteObject(api, 'source', sourceId).catch(() => undefined)
	}
	await api?.dispose()
})

async function openSource(page: Page): Promise<void> {
	await page.goto(`${APP_BASE}/sources/${sourceId}`)
	const group = page.getByRole('group', { name: 'src-environments' })
	await group.scrollIntoViewIfNeeded()
	await expect(
		group.getByText('This source is not used as a promotion environment.'),
	).toBeVisible({ timeout: 30_000 })
}

test.describe('environments-and-promotion: environments on a source page', () => {
	// @e2e environments-and-promotion::an-environment-created-from-the-source-page-is-checked-like-one-created-through-the-api
	test('adding an environment posts to the environments endpoint without asking for a sourceRef', async ({
		page,
	}) => {
		await openSource(page)
		const group = page.getByRole('group', { name: 'src-environments' })
		await group.getByRole('button', { name: 'Add' }).click()
		const dlg = page.getByRole('dialog')
		await expect(dlg).toBeVisible()
		await expect(dlg.getByText(/source\s*ref/i)).toHaveCount(0)

		const slug = `e2e-env-${RUN}`
		await dlg.getByRole('textbox', { name: /^Name/ }).fill(`Env ${RUN}`)
		await dlg.getByRole('textbox', { name: /^Slug/ }).fill(slug)
		const posted = page.waitForRequest(
			(r) =>
				r.method() === 'POST'
				&& r.url().includes('/apps/integriq/api/environments'),
		)
		await dlg.getByRole('button', { name: 'Create' }).click()
		const req = await posted
		// The create goes through the environments endpoint, never the generic object route,
		// and the source whose page this is supplies the sourceRef.
		expect(req.url()).not.toContain('/apps/openregister/')
		expect(req.postDataJSON()).toMatchObject({ slug, sourceRef: sourceId })
		await expect(group.getByRole('cell', { name: slug })).toBeVisible({
			timeout: 30_000,
		})
		await expect(
			group.getByText('This source is not used as a promotion environment.'),
		).toHaveCount(0)
	})
})
