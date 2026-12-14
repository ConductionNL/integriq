/*
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Spec coverage: openspec/specs/execution-trace/spec.md
 * (REQ-007, an operator inspects a failed trace's ordered step timeline: each
 * step's type, duration and status, and expanding a step reveals its redacted
 * input/output).
 *
 * One failed execution_trace with three steps is seeded through OpenRegister's
 * object API as admin; its traceId is unique to the run.
 */

import type { ApiClient } from './workflows/_fixture.ts'

import { expect, test } from '@playwright/test'
import { randomUUID } from 'crypto'
import { APP_BASE } from './spec-coverage/_helpers.ts'
import { createObject, makeApiClient, makeRunId } from './workflows/_fixture.ts'

const RUN = makeRunId()
const TRACE_ID = randomUUID()
const STEPS = [
	{ order: 1, type: 'rule', name: `e2e-auth-rule-${RUN}`, status: 'success', durationMs: 4, input: { header: 'Authorization' }, output: { token: '***REDACTED***' } },
	{ order: 2, type: 'mapping', name: `e2e-mapping-${RUN}`, status: 'success', durationMs: 17, input: { naam: 'Jansen' }, output: { name: 'Jansen' } },
	{ order: 3, type: 'call', name: `e2e-call-${RUN}`, status: 'failed', durationMs: 311, input: { url: 'https://example.invalid/zaken' }, output: { statusCode: 502 } },
]

let api: ApiClient
let objectId = ''

test.beforeAll(async ({ browser, baseURL }) => {
	api = await makeApiClient(browser, baseURL!)
	const now = new Date().toISOString()
	const trace = await createObject(api, 'execution_trace', {
		traceId: TRACE_ID,
		entryPoint: 'sync',
		entryPointId: `e2e-timeline-${RUN}`,
		status: 'failed',
		triggeredBy: 'manual',
		startedAt: now,
		finishedAt: now,
		durationMs: 332,
		steps: STEPS,
	})
	// The detail route is keyed on the object id, not the traceId.
	objectId = trace['@self']?.id ?? trace.id
	expect(objectId).toBeTruthy()
})

test.afterAll(async () => {
	await api?.dispose()
})

test.describe('execution-trace: the trace detail timeline', () => {
	// @e2e execution-trace::operator-inspects-a-trace-s-step-timeline
	test('a failed trace shows its ordered steps, each expandable to its input and output', async ({ page }) => {
		await page.goto(`${APP_BASE}/traces/${objectId}`)
		const timeline = page.getByTestId('trace-timeline')
		await expect(timeline).toBeVisible({ timeout: 30_000 })

		const rows = timeline.locator('li > button')
		await expect(rows).toHaveCount(STEPS.length)
		for (const [i, step] of STEPS.entries()) {
			const row = rows.nth(i)
			await expect(row).toContainText(step.type)
			await expect(row).toContainText(step.name)
			await expect(row).toContainText(step.status)
			await expect(row).toContainText(`${step.durationMs} ms`)
		}

		// Nothing is expanded until a step is opened.
		await expect(timeline.getByTestId('step-detail')).toHaveCount(0)
		await rows.nth(2).click()
		await expect(rows.nth(2)).toHaveAttribute('aria-expanded', 'true')
		const detail = timeline.getByTestId('step-detail')
		await expect(detail).toHaveCount(1)
		await expect(detail).toContainText('https://example.invalid/zaken')
		await expect(detail).toContainText('502')

		// The redacted snapshot is shown as stored, not resolved.
		await rows.nth(0).click()
		await expect(timeline.getByTestId('step-detail')).toHaveCount(2)
		await expect(timeline.getByTestId('step-detail').first()).toContainText('***REDACTED***')
	})
})
