/*!
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * The TraceDetail page is manifest config over the shared detail page type,
 * not a hand-written view. This pins where every function the old page offered
 * is reachable now: the trace facts and error, the step timeline widget, the
 * dry-run replay, the confirmed forced replay, and the trace a replay opens.
 *
 * @spec openspec/changes/declarative-pages-g2-trace-detail/specs/declarative-pages/spec.md
 */

import { readFileSync } from 'node:fs'
import { resolve } from 'node:path'
import { describe, expect, it } from 'vitest'

const manifest = JSON.parse(
	readFileSync(resolve(__dirname, '../../src/manifest.json'), 'utf8'),
)
const detail = manifest.pages.find((page) => page.id === 'TraceDetail')
const action = (id) => detail.config.headerActions.find((a) => a.id === id)

describe('the TraceDetail page', () => {
	it('is a detail page over the execution trace endpoint, not a custom page', () => {
		expect(detail.route).toBe('/traces/:id')
		expect(detail.type).toBe('detail')
		expect(detail.component).toBeUndefined()
		expect(detail.config.entitySource).toBe('endpoint')
		expect(detail.config.sourceConfig.url).toBe(
			'/apps/integriq/api/execution-traces/{id}',
		)
	})

	it('is opened by a row of the Traces list', () => {
		const traces = manifest.pages.find((page) => page.id === 'Traces')
		expect(traces.config.rowRoute).toBe('TraceDetail')
	})

	it('runs a dry-run replay first, which writes nothing and opens the preview trace', () => {
		expect(action('replay-preview')).toMatchObject({
			type: 'api-call',
			method: 'POST',
			url: '/apps/integriq/api/execution-traces/@objectId/replay',
			payload: { force: false },
			onSuccessRoute: { name: 'TraceDetail', idField: 'traceId' },
		})
		expect(action('replay-preview').confirm).toBeUndefined()
	})

	it('offers no dry run on a job trace, which has none', () => {
		expect(action('replay-preview').visibleWhen).toEqual({
			field: 'entryPoint',
			op: 'neq',
			value: 'job',
		})
	})

	it('needs a confirmation before a forced replay is sent', () => {
		expect(action('replay-force')).toMatchObject({
			type: 'api-call',
			method: 'POST',
			url: '/apps/integriq/api/execution-traces/@objectId/replay',
			payload: { force: true },
			confirm: true,
			variant: 'error',
		})
	})

	it('draws the step timeline and Save as test case through the TraceSteps widget', () => {
		expect(detail.config.bodyWidgets).toEqual([
			expect.objectContaining({
				component: 'TraceSteps',
				props: { traceId: '@object.traceId', steps: '@object.steps' },
			}),
		])
	})

	it('shows the fields, the error and a link to the trace a replay came from', () => {
		const facts = detail.config.widgets.find((widget) => widget.id === 'facts')
		const paths = facts.content.fields.map((field) => field.path)
		expect(paths).toEqual([
			'status',
			'entryPoint',
			'entryPointId',
			'startedAt',
			'finishedAt',
			'durationMs',
			'error.message',
			'replayOf',
		])
		expect(facts.content.fields.find((f) => f.path === 'replayOf').route).toBe(
			'TraceDetail',
		)
	})

	it('places every widget in the layout', () => {
		const placed = detail.config.layout.map((cell) => cell.widgetId)
		expect(placed).toEqual(detail.config.widgets.map((widget) => widget.id))
	})
})
