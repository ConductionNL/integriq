/**
 * SPDX-FileCopyrightText: 2026 Conduction / Integriq Contributors
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Unit tests for the manifest row-action handlers (src/handlers/actionHandlers.js):
 *   • the modal-opening handlers emit the right event on the shared bus, and
 *     fire no request or toast of their own — the modal owns both;
 *   • viewLogsHandler maps actionId → destination route + query param.
 *
 * Every handler in this file now opens a modal or navigates rather than
 * POSTing directly — the four run/test handlers moved to the modal bus
 * (REQ-SHELLUI-004): they used to POST and toast, and now open
 * RunActionModal, which owns the request. `runFlowHandler` is back in that
 * shape: the Flows table's "Force run" (nextcloud-vue's `flows` source) names
 * it, and it opens RunActionModal on `openregister-flow/run` rather than
 * POSTing and toasting as the handler removed 2026-08-16 did.
 *
 * @nextcloud/axios + @nextcloud/dialogs are still mocked (kept for the
 * "fires no request and no toast" assertions below) even though nothing
 * here calls them directly; @nextcloud/router + @nextcloud/l10n are
 * aliased to deterministic stubs in vitest.config.js.
 */

import { readFileSync } from 'node:fs'
import { join } from 'node:path'
import { beforeEach, describe, expect, it, vi } from 'vitest'

const post = vi.fn()
vi.mock('@nextcloud/axios', () => ({ default: { post: (...a) => post(...a) } }))

const showSuccess = vi.fn()
const showError = vi.fn()
vi.mock('@nextcloud/dialogs', () => ({
	showSuccess: (...a) => showSuccess(...a),
	showError: (...a) => showError(...a),
}))

const held = vi.hoisted(() => ({
	releaseHeldMessage: vi.fn(),
	withdrawHeldMessage: vi.fn(),
}))
vi.mock('../../src/handlers/heldMessage.js', () => held)

import {
	addEndpointRuleHandler,
	openBankConnectHandler,
	openFlowRunHandler,
	openFlowRunLogHandler,
	openOpenApiImportHandler,
	releaseHeldMessageHandler,
	runFlowHandler,
	runJobHandler,
	runSynchronizationHandler,
	setSourceResidencyHandler,
	testJobHandler,
	testMappingModalHandler,
	testSourceHandler,
	testSynchronizationHandler,
	viewLogsHandler,
	withdrawHeldMessageHandler,
} from '../../src/handlers/actionHandlers.js'
import {
	EVENT_OPEN_ADD_ENDPOINT_RULE,
	EVENT_OPEN_BANK_CONNECT,
	EVENT_OPEN_OPENAPI_IMPORT,
	EVENT_OPEN_RUN_ACTION,
	EVENT_OPEN_SOURCE_RESIDENCY,
	EVENT_OPEN_TEST_MAPPING,
	EVENT_OPEN_TEST_SOURCE,
	modalBus,
} from '../../src/handlers/modalBus.js'
import { setRouter } from '../../src/handlers/routerRef.js'

beforeEach(() => {
	post.mockReset()
	showSuccess.mockReset()
	showError.mockReset()
})

describe('POST action handlers — endpoint + success toast', () => {
	it('testSourceHandler opens the Test-connection modal (emits EVENT_OPEN_TEST_SOURCE), no POST', () => {
		const spy = vi.fn()
		// mitt (ADR-066): `.on`/`.off` replace the former Vue-2 `$on`/`$off`.
		modalBus.on(EVENT_OPEN_TEST_SOURCE, spy)
		const item = { id: 7, uuid: 'u-7', name: 'my-source' }
		testSourceHandler({ item })
		modalBus.off(EVENT_OPEN_TEST_SOURCE, spy)
		// The handler now hands the whole source to the modal (which resolves id/uuid and
		// runs the request interactively) rather than firing a blind POST + toast.
		expect(spy).toHaveBeenCalledTimes(1)
		expect(spy).toHaveBeenCalledWith({ source: item })
		expect(post).not.toHaveBeenCalled()
		expect(showSuccess).not.toHaveBeenCalled()
	})
})

describe('run/test handlers — open the shared run modal instead of posting', () => {
	/**
	 * Capture one emission on the run-action bus event.
	 *
	 * @param {Function} run The handler invocation to observe.
	 * @return {object|undefined} The emitted payload.
	 */
	function captureRunAction(run) {
		const spy = vi.fn()
		modalBus.on(EVENT_OPEN_RUN_ACTION, spy)
		run()
		modalBus.off(EVENT_OPEN_RUN_ACTION, spy)
		expect(spy).toHaveBeenCalledTimes(1)
		return spy.mock.calls[0][0]
	}

	it.each([
		[
			'runSynchronizationHandler',
			runSynchronizationHandler,
			'synchronization',
			'run',
		],
		[
			'testSynchronizationHandler',
			testSynchronizationHandler,
			'synchronization',
			'test',
		],
		['runJobHandler', runJobHandler, 'job', 'run'],
		['testJobHandler', testJobHandler, 'job', 'test'],
		['runFlowHandler', runFlowHandler, 'openregister-flow', 'run'],
	])('%s emits open-run-action for %s/%s', (_name, handler, target, mode) => {
		const item = { id: 9, name: 'row' }
		const payload = captureRunAction(() => handler({ item }))
		expect(payload).toEqual({ target, mode, item })
	})

	it('fires no request and no toast — the modal owns both', () => {
		runSynchronizationHandler({ item: { id: 9 } })
		testSynchronizationHandler({ item: { id: 9 } })
		runJobHandler({ item: { id: 3 } })
		testJobHandler({ item: { id: 3 } })
		runFlowHandler({ item: { id: 'f-1' } })
		expect(post).not.toHaveBeenCalled()
		expect(showSuccess).not.toHaveBeenCalled()
		expect(showError).not.toHaveBeenCalled()
	})

	it('passes the whole row through, so the modal can read syncMode for the force-deletion guard', () => {
		const item = { id: 9, name: 'row', syncMode: 'incremental' }
		const payload = captureRunAction(() => runSynchronizationHandler({ item }))
		expect(payload.item.syncMode).toBe('incremental')
	})
})

describe('the Flows table "Force run" row action', () => {
	it("is registered under the name nextcloud-vue's flows source asks for", () => {
		// CnIndexPage hides a source action whose handler name the app has not
		// registered, so without this entry the action never shows. Read as
		// source: importing registry.js pulls in every lazy component.
		const registry = readFileSync(
			join(__dirname, '..', '..', 'src/registry.js'),
			'utf8',
		)
		const exported = registry.slice(registry.indexOf('export default {'))
		expect(exported).toMatch(/^\trunFlowHandler,$/m)
	})
})

describe('modal-opening handlers', () => {
	it('testMappingModalHandler emits open-test-mapping with the mapping', () => {
		const spy = vi.fn()
		// mitt (ADR-066): `.on` replaces the former Vue-2 `$once`; the handler
		// receives the emit payload as its single argument. Detach after to keep
		// tests isolated.
		modalBus.on(EVENT_OPEN_TEST_MAPPING, spy)
		testMappingModalHandler({ item: { id: 'm1' } })
		modalBus.off(EVENT_OPEN_TEST_MAPPING, spy)
		expect(spy).toHaveBeenCalledWith({ mapping: { id: 'm1' } })
	})

	it('addEndpointRuleHandler emits open-add-endpoint-rule with the endpoint', () => {
		const spy = vi.fn()
		modalBus.on(EVENT_OPEN_ADD_ENDPOINT_RULE, spy)
		addEndpointRuleHandler({ item: { id: 'e1' } })
		modalBus.off(EVENT_OPEN_ADD_ENDPOINT_RULE, spy)
		expect(spy).toHaveBeenCalledWith({ endpoint: { id: 'e1' } })
	})
})

describe('viewLogsHandler — actionId → route + query', () => {
	it('pushes the mapped route with the parent id as a query param', () => {
		const push = vi.fn().mockResolvedValue()
		setRouter({ push })
		viewLogsHandler({ actionId: 'view-source-logs', item: { id: 42 } })
		expect(push).toHaveBeenCalledWith({
			name: 'SourceLogs',
			query: { source: 42 },
		})
	})

	it('maps each filterable actionId to its destination route and field', () => {
		const cases = [
			// Each param must name a field the log rows are actually WRITTEN
			// with — `jobId` (JobService::saveJobLog), `endpoint`
			// (EndpointService::recordInboundCallLog) — or the destination page
			// applies a filter that matches nothing and renders empty.
			['view-endpoint-logs', 'EndpointLogs', 'endpoint'],
			['view-job-logs', 'JobLogs', 'jobId'],
			[
				'view-synchronization-logs',
				'SynchronizationLogs',
				'synchronizationId',
			],
		]
		for (const [actionId, route, param] of cases) {
			const push = vi.fn().mockResolvedValue()
			setRouter({ push })
			viewLogsHandler({ actionId, item: { id: 5 } })
			expect(push).toHaveBeenCalledWith({ name: route, query: { [param]: 5 } })
		}
	})

	it('navigates UNFILTERED where the log rows carry no field to scope by', () => {
		// call_log declares no event property, so filtering on one would land
		// the user on a guaranteed-empty table — worse than showing everything.
		const push = vi.fn().mockResolvedValue()
		setRouter({ push })
		viewLogsHandler({ actionId: 'view-cloud-event-logs', item: { id: 5 } })
		expect(push).toHaveBeenCalledWith({ name: 'CloudEventLogs' })
	})

	it('reaches the unfiltered page even from a row that carries no id', () => {
		// An unfiltered target never reads the id, so requiring one gated the
		// navigation on a value it had no use for.
		const push = vi.fn().mockResolvedValue()
		setRouter({ push })
		viewLogsHandler({ actionId: 'view-cloud-event-logs', item: {} })
		expect(push).toHaveBeenCalledWith({ name: 'CloudEventLogs' })
	})

	it('still no-ops on a SCOPED target when the row carries no id', () => {
		// The missing-id guard has to survive being moved past the unfiltered
		// branch — a scoped target with no id would filter on `undefined`.
		const push = vi.fn()
		setRouter({ push })
		viewLogsHandler({ actionId: 'view-job-logs', item: {} })
		expect(push).not.toHaveBeenCalled()
	})

	it('no-ops on an unknown actionId', () => {
		const push = vi.fn()
		setRouter({ push })
		viewLogsHandler({ actionId: 'view-unknown-logs', item: { id: 1 } })
		expect(push).not.toHaveBeenCalled()
	})

	it('no-ops (no throw) when the router was never set', () => {
		setRouter(null)
		expect(() =>
			viewLogsHandler({ actionId: 'view-job-logs', item: { id: 1 } }),
		).not.toThrow()
	})
})

describe('flow run row actions', () => {
	it("opens a run on its flow's canvas", () => {
		const push = vi.fn().mockResolvedValue()
		setRouter({ push })
		openFlowRunHandler({
			item: { id: 'run-1', uuid: 'run-1', flowId: 'flow-a' },
		})
		expect(push).toHaveBeenCalledWith({
			path: '/flows/flow-a',
			query: { run: 'run-1' },
		})
	})

	it('does not navigate for a row without its flow', () => {
		const push = vi.fn().mockResolvedValue()
		setRouter({ push })
		openFlowRunHandler({ item: { uuid: 'run-1' } })
		expect(push).not.toHaveBeenCalled()
	})

	it("opens the run log on OpenRegister's run page", () => {
		const assign = vi.fn()
		vi.stubGlobal('window', { location: { assign } })
		openFlowRunLogHandler({ item: { uuid: 'run-1' } })
		expect(assign).toHaveBeenCalledWith(
			expect.stringContaining('/apps/openregister/flow-runs/run-1'),
		)
		vi.unstubAllGlobals()
	})

	it('warns when the canvas cannot be opened, but not for a duplicate navigation', async () => {
		const warn = vi.spyOn(console, 'warn').mockImplementation(() => {})
		const push = vi
			.fn()
			.mockRejectedValueOnce({ name: 'NavigationDuplicated' })
			.mockRejectedValueOnce(new Error('blocked'))
		setRouter({ push })
		const item = { uuid: 'run-1', flowId: 'flow-a' }

		openFlowRunHandler({ item })
		await Promise.resolve()
		await Promise.resolve()
		expect(warn).not.toHaveBeenCalled()

		openFlowRunHandler({ item })
		await Promise.resolve()
		await Promise.resolve()
		expect(warn).toHaveBeenCalledWith(
			'[integriq] openFlowRunHandler navigation failed',
			expect.any(Error),
		)
		warn.mockRestore()
	})

	it('opens no run log for a row without a run id', () => {
		const warn = vi.spyOn(console, 'warn').mockImplementation(() => {})
		const assign = vi.fn()
		vi.stubGlobal('window', { location: { assign } })

		openFlowRunLogHandler({ item: {} })

		expect(assign).not.toHaveBeenCalled()
		expect(warn).toHaveBeenCalledWith(
			'[integriq] openFlowRunLogHandler: no run uuid on row',
		)
		vi.unstubAllGlobals()
		warn.mockRestore()
	})
})

describe('modal and held-message row actions', () => {
	it.each([
		['bank connect', openBankConnectHandler, EVENT_OPEN_BANK_CONNECT, {}],
		['OpenAPI import', openOpenApiImportHandler, EVENT_OPEN_OPENAPI_IMPORT, {}],
	])('opens the %s dialog on the modal bus', (_, handler, event, payload) => {
		const spy = vi.fn()
		modalBus.on(event, spy)
		handler()
		modalBus.off(event, spy)
		expect(spy).toHaveBeenCalledWith(payload)
	})

	it('opens the residency dialog on the picked source', () => {
		const spy = vi.fn()
		const source = { id: 'src-1' }
		modalBus.on(EVENT_OPEN_SOURCE_RESIDENCY, spy)
		setSourceResidencyHandler({ item: source })
		modalBus.off(EVENT_OPEN_SOURCE_RESIDENCY, spy)
		expect(spy).toHaveBeenCalledWith({ source })
	})

	it('releases and withdraws a held message and returns the answer', async () => {
		const item = { id: 'held-1' }
		held.releaseHeldMessage.mockResolvedValue({ status: 'sent' })
		held.withdrawHeldMessage.mockResolvedValue({ status: 'withdrawn' })

		expect(await releaseHeldMessageHandler({ item })).toEqual({
			status: 'sent',
		})
		expect(await withdrawHeldMessageHandler({ item })).toEqual({
			status: 'withdrawn',
		})
		expect(held.releaseHeldMessage).toHaveBeenCalledWith(item)
		expect(held.withdrawHeldMessage).toHaveBeenCalledWith(item)
	})
})
