/*!
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Spec coverage: openspec/changes/archive/2026-11-24-connectors-endpoint-workspace-adapters/specs/endpoint-workspace-connectors/spec.md
 *   REQ-EWC-008, task 2: the Devices and Sessions widgets on a source page.
 *
 * A source whose `configuration.workspaceAdapter` names a device manager
 * (Intune, Jamf Pro) shows a Devices widget; one naming a virtual desktop
 * (Azure Virtual Desktop, Citrix DaaS) shows a Sessions widget; a source
 * without an adapter shows neither. Both read
 * GET /api/sources/{id}/workspace-entries.
 *
 * The scenario "a source without a credential lists nothing" runs here as
 * written: a Jamf Pro source with no brokered credential answers
 * `credentialMissing: true` with no entries, and the widget shows its empty
 * text. The two scenarios that list real devices and sessions (Intune owners,
 * a Citrix session for an unknown account) need a vendor answering, so they
 * are covered by PHPUnit against recorded vendor answers
 * (tests/Unit/Service/Adapter/EndpointWorkspaceAdaptersTest.php).
 */

import type { APIRequestContext, Locator, Page } from '@playwright/test'

import { expect, test } from '@playwright/test'
import { expectRouteMatched, gotoAppRoute } from './support/appRoot.ts'
import { withRequestToken } from './support/requestToken.ts'

const OR_BASE = '/index.php/apps/openregister/api/objects/integriq'
const APP_API = '/index.php/apps/integriq/api'
const RUN = `e2e-workspace-${Date.now()}`

/** Source ids this file created, removed again in afterAll. */
const createdSources: string[] = []

/**
 * The id of an OpenRegister object as the object API returns it.
 *
 * @param body The object body.
 * @return The id.
 */
function idOf(body: Record<string, unknown>): string {
	return String(
		body.id
			?? (body['@self'] as Record<string, string> | undefined)?.id
			?? body.uuid
			?? '',
	)
}

/**
 * Seed a source through the object API, without a credential.
 *
 * @param request The admin request context.
 * @param slug A slug unique to the calling test.
 * @param workspaceAdapter The adapter id, or null for a source without one.
 * @return The created source's id.
 */
async function seedSource(
	request: APIRequestContext,
	slug: string,
	workspaceAdapter: string | null,
): Promise<string> {
	const configuration: Record<string, string> = {}
	if (workspaceAdapter !== null) {
		configuration.workspaceAdapter = workspaceAdapter
	}
	const resp = await request.post(`${OR_BASE}/source`, {
		failOnStatusCode: false,
		headers: await withRequestToken(request),
		data: {
			name: slug,
			slug,
			description: 'Seeded by tests/e2e/endpoint-workspace.spec.ts',
			type: 'api',
			isEnabled: true,
			location: 'https://workspace.example.invalid',
			configuration,
		},
	})
	expect(
		resp.status(),
		`seeding source ${slug}: ${await resp.text()}`,
	).toBeLessThan(300)
	const id = idOf((await resp.json()) as Record<string, unknown>)
	expect(id).not.toBe('')
	createdSources.push(id)
	return id
}

/**
 * Scroll the detail page down until a locator shows.
 *
 * The source detail page renders a widget only once its card scrolls into
 * view, and the workspace widgets sit at the bottom of the grid. Without
 * scrolling, the widget never renders and never calls workspace-entries.
 *
 * @param page The page.
 * @param target What must become visible.
 */
async function scrollUntilVisible(page: Page, target: Locator): Promise<void> {
	await page.mouse.move(700, 500)
	await expect(async () => {
		await page.mouse.wheel(0, 1200)
		await expect(target).toBeVisible({ timeout: 1_000 })
	}).toPass({ timeout: 30_000 })
}

/**
 * Scroll the detail page to its end, so every widget has had its chance to
 * render before an assertion that one is absent.
 *
 * @param page The page.
 */
async function scrollToEnd(page: Page): Promise<void> {
	await page.mouse.move(700, 500)
	for (let i = 0; i < 12; i++) {
		await page.mouse.wheel(0, 1200)
		await page.waitForTimeout(250)
	}
	// Let the last cards that came into view render.
	await page.waitForTimeout(1_000)
}

test.describe('connectors-endpoint-workspace-adapters: sessions and devices on a source', () => {
	test.afterAll(async ({ request }) => {
		const headers = await withRequestToken(request)
		for (const id of createdSources) {
			await request.delete(`${OR_BASE}/source/${id}`, {
				headers,
				failOnStatusCode: false,
			})
		}
	})

	test('a source without a credential calls nothing and says so', async ({
		request,
	}) => {
		const id = await seedSource(request, `${RUN}-jamf`, 'jamf-pro')

		const resp = await request.get(
			`${APP_API}/sources/${id}/workspace-entries`,
			{
				headers: await withRequestToken(request),
				failOnStatusCode: false,
			},
		)
		expect(resp.status(), await resp.text()).toBe(200)
		const body = (await resp.json()) as Record<string, unknown>
		expect(body.adapter).toBe('jamf-pro')
		expect(body.kind).toBe('device')
		expect(body.credentialMissing).toBe(true)
		expect(body.entries).toEqual([])
		expect(String(body.message)).toContain('no credential')
	})

	test('a source that is not a workspace manager is refused', async ({
		request,
	}) => {
		const id = await seedSource(request, `${RUN}-plain`, null)

		const resp = await request.get(
			`${APP_API}/sources/${id}/workspace-entries`,
			{
				headers: await withRequestToken(request),
				failOnStatusCode: false,
			},
		)
		expect(resp.status(), await resp.text()).toBe(400)
	})

	test('a device manager source shows the Devices widget with its empty text', async ({
		page,
	}) => {
		test.setTimeout(90_000)
		const id = await seedSource(page.request, `${RUN}-intune`, 'intune')

		const answered = page.waitForResponse((res) =>
			res.url().includes(`/api/sources/${id}/workspace-entries`),
		)
		await gotoAppRoute(page, `/sources/${id}`)
		await expectRouteMatched(page, `/sources/${id}`)

		await scrollUntilVisible(
			page,
			page.getByText('Devices', { exact: true }).first(),
		)
		expect((await answered).status()).toBe(200)
		await expect(page.getByText(/^No devices listed\./).first()).toBeVisible()
		await scrollToEnd(page)
		await expect(page.getByText('Sessions', { exact: true })).toHaveCount(0)
	})

	test('a virtual desktop source shows the Sessions widget, not Devices', async ({
		page,
	}) => {
		test.setTimeout(90_000)
		const id = await seedSource(page.request, `${RUN}-citrix`, 'citrix-daas')

		await gotoAppRoute(page, `/sources/${id}`)
		await expectRouteMatched(page, `/sources/${id}`)

		await scrollUntilVisible(
			page,
			page.getByText('Sessions', { exact: true }).first(),
		)
		await expect(page.getByText(/^No sessions listed\./).first()).toBeVisible()
		await scrollToEnd(page)
		await expect(page.getByText('Devices', { exact: true })).toHaveCount(0)
	})

	test('a source without a workspace adapter shows neither widget', async ({
		page,
	}) => {
		test.setTimeout(90_000)
		const id = await seedSource(page.request, `${RUN}-none`, null)

		await gotoAppRoute(page, `/sources/${id}`)
		await expectRouteMatched(page, `/sources/${id}`)
		await scrollToEnd(page)

		await expect(page.getByText(/^No devices listed\./)).toHaveCount(0)
		await expect(page.getByText(/^No sessions listed\./)).toHaveCount(0)
	})
})
