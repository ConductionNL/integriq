/*!
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Flow detail page, List view: reordering the steps without a pointer drag
 * (openspec/specs/flow-orchestration/spec.md, "reordering is possible without a
 * pointer drag").
 *
 * The page is the shared flow page in the board look on the full canvas (board
 * Integriq/IqFlow, app=openconnector), with Save in the page header. The test seeds its own flow, a straight chain of three
 * steps, through the flow API and removes it afterwards; nothing depends on demo data.
 * A step is "moved" when the flow's edges are rewired, so the saved order is read
 * back by walking the stored edges from the trigger.
 */

import type { ApiClient } from './workflows/_fixture.ts'

import { expect, test } from '@playwright/test'
import { resolveAppRoot } from './support/appRoot.ts'
import { flowSaveButton } from './support/flowBoard.ts'
import { makeApiClient } from './workflows/_fixture.ts'

const FLOWS_API = '/index.php/apps/openregister/api/flows'
const runId = `floworder-${Date.now().toString(36)}-${Math.random().toString(36).slice(2, 6)}`

/** start > first > second > third > end, one straight chain. */
function chainedFlow(name: string): Record<string, unknown> {
	const at = (index: number): { x: number; y: number } => ({
		x: 80 + index * 220,
		y: 160,
	})
	return {
		name,
		description: 'flow-step-reorder e2e fixture, safe to delete',
		app: 'openconnector',
		enabled: true,
		trigger: 'manual',
		nodes: [
			{
				id: 'start',
				name: 'Start by hand',
				type: 'openregister.trigger-manual',
				config: [],
				position: at(0),
			},
			{
				id: 'first',
				name: 'First step',
				type: 'openregister.set-fields',
				config: [],
				position: at(1),
			},
			{
				id: 'second',
				name: 'Second step',
				type: 'openregister.filter',
				config: [],
				position: at(2),
			},
			{
				id: 'third',
				name: 'Third step',
				type: 'openregister.set-fields',
				config: [],
				position: at(3),
			},
			{
				id: 'end',
				name: 'Finish',
				type: 'openregister.end',
				config: [],
				position: at(4),
			},
		],
		edges: [
			{ id: 'e1', from: 'start', to: 'first', title: 'start' },
			{ id: 'e2', from: 'first', to: 'second', title: 'start' },
			{ id: 'e3', from: 'second', to: 'third', title: 'start' },
			{ id: 'e4', from: 'third', to: 'end', title: 'start' },
		],
	}
}

test.describe('Flow detail: reordering steps without a drag', () => {
	let api: ApiClient
	const created: string[] = []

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

	/** The saved step order: the node ids met walking the stored edges from the trigger. */
	async function storedOrder(id: string): Promise<string[]> {
		const resp = await api.request.get(`${FLOWS_API}/${id}`, {
			failOnStatusCode: false,
		})
		expect(resp.ok()).toBeTruthy()
		const flow = await resp.json()
		const next = new Map<string, string>(
			(flow.edges ?? []).map((edge: { from: string; to: string }) => [
				edge.from,
				edge.to,
			]),
		)
		const order: string[] = []
		for (
			let node = next.get('start');
			node && order.length < 10;
			node = next.get(node)
		) {
			order.push(node)
		}
		return order
	}

	// @e2e flow-orchestration::reordering-is-possible-without-a-pointer-drag
	test('Up on the second step swaps it with the first, by keyboard alone, and the save keeps the order', async ({
		page,
	}) => {
		const name = `${runId} chain`
		const resp = await api.request.post(FLOWS_API, {
			data: chainedFlow(name),
			failOnStatusCode: false,
		})
		expect(
			resp.ok(),
			`create flow: ${resp.status()} ${await resp.text()}`,
		).toBeTruthy()
		const flow = await resp.json()
		const id: string = flow.id ?? flow.uuid
		created.push(id)
		expect(await storedOrder(id)).toEqual(['first', 'second', 'third', 'end'])

		const root = await resolveAppRoot(page)
		await page.goto(`${root}/flows/${id}`, { waitUntil: 'domcontentloaded' })
		await expect(page.getByRole('heading', { name })).toBeVisible({
			timeout: 30_000,
		})
		await page.getByTestId('flow-view-list').click()

		const rows = page.getByTestId('flow-step-row')
		const titles = async (): Promise<string[]> =>
			(await rows.allInnerTexts()).map(
				(text) =>
					text
						.split('\n')
						.find((line) => /step$|^Finish$/.test(line.trim()))
						?.trim() ?? text,
			)
		await expect(rows).toHaveCount(4, { timeout: 20_000 })
		expect(await titles()).toEqual([
			'First step',
			'Second step',
			'Third step',
			'Finish',
		])

		// The first step has nothing above it to swap with.
		await expect(rows.nth(0).getByTestId('flow-step-up')).toBeDisabled()

		// Move up on the second step: focus the control and press Enter, no pointer involved.
		const up = rows.nth(1).getByTestId('flow-step-up')
		await expect(up).toBeEnabled()
		await up.focus()
		await page.keyboard.press('Enter')

		await expect
			.poll(titles, { timeout: 10_000 })
			.toEqual(['Second step', 'First step', 'Third step', 'Finish'])
		await expect(
			page.getByText('This flow has unsaved changes.').first(),
		).toBeVisible()
		// Nothing is written until the user saves.
		expect(await storedOrder(id)).toEqual(['first', 'second', 'third', 'end'])

		await flowSaveButton(page).click()
		await expect
			.poll(() => storedOrder(id), { timeout: 20_000 })
			.toEqual(['second', 'first', 'third', 'end'])
	})
})
