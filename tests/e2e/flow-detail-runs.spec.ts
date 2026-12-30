/*!
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Flow detail page: running a flow by hand and reading its run history
 * (openspec/specs/flow-orchestration/spec.md REQ-012 and REQ-014).
 *
 * The page is the shared flow page in the board look on the full canvas
 * (board Integriq/IqFlow, over OpenRegister's native flow store,
 * app=openconnector): Run sits in the page header and the run log opens in the
 * side panel through More > Show runs. Each test seeds its own flow through the
 * flow API and removes it afterwards; nothing depends on demo data.
 */

import type { ApiClient } from './workflows/_fixture.ts'

import { expect, test } from '@playwright/test'
import { resolveAppRoot } from './support/appRoot.ts'
import { flowRunButton, flowTitle, openFlowRuns } from './support/flowBoard.ts'
import { executeFlowRunWorker, flowRunWorkerJobId } from './support/flowWorker.ts'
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

	async function runStatus(id: string): Promise<string> {
		const resp = await api.request.get(
			`${RUNS_API}?flowIds=${encodeURIComponent(id)}`,
			{ failOnStatusCode: false },
		)
		const body = resp.ok() ? await resp.json() : {}
		const list: Array<{ flowId?: string; status?: string }> = Array.isArray(body)
			? body
			: (body.results ?? [])
		return list.find((row) => row.flowId === id)?.status ?? 'none'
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
		const name = `${runId} never ran`
		const id = await createFlow(name)
		const root = await resolveAppRoot(page)
		await page.goto(`${root}/flows/${id}`, { waitUntil: 'domcontentloaded' })
		await expect(flowTitle(page)).toHaveText(name, { timeout: 30_000 })

		const runs = await openFlowRuns(page)
		await expect(runs.getByText('This flow has never run.')).toBeVisible({
			timeout: 20_000,
		})
		await expect(runs.getByTestId('flow-run-link')).toHaveCount(0)
	})

	// @e2e flow-orchestration::an-operator-runs-a-flow-from-its-detail-page
	test('Run on the detail page creates a run and shows it without a reload', async ({
		page,
	}) => {
		const name = `${runId} run by hand`
		const id = await createFlow(name)
		const root = await resolveAppRoot(page)
		await page.goto(`${root}/flows/${id}`, { waitUntil: 'domcontentloaded' })
		await expect(flowTitle(page)).toHaveText(name, { timeout: 30_000 })
		const runs = await openFlowRuns(page)
		await expect(runs.getByText('This flow has never run.')).toBeVisible({
			timeout: 20_000,
		})

		const run = flowRunButton(page)
		await expect(run).toBeEnabled({ timeout: 20_000 })
		await run.click()

		// The run shows up in the open run log, with its status, in place.
		const link = runs.getByTestId('flow-run-link').first()
		await expect(link).toBeVisible({ timeout: 30_000 })
		await expect(link.locator('.cn-flow-sidebar__status')).not.toBeEmpty()
		await expect(runs.getByText('This flow has never run.')).toHaveCount(0)

		// And a run row exists for this flow on the server.
		await expect.poll(() => runCount(id), { timeout: 20_000 }).toBeGreaterThan(0)
	})
	// @e2e flow-orchestration::an-operator-expands-a-run-to-see-its-steps
	test('opening a run lists its recorded steps with their status', async ({
		page,
	}) => {
		// The wait for the engine below may take up to 90 s on its own, longer
		// than the 60 s default for a whole test: give the test room for it.
		test.setTimeout(150_000)
		const name = `${runId} expand run`
		const id = await createFlow(name)
		const root = await resolveAppRoot(page)
		await page.goto(`${root}/flows/${id}`, { waitUntil: 'domcontentloaded' })
		await expect(flowTitle(page)).toHaveText(name, { timeout: 30_000 })

		const run = flowRunButton(page)
		await expect(run).toBeEnabled({ timeout: 20_000 })
		await run.click()

		// Open it once the engine has finished, so its log is stored: wait for the
		// stored run to leave the queue, then reload so the list shows its status.
		// The run waits for OpenRegister's FlowRunWorker, and a CI instance on
		// AJAX cron reaches that job only now and then, so each poll runs it.
		const worker = flowRunWorkerJobId()
		await expect
			.poll(() => {
				executeFlowRunWorker(worker)
				return runStatus(id)
			}, { timeout: 90_000 })
			.not.toMatch(/^(queued|running|none)$/)
		await page.reload({ waitUntil: 'domcontentloaded' })
		await expect(flowTitle(page)).toHaveText(name, { timeout: 30_000 })
		const runs = await openFlowRuns(page)
		const link = runs.getByTestId('flow-run-link').first()
		await expect(link).toBeVisible({ timeout: 30_000 })
		await link.click()

		// The run opens on the canvas and the side panel's whole-run log lists the
		// stored steps, each with its outcome.
		const panel = page.getByTestId('flow-board-inspector')
		await panel.getByTestId('flow-board-run-tab-run').click()
		const steps = panel.getByTestId('flow-step-log-line')
		await expect(steps.first()).toBeVisible({ timeout: 20_000 })
		// Each line carries its step's outcome badge and what the step did.
		await expect(steps.first().locator('.cn-status-badge')).toBeVisible()
		await expect(steps.first().locator('.cn-flow-step-log__message')).not.toBeEmpty()
		await expect(panel.locator('.cn-flow-step-log__empty')).toHaveCount(0)
	})
})
