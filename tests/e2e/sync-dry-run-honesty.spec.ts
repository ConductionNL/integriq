/*!
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * The synchronization editor dialog as a flow step opens it: the dry run is
 * only offered where it can be honest (openspec/specs/sync-editor-ui/spec.md
 * REQ-SYNCUI-004). The index row actions that spec also names no longer exist
 * on a page (the manifest wires no Run now / Test row action to a
 * synchronizations index), so only the dialog half is driven here.
 */

import type { Page } from '@playwright/test'
import type { ApiClient } from './workflows/_fixture.ts'

import { expect, test } from '@playwright/test'
import { resolveAppRoot } from './support/appRoot.ts'
import { createObject, deleteObject, makeApiClient } from './workflows/_fixture.ts'

const FLOWS_API = '/index.php/apps/openregister/api/flows'
const runId = `syncdry-${Date.now().toString(36)}-${Math.random().toString(36).slice(2, 6)}`

test.describe('Synchronization dialog: the dry run is honest', () => {
	let api: ApiClient
	const syncs: string[] = []
	const flows: string[] = []

	async function seedFlow(synchronization: string | null): Promise<string> {
		const resp = await api.request.post(FLOWS_API, {
			data: {
				name: `${runId} flow`,
				description: 'sync-dry-run-honesty e2e fixture, safe to delete',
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
						id: 'sync',
						name: 'Run the sync',
						type: 'openconnector.synchronization-run',
						config: synchronization ? { synchronization } : {},
						position: { x: 320, y: 160 },
					},
				],
				edges: [{ id: 'e1', from: 'start', to: 'sync', title: 'start' }],
			},
			failOnStatusCode: false,
		})
		expect(
			resp.ok(),
			`create flow: ${resp.status()} ${await resp.text()}`,
		).toBeTruthy()
		const flow = await resp.json()
		const id = flow.id ?? flow.uuid
		flows.push(id)
		return id
	}

	async function openNode(page: Page, flowId: string): Promise<void> {
		const root = await resolveAppRoot(page)
		await page.goto(`${root}/flows/${flowId}`, { waitUntil: 'domcontentloaded' })
		const node = page.getByText('Run the sync', { exact: true }).first()
		await expect(node).toBeVisible({ timeout: 30_000 })
		const sidebar = page.locator('aside.cn-flow-sidebar')
		if (await sidebar.isVisible()) {
			await sidebar.getByRole('button', { name: 'Close' }).first().click()
			await expect(sidebar).toBeHidden()
		}
		// The flow board opens a step's editor from its inspector: select the
		// step, then Edit step (the board does not open it on a double click).
		await node.click()
		await page.getByTestId('flow-board-edit-step').click()
	}

	test.beforeAll(async ({ browser, baseURL }) => {
		api = await makeApiClient(browser, baseURL!)
	})

	test.afterAll(async () => {
		for (const id of flows) {
			await api.request.delete(`${FLOWS_API}/${id}`, {
				failOnStatusCode: false,
			})
		}
		for (const id of syncs.reverse()) {
			await deleteObject(api, 'synchronization', id)
		}
		await api?.dispose()
	})

	test('create mode has no Test button; edit mode disables it while dirty', async ({
		page,
	}) => {
		// @e2e sync-editor-ui::the-dry-run-is-only-offered-where-it-can-be-honest
		const obj = await createObject(api, 'synchronization', {
			name: `${runId} saved`,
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
		syncs.push(obj.id)

		// Create mode: the step references no synchronization yet.
		await openNode(page, await seedFlow(null))
		const dialog = page.getByRole('dialog')
		await expect(dialog.getByRole('button', { name: 'Cancel' })).toBeVisible({
			timeout: 30_000,
		})
		await expect(
			dialog.getByRole('button', { name: 'Test', exact: true }),
		).toHaveCount(0)

		// Edit mode: Test is there and enabled, then disabled once the draft is dirty.
		await openNode(page, await seedFlow(obj.id))
		const edit = page.getByRole('dialog')
		const test_ = edit.getByRole('button', { name: 'Test', exact: true })
		await expect(test_).toBeVisible({ timeout: 30_000 })
		await expect(test_).toBeEnabled()
		await edit
			.getByRole('textbox', { name: 'Description', exact: true })
			.fill(`${runId} edited`)
		await expect(test_).toBeDisabled()
		await expect(test_).toHaveAttribute('title', /Save first/)
	})
})
