/*!
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Flows surface regression — the ADR-096 index page and the consolidated
 * flow editor, as this app renders them.
 *
 * Two defects this spec pins down, both found live on 2026-08-18:
 *
 *   - `/flows` was the one page in the app that looked like a different
 *     product: the deprecated `CnFlowIndexPage` bare table, with none of
 *     `CnIndexPage`'s chrome. It is now an ordinary index page, and the
 *     "New flow" button renders — `CnIndexPage`'s `#header-actions` slot
 *     was documented from the start and wired to nothing, so the button
 *     shipped into the void while the page looked fine.
 *
 *   - "New flow" rendered an empty-state note instead of the editor. It now
 *     renders the SAME builder as an existing flow, holding only the seeded
 *     manual-trigger start node. The page is the board look on the full
 *     canvas (board Integriq/IqFlow): Save and Run in the page header, the
 *     editing cluster (undo, redo, zoom) on the canvas.
 *
 * @spec openspec/specs/flow-orchestration/spec.md#REQ-017
 */

import { expect, test } from '@playwright/test'
import { expectRouteMatched, gotoAppRoute } from '../support/appRoot.ts'
import { flowRunButton, flowSaveButton, openFlowSettings } from '../support/flowBoard.ts'

const RUN_ID = `e2e-ocflow-${Date.now().toString(36)}`

// Flows persist in OpenRegister's one flow store; cleanup goes to its API.
// `OCS-APIRequest` is what lets an API call through the CSRF check that a
// browser-session request would otherwise trip (see openregister's
// flow-engine.spec.ts for the long form of this note).
const API_HEADERS = {
	'OCS-APIRequest': 'true',
	Authorization: `Basic ${Buffer.from(
		`${process.env.NC_ADMIN_USER || 'admin'}:${process.env.NC_ADMIN_PASS || 'admin'}`,
	).toString('base64')}`,
}

test.use({ extraHTTPHeaders: { ...API_HEADERS } })

test.describe('the Flows surface', () => {
	test('the list is an ordinary index page with a New flow action (ADR-096)', async ({
		page,
	}) => {
		// `gotoAppRoute`, not a literal path: on a stack without pretty URLs
		// the router's base is `/index.php/apps/integriq`, and a literal
		// `/apps/integriq/flows` mounts the SPA whose router then cannot
		// match the path — the catch-all lands it on the Dashboard, which is
		// exactly what this spec's first CI run photographed.
		await gotoAppRoute(page, '/flows')
		await expectRouteMatched(page, '/flows')

		// CnIndexPage chrome, not the deprecated bespoke table.
		await expect(page.locator('.cn-index-page')).toBeVisible({ timeout: 20000 })
		// A link, not a button: CnFlowsPage renders New flow as an NcButton
		// with `:to`, which is a router link to /flows/new.
		await expect(page.getByRole('link', { name: 'New flow' })).toBeVisible({
			timeout: 15000,
		})
	})

	test('a new flow is the SAME editor holding only a starting point', async ({
		page,
	}) => {
		await gotoAppRoute(page, '/flows/new')
		await expectRouteMatched(page, '/flows/new')

		// The canvas cluster is the editor's identity, and Save and Run sit in
		// the page header as the board draws them.
		const toolbar = page.getByRole('toolbar', { name: 'Flow editor' })
		await expect(toolbar).toBeVisible({ timeout: 20000 })
		await expect(flowSaveButton(page)).toBeVisible()
		// The engine runs the STORED flow, so an unsaved one cannot run.
		await expect(flowRunButton(page)).toBeDisabled()

		// The seeded start node — never the "No steps yet" empty state that
		// made creating look like a different product from editing.
		await expect(
			page.locator('.cn-flow-detail__node', {
				hasText: 'When someone runs it',
			}),
		).toBeVisible({ timeout: 15000 })
		await expect(page.getByText('No steps yet')).toHaveCount(0)

		// A step is added where it goes: the "+" under a step nothing follows
		// yet opens the step picker (board Integriq/IqFlow). An in-flight
		// catalogue must still not be reported as an unreadable one (the
		// failure text used to show on every first paint of this route).
		await expect(page.getByTestId('flow-after-plus').first()).toBeVisible({
			timeout: 15000,
		})
		await expect(page.getByText('could not be read')).toHaveCount(0)
	})

	test('saving a new flow swaps the route to the minted id', async ({
		page,
		request,
	}) => {
		await gotoAppRoute(page, '/flows/new')
		await expectRouteMatched(page, '/flows/new')

		await expect(flowSaveButton(page)).toBeEnabled({
			timeout: 20000,
		})

		// Name the flow after this run so a failed cleanup is identifiable. The
		// flow's own fields live in CnFlowSettingsModal, behind Flow actions in
		// the runs panel.
		const settings = await openFlowSettings(page)
		// By LABEL, not by the testid's descendant: `data-testid` is a
		// fallthrough attribute on `NcTextField`, so whether it lands on the
		// wrapper or on the input itself is that component's business.
		await settings.getByLabel('Name', { exact: true }).fill(`${RUN_ID} minted`)

		// Dismiss the dialog before touching Save: NcDialog's `.modal-wrapper`
		// covers the page and eats the click. Its own Close button closes it;
		// Escape does not.
		await settings.getByRole('button', { name: 'Close' }).click()
		await expect(settings).toBeHidden({ timeout: 10000 })

		await flowSaveButton(page).click()

		// `replace`, not `push`: Back must still mean "the page before the
		// editor", and a reload must not land on `new` again.
		await expect(page).not.toHaveURL(/\/flows\/new$/, { timeout: 15000 })
		const minted = page.url().match(/\/flows\/([0-9a-f-]{36})/)?.[1]
		expect(minted, `minted id in ${page.url()}`).toBeTruthy()

		// Run is the observable difference between stored and unsaved.
		await expect(flowRunButton(page)).toBeEnabled({
			timeout: 15000,
		})

		// This suite cleans up what it mints.
		const del = await request.delete(`/apps/openregister/api/flows/${minted}`)
		expect(del.status()).toBe(200)
	})
})
