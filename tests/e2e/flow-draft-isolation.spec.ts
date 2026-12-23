/*!
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Flow detail page: an unsaved edit belongs to the flow it was made on
 * (openspec/specs/flow-orchestration/spec.md, "switching flows does not carry the
 * draft across").
 *
 * The page is the shared flow editor (CnFlowDetail over OpenRegister's native flow
 * store, app=openconnector). Each test seeds its own flows through the flow API and
 * removes them afterwards; nothing depends on demo data.
 */

import type { Page } from '@playwright/test'
import type { ApiClient } from './workflows/_fixture.ts'

import { expect, test } from '@playwright/test'
import { resolveAppRoot } from './support/appRoot.ts'
import { makeApiClient } from './workflows/_fixture.ts'

const FLOWS_API = '/index.php/apps/openregister/api/flows'
const runId = `flowdraft-${Date.now().toString(36)}-${Math.random().toString(36).slice(2, 6)}`

function flowBody(name: string, extraStep?: string): Record<string, unknown> {
	const nodes: Array<Record<string, unknown>> = [
		{
			id: 'start',
			name: 'Start by hand',
			type: 'openregister.trigger-manual',
			config: [],
			position: { x: 80, y: 160 },
		},
	]
	const edges: Array<Record<string, unknown>> = []
	let last = 'start'
	if (extraStep) {
		nodes.push({
			id: 'extra',
			name: extraStep,
			type: 'openregister.end',
			config: [],
			position: { x: 320, y: 160 },
		})
		edges.push({ id: 'e0', from: 'start', to: 'extra', title: 'start' })
		last = 'extra'
	}
	nodes.push({
		id: 'end',
		name: 'Finish',
		type: 'openregister.end',
		config: [],
		position: { x: 560, y: 160 },
	})
	edges.push({ id: 'e1', from: last, to: 'end', title: 'start' })
	return {
		name,
		description: 'flow-draft-isolation e2e fixture, safe to delete',
		app: 'openconnector',
		enabled: true,
		trigger: 'manual',
		nodes,
		edges,
	}
}

test.describe('Flow detail: drafts stay on their own flow', () => {
	let api: ApiClient
	const created: string[] = []

	async function createFlow(name: string, extraStep?: string): Promise<string> {
		const resp = await api.request.post(FLOWS_API, {
			data: flowBody(name, extraStep),
			failOnStatusCode: false,
		})
		expect(
			resp.ok(),
			`create flow: ${resp.status()} ${await resp.text()}`,
		).toBeTruthy()
		const flow = await resp.json()
		const id = flow.id ?? flow.uuid
		created.push(id)
		return id
	}

	async function storedNodeCount(id: string): Promise<number> {
		const resp = await api.request.get(`${FLOWS_API}/${id}`, {
			failOnStatusCode: false,
		})
		expect(resp.ok()).toBeTruthy()
		const flow = await resp.json()
		return (flow.nodes ?? []).length
	}

	async function addStep(page: Page, label: string): Promise<void> {
		await page.getByTestId('flow-add-step').click()
		const picker = page.getByRole('dialog', { name: 'Add a step' })
		await expect(picker).toBeVisible({ timeout: 15_000 })
		await picker
			.getByTestId('flow-step-picker-item')
			.filter({ hasText: label })
			.first()
			.click()
	}

	test.beforeAll(async ({ browser, baseURL }) => {
		api = await makeApiClient(browser, baseURL!)
	})

	test.afterAll(async () => {
		for (const id of created) {
			await api.request.delete(`${FLOWS_API}/${id}`, {
				failOnStatusCode: false,
			})
		}
		await api?.dispose()
	})

	// @e2e flow-orchestration::switching-flows-does-not-carry-the-draft-across
	test('an unsaved step on flow A does not follow the user to flow B, and a save writes B only', async ({
		page,
	}) => {
		const nameA = `${runId} A`
		const nameB = `${runId} B`
		const idA = await createFlow(nameA)
		const idB = await createFlow(nameB, 'Only in flow B')
		expect(await storedNodeCount(idA)).toBe(2)
		expect(await storedNodeCount(idB)).toBe(3)

		const root = await resolveAppRoot(page)
		await page.goto(`${root}/flows/${idA}`, { waitUntil: 'domcontentloaded' })
		await expect(page.getByRole('heading', { name: nameA })).toBeVisible({
			timeout: 30_000,
		})
		await expect(page.getByText('Only in flow B')).toHaveCount(0)

		// An unsaved edit on A: one more step on the canvas.
		await addStep(page, 'Wait for an answer')
		await expect(
			page.getByText('This flow has unsaved changes.').first(),
		).toBeVisible({ timeout: 15_000 })
		await expect(page.getByText('Wait for an answer').first()).toBeVisible()

		// Change the route to B inside the app: the router moves from /flows/A to /flows/B
		// without leaving the detail page, so the editor stays mounted (a browser history
		// entry replayed through popstate is the same navigation a Back/Forward does).
		await page.evaluate((target) => {
			window.history.pushState({}, '', target)
			window.dispatchEvent(
				new PopStateEvent('popstate', { state: window.history.state }),
			)
		}, `${root}/flows/${idB}`)
		await expect(page.getByRole('heading', { name: nameB })).toBeVisible({
			timeout: 30_000,
		})

		// B shows its own steps, loaded from the server, with nothing of A's draft in them.
		await expect(page.getByText('Only in flow B').first()).toBeVisible({
			timeout: 20_000,
		})
		await expect(page.getByText('This flow has unsaved changes.')).toHaveCount(0)
		await expect(page.getByText('Wait for an answer')).toHaveCount(0)

		// A save from here writes B, never A: B gains exactly the one step added here (not A's
		// carried-over step as well), and A keeps the two steps it was stored with.
		await addStep(page, 'Filter')
		await page.getByTestId('flow-save-button').click()
		await expect.poll(() => storedNodeCount(idB), { timeout: 20_000 }).toBe(4)
		expect(await storedNodeCount(idA)).toBe(2)
	})
})
