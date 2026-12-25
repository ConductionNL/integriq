// @vitest-environment jsdom

/*!
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * A source shows its pulls per day and restarts a failed pull with one click
 * (observability-connection-run-summary tasks 2 and 3, REQ-CRUN-002 and
 * REQ-CRUN-003). These mount the real widget with the section context
 * CnDetailPage provides, call the real row-action handler, and read the real
 * manifest, and assert the requests sent and what is shown.
 *
 * @spec openspec/specs/connection-run-monitoring/spec.md#requirement-a-source-shows-its-pulls-per-day-req-crun-002
 * @spec openspec/specs/connection-run-monitoring/spec.md#requirement-a-failed-pull-restarts-with-one-click-req-crun-003
 */

import { resolveQueryFilters } from '@conduction/nextcloud-vue/src/utils/routeFilters.js'
import { evaluateVisibleWhenLocal } from '@conduction/nextcloud-vue/src/utils/visibleWhen.js'
import { flushPromises, mount } from '@vue/test-utils'
import { readFileSync } from 'node:fs'
import { join } from 'node:path'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import SourceRunSummaryWidget from '@/components/SourceRunSummaryWidget.vue'
import ConnectionAlertSettings from '@/views/admin/ConnectionAlertSettings.vue'
import { rerunFailedRunHandler } from '@/handlers/actionHandlers.js'
import { modalBus } from '@/handlers/modalBus.js'
import { setRouter } from '@/handlers/routerRef.js'

const { get, post, put, showSuccess, showError } = vi.hoisted(() => ({
	get: vi.fn(),
	post: vi.fn(),
	put: vi.fn(),
	showSuccess: vi.fn(),
	showError: vi.fn(),
}))
vi.mock('@nextcloud/axios', () => ({ default: { get, post, put } }))
vi.mock('@nextcloud/dialogs', () => ({ showSuccess, showError }))

vi.mock('@nextcloud/vue', async () => {
	const { defineComponent, h } = await import('vue')
	return {
		NcButton: defineComponent({
			name: 'NcButton',
			props: ['variant', 'disabled'],
			emits: ['click'],
			render() {
				return h(
					'button',
					{ disabled: this.disabled, onClick: () => this.$emit('click') },
					this.$slots.default?.(),
				)
			},
		}),
		NcTextField: defineComponent({
			name: 'NcTextField',
			props: ['modelValue', 'label'],
			emits: ['update:modelValue'],
			render() {
				return h('input', {
					value: this.modelValue,
					'aria-label': this.label,
					onInput: (event) =>
						this.$emit('update:modelValue', event.target.value),
				})
			},
		}),
	}
})

const manifest = JSON.parse(
	readFileSync(join(__dirname, '../../src/manifest.json'), 'utf8'),
)

const runSchema = JSON.parse(
	readFileSync(
		join(__dirname, '../../lib/Settings/register.d/sync-run-progress.json'),
		'utf8',
	),
)

/**
 * Seven days, two runs a day, two of them failed.
 *
 * @return {object} the route's answer
 */
function aWeek() {
	const days = []
	for (let i = 0; i < 7; i++) {
		days.push({
			date: `2026-09-${String(28 - i).padStart(2, '0')}`,
			runs: 2,
			succeeded: i === 1 || i === 4 ? 1 : 2,
			failed: i === 1 || i === 4 ? 1 : 0,
			found: 15,
			created: 3,
			updated: 3,
			invalid: 1,
		})
	}
	return {
		sourceId: 'src-kvk',
		days,
		runs: [
			{
				id: 'run-2',
				synchronizationId: 'sync-1',
				status: 'failed',
				triggeredBy: 'cron',
				startedAt: '2026-09-27T02:00:00+02:00',
				found: 5,
				created: 1,
				updated: 0,
				invalid: 1,
				message: 'Source answered 500',
			},
			{
				id: 'run-1',
				synchronizationId: 'sync-1',
				status: 'success',
				triggeredBy: 'cron',
				startedAt: '2026-09-27T14:00:00+02:00',
				found: 10,
				created: 2,
				updated: 3,
				invalid: 0,
			},
		],
	}
}

/**
 * Mount the widget over the KVK source.
 *
 * @return {object} the wrapper
 */
function mountWidget() {
	return mount(SourceRunSummaryWidget, {
		global: {
			provide: {
				cnSectionContext: {
					value: { objectId: 'src-kvk', object: { name: 'KVK' } },
				},
			},
		},
	})
}

describe('the pulls per day on the source page', () => {
	beforeEach(() => {
		get.mockReset()
		post.mockReset()
		showSuccess.mockReset()
		showError.mockReset()
		get.mockResolvedValue({ data: aWeek() })
	})

	it('shows seven rows whose runs add up to fourteen and whose failures add up to two', async () => {
		const wrapper = mountWidget()
		await flushPromises()

		expect(get).toHaveBeenCalledWith(
			'/index.php/apps/integriq/api/sources/src-kvk/run-summary',
		)
		const rows = wrapper.findAll('[data-testid="run-summary-days"] tbody tr')
		expect(rows).toHaveLength(7)
		const runs = rows.map((row) => Number(row.find('[data-col="runs"]').text()))
		const failed = rows.map((row) =>
			Number(row.find('[data-col="failed"]').text()),
		)
		expect(runs.reduce((a, b) => a + b, 0)).toBe(14)
		expect(failed.reduce((a, b) => a + b, 0)).toBe(2)
	})

	it('lists the source runs and offers Run again only on the failed one', async () => {
		const wrapper = mountWidget()
		await flushPromises()

		const rows = wrapper.findAll('[data-testid="run-summary-runs"] tbody tr')
		expect(rows).toHaveLength(2)
		expect(rows[0].find('[data-testid="run-again"]').exists()).toBe(true)
		expect(rows[1].find('[data-testid="run-again"]').exists()).toBe(false)
	})

	it('restarts the failed run with one POST, no dialog, and reads the summary again', async () => {
		const opened = vi.fn()
		modalBus.on('*', opened)
		post.mockResolvedValue({ data: { runId: 'run-3' } })
		const wrapper = mountWidget()
		await flushPromises()

		await wrapper.find('[data-testid="run-again"]').trigger('click')
		await flushPromises()

		expect(post).toHaveBeenCalledTimes(1)
		expect(post).toHaveBeenCalledWith(
			'/index.php/apps/integriq/api/synchronizations/sync-1/run',
			{ triggeredBy: 'rerun' },
		)
		expect(opened).not.toHaveBeenCalled()
		expect(showSuccess).toHaveBeenCalledTimes(1)
		expect(get).toHaveBeenCalledTimes(2)
		modalBus.off('*', opened)
	})

	it('says so when the summary cannot be read', async () => {
		get.mockRejectedValue({
			response: { data: { error: 'Action requires admin rights' } },
		})
		const wrapper = mountWidget()
		await flushPromises()

		expect(wrapper.find('[role="alert"]').text()).toContain(
			'Action requires admin rights',
		)
	})
})

describe('Run again as a row action', () => {
	beforeEach(() => {
		post.mockReset()
		showSuccess.mockReset()
		showError.mockReset()
	})

	it('posts the run once with triggeredBy rerun and the notice opens the new run', async () => {
		const push = vi.fn(() => Promise.resolve())
		setRouter({ push })
		post.mockResolvedValue({ data: { runId: 'run-3' } })

		await rerunFailedRunHandler({
			actionId: 'run-again',
			item: { id: 'run-2', synchronizationId: 'sync-1', status: 'failed' },
		})

		expect(post).toHaveBeenCalledTimes(1)
		expect(post.mock.calls[0][1]).toEqual({ triggeredBy: 'rerun' })
		expect(showSuccess).toHaveBeenCalledTimes(1)
		const options = showSuccess.mock.calls[0][1]
		options.onClick()
		expect(push).toHaveBeenCalledWith({
			name: 'SynchronizationRuns',
			query: { uuid: 'run-3' },
		})
	})

	it('lands on a runs page narrowed to the new run', async () => {
		// The runs page is a self-fetching index: every query key that does not
		// start with an underscore goes to OpenRegister as a filter. OpenRegister
		// reads `uuid` as the record's own id (metadataFields in
		// openregister lib/Service/Object/SearchQueryHandler.php) and treats any
		// other key as a schema property, ignoring one the schema lacks. So the
		// notice must only send keys OpenRegister can narrow on, or the page
		// opens on every run.
		const push = vi.fn(() => Promise.resolve())
		setRouter({ push })
		post.mockResolvedValue({ data: { runId: 'run-3' } })

		await rerunFailedRunHandler({
			item: { synchronizationId: 'sync-1', status: 'failed' },
		})
		showSuccess.mock.calls[0][1].onClick()

		const { query, name } = push.mock.calls[0][0]
		const page = manifest.pages.find((p) => p.route && p.id === name)
		expect(page.config.schema).toBe('synchronization_run')
		const filters = resolveQueryFilters(query, {})
		expect(filters).toEqual({ uuid: 'run-3' })
		const openRegisterMetadata = ['uuid']
		const properties = Object.keys(
			runSchema.components.schemas.synchronization_run.properties,
		)
		for (const key of Object.keys(filters)) {
			expect(
				openRegisterMetadata.includes(key) || properties.includes(key),
			).toBe(true)
		}
	})

	it('reports the refusal and starts nothing else', async () => {
		post.mockRejectedValue({
			response: { data: { error: 'Action requires admin rights' } },
		})

		await rerunFailedRunHandler({
			item: { synchronizationId: 'sync-1', status: 'failed' },
		})

		expect(showError).toHaveBeenCalledWith(
			expect.stringContaining('Action requires admin rights'),
		)
		expect(showSuccess).not.toHaveBeenCalled()
	})

	it('is offered on a failed run and not on a successful one', () => {
		const page = manifest.pages.find((p) => p.id === 'SynchronizationRuns')
		const action = page.config.actions.find((a) => a.id === 'run-again')
		expect(action.handler).toBe('rerunFailedRunHandler')
		expect(
			evaluateVisibleWhenLocal(action.visibleWhen, { status: 'failed' }),
		).toBe(true)
		expect(
			evaluateVisibleWhenLocal(action.visibleWhen, { status: 'success' }),
		).toBe(false)
	})

	it('the source page mounts the pulls per day widget', () => {
		const page = manifest.pages.find((p) => p.id === 'SourceDetail')
		const widget = page.config.bodyWidgets.find(
			(w) => w.component === 'SourceRunSummaryWidget',
		)
		expect(widget).toBeTruthy()
	})
})

describe('the connection alerts page', () => {
	it('lists the alerts with their state under Operations', async () => {
		const { buildManifest } =
			await import('@conduction/nextcloud-vue/src/utils/buildManifest.js')
		const read = (relative) =>
			JSON.parse(readFileSync(join(__dirname, '../..', relative), 'utf8'))
		const merged = buildManifest(
			read('src/manifest.json'),
			[read('src/manifest.d/observability-connection-run-summary.json')],
			read('src/menu-layout.json'),
		)
		const page = merged.pages.find(
			(candidate) => candidate.id === 'ConnectionAlerts',
		)
		expect(page.config.schema).toBe('connection_alert')
		const keys = page.config.columns.map((column) => column.key)
		expect(keys).toEqual(
			expect.arrayContaining([
				'subjectName',
				'rule',
				'count',
				'threshold',
				'state',
			]),
		)
		const state = page.config.columns.find((column) => column.key === 'state')
		expect(state.widgetProps.colorMap.open).toBe('error')
		const operations = merged.menu.find((item) => item.id === 'OperationsGroup')
		expect(operations.children.map((child) => child.id)).toContain(
			'ConnectionAlerts',
		)
	})
})

describe('the group that hears about connection alerts', () => {
	beforeEach(() => {
		get.mockReset()
		put.mockReset()
	})

	it('shows the admin group while no other group is named', async () => {
		get.mockResolvedValue({ data: { group: 'admin' } })
		const wrapper = mount(ConnectionAlertSettings)
		await flushPromises()

		expect(get).toHaveBeenCalledWith(
			'/index.php/apps/integriq/api/admin/connection-alert-group',
		)
		expect(wrapper.find('input').element.value).toBe('admin')
		expect(
			wrapper
				.find('[data-testid="admin-connection-alert-group-none"]')
				.exists(),
		).toBe(false)
		expect(wrapper.text()).not.toContain('nobody is notified')
	})

	it('saves the group an administrator names', async () => {
		get.mockResolvedValue({ data: { group: '' } })
		put.mockResolvedValue({ data: { group: 'koppelbeheer' } })
		const wrapper = mount(ConnectionAlertSettings)
		await flushPromises()

		await wrapper.find('input').setValue('koppelbeheer ')
		await wrapper
			.find('[data-testid="admin-connection-alert-group-save"]')
			.trigger('click')
		await flushPromises()

		expect(put).toHaveBeenCalledWith(
			'/index.php/apps/integriq/api/admin/connection-alert-group',
			{ group: 'koppelbeheer' },
		)
		expect(wrapper.find('input').element.value).toBe('koppelbeheer')
	})

	it('shows the refusal of a group that does not exist', async () => {
		get.mockResolvedValue({ data: { group: '' } })
		put.mockRejectedValue({
			response: {
				data: { error: 'There is no group called openconnector-ops.' },
			},
		})
		const wrapper = mount(ConnectionAlertSettings)
		await flushPromises()

		await wrapper.find('input').setValue('openconnector-ops')
		await wrapper
			.find('[data-testid="admin-connection-alert-group-save"]')
			.trigger('click')
		await flushPromises()

		expect(wrapper.find('[role="alert"]').text()).toContain('openconnector-ops')
	})
})
