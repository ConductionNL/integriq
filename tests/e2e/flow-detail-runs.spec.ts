/*
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Flow detail page: running a flow by hand and reading its run history
 * (openspec/specs/flow-orchestration/spec.md REQ-012 and REQ-014).
 *
 * The page is the shared flow editor (CnFlowDetail over OpenRegister's native
 * flow store, app=openconnector). Each test seeds its own flow through the
 * flow API and removes it afterwards; nothing depends on demo data.
 */
import type { ApiClient } from './workflows/_fixture.ts'

import { expect, test } from '@playwright/test'
import { resolveAppRoot } from './support/appRoot.ts'
import { makeApiClient } from './workflows/_fixture.ts'

const FLOWS_API = '/index.php/apps/openregister/api/flows'
const RUNS_API = '/index.php/apps/openregister/api/flow-runs'
const runId = `flowrun-${Date.now().toString(36)}-${Math.random().toString(36).slice(2, 6)}`

/** A runnable flow: a manual start straight into an end step. */
function runnableFlow(name: string): Record<string, unknown> {
	return {
		name,
		description: 'flow-detail-runs e2e fixture, safe to delete',
		app: 'openconnector',
		enabled: true,
		trigger: 'manual',
		nodes: [
			{
				id: 'start',
				name: 'Start by hand',
				type: 'openregister.trigger-manual',
				config: [],
				position: { x: 80, y: 160 },
			},
			{
				id: 'end',
				name: 'Finish',
				type: 'openregister.end',
				config: [],
				position: { x: 320, y: 160 },
			},
		],
		edges: [{ id: 'e1', from: 'start', to: 'end', title: 'start' }],
	}
}

test.describe('Flow detail: run by hand and run history', () => {
	let api: ApiClient
	const created: string[] = []

	async function createFlow(name: string): Promise<string> {
		const resp = await api.request.post(FLOWS_API, {
			data: runnableFlow(name),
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

	async function runCount(id: string): Promise<number> {
		const resp = await api.request.get(
			`${RUNS_API}?flowIds=${encodeURIComponent(id)}`,
			{ failOnStatusCode: false },
		)
		if (!resp.ok()) {
			return -1
		}
		const body = await resp.json()
		const list: Array<{ flowId?: string }> = Array.isArray(body)
			? body
			: (body.results ?? [])
		return list.filter((row) => row.flowId === id).length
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

	// @e2e flow-orchestration::an-empty-history-says-so
	test('a flow that never ran says so in its run log instead of showing an empty list', async ({
		page,
	}) => {
		const id = await createFlow(`${runId} never ran`)
		const root = await resolveAppRoot(page)
		await page.goto(`${root}/flows/${id}`, { waitUntil: 'domcontentloaded' })

		await expect(page.getByText('This flow has never run.')).toBeVisible({
			timeout: 20_000,
		})
		await expect(page.getByTestId('flow-run-link')).toHaveCount(0)
	})

	// @e2e flow-orchestration::an-operator-runs-a-flow-from-its-detail-page
	test('Run on the detail page creates a run and shows it without a reload', async ({
		page,
	}) => {
		const id = await createFlow(`${runId} run by hand`)
		const root = await resolveAppRoot(page)
		await page.goto(`${root}/flows/${id}`, { waitUntil: 'domcontentloaded' })
		await expect(page.getByText('This flow has never run.')).toBeVisible({
			timeout: 20_000,
		})

		const run = page.getByTestId('flow-run-button')
		await expect(run).toBeEnabled({ timeout: 20_000 })
		await run.click()

		// The run shows up in the page's run log, with its status, in place.
		const link = page.getByTestId('flow-run-link').first()
		await expect(link).toBeVisible({ timeout: 30_000 })
		await expect(link.locator('.cn-flow-sidebar__status')).not.toBeEmpty()
		await expect(page.getByText('This flow has never run.')).toHaveCount(0)

		// And a run row exists for this flow on the server.
		await expect.poll(() => runCount(id), { timeout: 20_000 }).toBeGreaterThan(0)
	})
})
