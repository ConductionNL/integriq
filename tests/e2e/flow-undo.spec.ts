/*!
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Flow detail page: undoing an unsaved edit returns the flow to what was loaded
 * (openspec/specs/flow-orchestration/spec.md, "Undo restores the loaded flow").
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
const runId = `flowundo-${Date.now().toString(36)}-${Math.random().toString(36).slice(2, 6)}`

function flowBody(name: string): Record<string, unknown> {
	return {
		name,
		description: 'flow-undo e2e fixture, safe to delete',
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
				position: { x: 560, y: 160 },
			},
		],
		edges: [{ id: 'e1', from: 'start', to: 'end', title: 'start' }],
	}
}

test.describe('Flow detail: undo restores the loaded flow', () => {
	// A wide window: at the default width the toolbar clips Undo off the canvas strip.
	test.use({ viewport: { width: 1800, height: 900 } })
	let api: ApiClient
	let flowId = ''
	const flowName = `${runId} flow`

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

	async function storedNodeCount(): Promise<number> {
		const resp = await api.request.get(`${FLOWS_API}/${flowId}`, {
			failOnStatusCode: false,
		})
		expect(resp.ok()).toBeTruthy()
		return ((await resp.json()).nodes ?? []).length
	}

	test.beforeAll(async ({ browser, baseURL }) => {
		api = await makeApiClient(browser, baseURL!)
		const resp = await api.request.post(FLOWS_API, {
			data: flowBody(flowName),
			failOnStatusCode: false,
		})
		expect(
			resp.ok(),
			`create flow: ${resp.status()} ${await resp.text()}`,
		).toBeTruthy()
		const flow = await resp.json()
		flowId = flow.id ?? flow.uuid
	})

	test.afterAll(async () => {
		if (flowId) {
			await api.request.delete(`${FLOWS_API}/${flowId}`, {
				failOnStatusCode: false,
			})
		}
		await api?.dispose()
	})

	// @e2e flow-orchestration::undo-restores-the-loaded-flow
	test('a step added without saving disappears on Undo, with nothing stored', async ({
		page,
	}) => {
		const root = await resolveAppRoot(page)
		await page.goto(`${root}/flows/${flowId}`, { waitUntil: 'domcontentloaded' })
		await expect(page.getByRole('heading', { name: flowName })).toBeVisible({
			timeout: 30_000,
		})

		const undo = page.getByRole('button', { name: 'Undo the last change' })
		await expect(undo).toBeDisabled()
		await expect(page.getByText('This flow has unsaved changes.')).toHaveCount(0)

		await addStep(page, 'Wait for an answer')
		await expect(
			page.getByText('This flow has unsaved changes.').first(),
		).toBeVisible({ timeout: 15_000 })
		await expect(page.getByText('Wait for an answer').first()).toBeVisible()

		await expect(undo).toBeEnabled()
		await undo.click()

		await expect(page.getByText('Wait for an answer')).toHaveCount(0)
		await expect(undo).toBeDisabled()
		expect(await storedNodeCount()).toBe(2)
	})
})
