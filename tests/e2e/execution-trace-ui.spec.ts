/*!
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Traces UI (openspec/specs/execution-trace/spec.md REQ-007): the Traces list
 * entry-point filter, a trace's detail view with its step timeline and
 * expandable redacted input/output, and the Replay action (dry-run first,
 * a separate explicit confirmation before a forced replay).
 *
 * Each test seeds its own execution_trace through the OpenRegister object API
 * and removes it afterwards; nothing depends on demo data.
 */

import type { Locator, Page } from '@playwright/test'
import type { ApiClient } from './workflows/_fixture.ts'

import { expect, test } from '@playwright/test'
import { resolveAppRoot } from './support/appRoot.ts'
import { createObject, makeApiClient } from './workflows/_fixture.ts'

const runId = `trace-ui-${Date.now().toString(36)}-${Math.random().toString(36).slice(2, 6)}`

function uuid(): string {
	return crypto.randomUUID()
}

const STEPS = [
	{
		order: 1,
		type: 'rule',
		name: `${runId} gate`,
		timing: 'before',
		status: 'success',
		durationMs: 12,
		input: { subject: 'alpha' },
		output: { passed: true },
	},
	{
		order: 2,
		type: 'mapping',
		name: `${runId} map`,
		timing: 'before',
		status: 'failed',
		durationMs: 34,
		input: { token: '[REDACTED]', field: 'beta' },
		output: { error: 'mapping blew up' },
	},
]

test.describe('Traces UI', () => {
	let api: ApiClient

	async function seedTrace(data: Record<string, unknown> = {}): Promise<string> {
		const traceId = uuid()
		const now = new Date().toISOString()
		const trace = await createObject(api, 'execution_trace', {
			traceId,
			entryPoint: 'endpoint',
			entryPointId: uuid(),
			status: 'failed',
			startedAt: now,
			finishedAt: now,
			durationMs: 46,
			steps: STEPS,
			error: {
				message: `${runId} mapping blew up`,
				ruleType: 'mapping',
				ruleName: 'map',
			},
			triggeredBy: 'http',
			...data,
		})
		return trace.id ?? traceId
	}

	async function openTrace(page: Page, id: string): Promise<Locator> {
		const root = await resolveAppRoot(page)
		await page.goto(`${root}/traces/${id}`, { waitUntil: 'domcontentloaded' })
		const main = page.getByRole('main')
		await expect(
			main.getByRole('heading', { level: 2, name: 'Execution trace' }),
		).toBeVisible({ timeout: 30_000 })
		return main
	}

	test.beforeAll(async ({ browser, baseURL }) => {
		api = await makeApiClient(browser, baseURL!)
	})

	// execution_trace is an archival schema: user deletes are refused, so the
	// seeded rows (tagged with the run id in their step names) expire through
	// the ArchivalRetentionTask like any other trace.
	test.afterAll(async () => {
		await api.dispose()
	})

	test('the detail view renders the ordered step timeline and expands a step to its redacted input and output', async ({
		page,
	}) => {
		const main = await openTrace(page, await seedTrace())

		await expect(main.getByText('failed', { exact: true }).first()).toBeVisible()
		await expect(main.getByTestId('trace-error')).toContainText(
			`${runId} mapping blew up`,
		)

		const rows = main
			.getByTestId('trace-timeline')
			.locator('.traceTimeline__row')
		await expect(rows).toHaveCount(2)
		await expect(rows.nth(0)).toContainText('rule')
		await expect(rows.nth(0)).toContainText('success')
		await expect(rows.nth(0)).toContainText('12 ms')
		await expect(rows.nth(1)).toContainText('mapping')
		await expect(rows.nth(1)).toContainText('failed')
		await expect(rows.nth(1)).toContainText('34 ms')

		// Collapsed until clicked.
		await expect(main.getByTestId('step-detail')).toHaveCount(0)
		await rows.nth(1).click()
		const detail = main.getByTestId('step-detail')
		await expect(detail).toHaveCount(1)
		await expect(detail).toContainText('[REDACTED]')
		await expect(detail).toContainText('mapping blew up')
		await expect(detail).not.toContainText('alpha')

		// A second click collapses it again.
		await rows.nth(1).click()
		await expect(main.getByTestId('step-detail')).toHaveCount(0)
	})

	test('replay runs a dry-run preview first and a forced replay needs its own confirmation, which can be cancelled', async ({
		page,
	}) => {
		const main = await openTrace(page, await seedTrace())

		// No forced action is offered before a preview exists.
		await expect(main.getByRole('button', { name: /Force replay/ })).toHaveCount(
			0,
		)

		const replays: boolean[] = []
		page.on('request', (r) => {
			if (
				r.method() === 'POST'
				&& /\/execution-traces\/[^/]+\/replay/.test(r.url())
			) {
				replays.push(Boolean(r.postDataJSON()?.force))
			}
		})

		await main.getByRole('button', { name: 'Replay (dry-run preview)' }).click()
		await expect(main.getByTestId('replay-preview-notice')).toContainText(
			'No writes were performed',
		)
		expect(replays).toEqual([false])

		// The force action only asks for confirmation; nothing is sent yet.
		await main.getByRole('button', { name: 'Force replay (real write)' }).click()
		await expect(main.getByTestId('force-confirm-notice')).toContainText(
			'REAL write',
		)
		expect(replays).toEqual([false])

		// Cancel returns to the preview without a forced request.
		await main.getByRole('button', { name: 'Cancel' }).click()
		await expect(main.getByTestId('force-confirm-notice')).toHaveCount(0)
		await expect(
			main.getByRole('button', { name: 'Force replay (real write)' }),
		).toBeVisible()
		expect(replays).toEqual([false])

		// Confirming sends the one forced request.
		await main.getByRole('button', { name: 'Force replay (real write)' }).click()
		await main.getByTestId('confirm-force-replay').click()
		await expect.poll(() => replays).toEqual([false, true])
		await expect(main.getByTestId('force-confirm-notice')).toHaveCount(0)
	})

	test('a trace that does not exist says so instead of an empty timeline', async ({
		page,
	}) => {
		const root = await resolveAppRoot(page)
		await page.goto(`${root}/traces/${uuid()}`, {
			waitUntil: 'domcontentloaded',
		})
		await expect(
			page.getByRole('main').getByText('Trace not found'),
		).toBeVisible({ timeout: 30_000 })
		await expect(page.getByTestId('trace-timeline')).toHaveCount(0)
	})

	test('the Traces list entry-point filter is a labelled select and narrows the list', async ({
		page,
	}) => {
		const endpointId = await seedTrace({
			entryPoint: 'endpoint',
			status: 'success',
			error: null,
		})
		const jobId = await seedTrace({
			entryPoint: 'job',
			status: 'success',
			error: null,
		})
		const root = await resolveAppRoot(page)
		await page.goto(`${root}/traces`, { waitUntil: 'domcontentloaded' })
		const main = page.getByRole('main')
		const filter = main.getByRole('combobox', { name: 'Entry point' })
		await expect(filter).toBeVisible({ timeout: 30_000 })

		await filter.click()
		await page.getByRole('option', { name: 'Job' }).click()
		await expect(main.getByText('job', { exact: true }).first()).toBeVisible()
		await expect(main.getByText('endpoint', { exact: true })).toHaveCount(0)
		expect(endpointId).not.toEqual(jobId)
	})
})
