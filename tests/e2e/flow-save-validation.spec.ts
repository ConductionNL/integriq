/*!
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Flow detail page: a flow with no name cannot be saved
 * (openspec/specs/flow-orchestration/spec.md, "a flow with no name cannot be saved").
 *
 * The page is the shared flow editor (CnFlowDetail over OpenRegister's native flow
 * store, app=openconnector). Each test seeds its own flows through the flow API and
 * removes them afterwards; nothing depends on demo data.
 */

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

test.describe('Flow detail: Save needs a name', () => {
	let api: ApiClient
	let flowId = ''
	const flowName = `${runId} named`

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

	// @e2e flow-orchestration::a-flow-with-no-name-cannot-be-saved
	// Since integriq opens flows on the board look (change flow-full-canvas) the
	// page has no way to edit a flow's name: CnFlowBoard shows it only as a
	// heading. Re-enable once ConductionNL/nextcloud-vue#3755 ships and point the
	// steps at the board's rename control.
	test.fixme('clearing the name disables Save, and restoring it enables Save again', async ({
		page,
	}) => {
		const root = await resolveAppRoot(page)
		await page.goto(`${root}/flows/${flowId}`, { waitUntil: 'domcontentloaded' })
		await expect(page.getByRole('heading', { name: flowName })).toBeVisible({
			timeout: 30_000,
		})

		const save = page.getByTestId('flow-save-button')
		await expect(save).toBeEnabled()

		await page
			.locator('aside')
			.getByRole('button', { name: 'Actions', exact: true })
			.click()
		await page.getByRole('menuitem', { name: 'Edit flow' }).click()
		const name = page
			.getByRole('dialog', { name: 'Flow settings' })
			.getByLabel('Name', { exact: true })
		await expect(name).toHaveValue(flowName)
		await name.fill('')
		await expect(save).toBeDisabled()

		await name.fill(`${flowName} again`)
		await expect(save).toBeEnabled()
		expect(
			await (await api.request.get(`${FLOWS_API}/${flowId}`)).json(),
		).toMatchObject({ name: flowName })
	})
})
