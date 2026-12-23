// @vitest-environment jsdom

/*!
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * The issue-tracker sync screen (issue-tracker-sync, task 5.1): the form
 * helpers turn the stored configuration into rows and back without losing
 * the keys the screen does not edit, and the page shows the last run with its
 * counts, the conflict with both values and the unmapped login, and saves.
 *
 * @spec openspec/changes/archive/2026-12-20-issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-the-sync-has-an-admin-screen-drawn-first-req-its-009
 */

import { enableAutoUnmount, flushPromises, mount } from '@vue/test-utils'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import IssueTrackerSyncSettings from '@/views/admin/IssueTrackerSyncSettings.vue'
import {
	configurationFrom,
	formFrom,
	fromRows,
	fromStatusRows,
	repositoriesFrom,
	runRows,
	statusRows,
	toRows,
} from '@/views/admin/issueSyncForm.js'

const { get, put } = vi.hoisted(() => ({ get: vi.fn(), put: vi.fn() }))
vi.mock('@nextcloud/axios', () => ({ default: { get, put } }))
vi.mock('@nextcloud/router', () => ({ generateUrl: (url) => url }))

vi.mock('@nextcloud/vue', async () => {
	const { defineComponent, h } = await import('vue')
	const stub = (name, props = []) =>
		defineComponent({
			name,
			props,
			emits: ['click', 'update:modelValue'],
			render() {
				return h(
					'div',
					{ class: name, onClick: () => this.$emit('click') },
					[this.$slots.icon?.(), this.$slots.default?.()],
				)
			},
		})
	return {
		NcButton: stub('NcButton', ['variant', 'disabled']),
		NcCheckboxRadioSwitch: stub('NcCheckboxRadioSwitch', ['modelValue', 'type']),
		NcNoteCard: stub('NcNoteCard', ['type']),
		NcSelect: stub('NcSelect', [
			'modelValue',
			'options',
			'inputLabel',
			'clearable',
		]),
		NcTextArea: stub('NcTextArea', ['modelValue', 'label', 'resize']),
		NcTextField: stub('NcTextField', ['modelValue', 'label', 'helperText']),
	}
})

vi.mock('@conduction/nextcloud-vue', async () => {
	const { defineComponent, h } = await import('vue')
	return {
		CnDataTable: defineComponent({
			name: 'CnDataTable',
			props: ['columns', 'rows', 'loading', 'rowKey', 'emptyText'],
			render() {
				if ((this.rows || []).length === 0) {
					return h('p', {}, this.emptyText)
				}
				return h(
					'table',
					{},
					this.rows.map((row) =>
						h(
							'tr',
							{},
							this.columns.map((col) =>
								h(
									'td',
									{ 'data-col': col.key },
									String(row[col.key] ?? ''),
								),
							),
						),
					),
				)
			},
		}),
	}
})

enableAutoUnmount(afterEach)

const STORED = {
	adapter: 'github',
	register: 'dossiq',
	repositories: ['example-org/example-repo'],
	labelCaseTypes: { bug: 'type-bug' },
	userMap: { octocat: 'alice' },
	statusMap: {
		Afgehandeld: { state: 'closed', state_reason: 'completed' },
		'In behandeling': { state: 'open' },
	},
	credentialId: 'cred-1',
	dryRun: true,
}

const JOURNAL = {
	lastRun: {
		at: '2026-12-19T14:15:00Z',
		dryRun: false,
		repositories: {
			'example-org/example-repo': {
				result: 'polled',
				fetched: 3,
				outcomes: { created: 1, updated: 1, skipped: 1 },
				reason: null,
			},
		},
	},
	conflicts: [
		{
			caseId: 'case-1',
			field: 'title',
			at: '2026-12-19T11:32:00Z',
			case: { value: 'Case title', at: '2026-12-19T10:00:00Z' },
			issue: { value: 'Issue title', at: '2026-12-19T11:00:00Z' },
			lost: 'case',
		},
	],
	unmapped: { 'unknown-login': '2026-12-19T14:15:00Z' },
}

describe('issue sync form helpers', () => {
	it('turns maps into rows and back, dropping empty rows', () => {
		expect(toRows({ bug: 'type-bug' })).toEqual([
			{ key: 'bug', value: 'type-bug' },
		])
		expect(toRows(['x'])).toEqual([])
		expect(toRows(null)).toEqual([])
		expect(
			fromRows([
				{ key: ' bug ', value: 'type-bug' },
				{ key: '', value: 'x' },
				{ key: 'y', value: '' },
			]),
		).toEqual({ bug: 'type-bug' })
	})

	it('keeps the state reason of a status', () => {
		const rows = statusRows(STORED.statusMap)
		expect(rows).toEqual([
			{ key: 'Afgehandeld', value: 'closed:completed' },
			{ key: 'In behandeling', value: 'open' },
		])
		expect(fromStatusRows(rows)).toEqual(STORED.statusMap)
		expect(statusRows(null)).toEqual([])
	})

	it('reads repositories one per line and ignores what is not owner/name', () => {
		expect(
			repositoriesFrom('example-org/a\n\nnot a repo\nexample-org/b.c, x/y'),
		).toEqual(['example-org/a', 'example-org/b.c', 'x/y'])
	})

	it('round-trips the configuration and keeps the keys the screen does not edit', () => {
		const form = formFrom(STORED)
		expect(form.repositories).toBe('example-org/example-repo')
		expect(configurationFrom(form)).toEqual({ ...STORED, backfillClosed: false })
		form.credentialId = ' '
		expect(configurationFrom(form)).not.toHaveProperty('credentialId')
		expect(formFrom(undefined).labels).toEqual([])
	})

	it('gives one run row per repository with its counts', () => {
		expect(runRows(JOURNAL.lastRun)).toEqual([
			{
				repository: 'example-org/example-repo',
				result: 'polled',
				reason: '',
				fetched: 3,
				created: 1,
				updated: 1,
				skipped: 1,
				planned: 0,
			},
		])
		expect(runRows(null)).toEqual([])
	})
})

describe('IssueTrackerSyncSettings', () => {
	beforeEach(() => {
		get.mockReset()
		put.mockReset()
	})

	it('shows the last run, the conflict with both values and the unmapped login', async () => {
		get.mockResolvedValue({ data: { configuration: STORED, journal: JOURNAL } })
		const wrapper = mount(IssueTrackerSyncSettings)
		await flushPromises()

		expect(get).toHaveBeenCalledWith('/apps/integriq/api/issue-tracker/settings')
		const run = wrapper.find('[data-testid="issue-sync-last-run"]').text()
		expect(run).toContain('example-org/example-repo')
		expect(run).toContain('Run at 2026-12-19T14:15:00Z')
		const conflicts = wrapper.find('[data-testid="issue-sync-conflicts"]').text()
		expect(conflicts).toContain('"Case title"')
		expect(conflicts).toContain('"Issue title"')
		expect(wrapper.find('[data-testid="issue-sync-unmapped"]').text()).toContain(
			'unknown-login',
		)
		expect(wrapper.find('[data-testid="issue-sync-dry-run"]').exists()).toBe(
			true,
		)
	})

	it('says so before the first run and when nothing is unmapped', async () => {
		get.mockResolvedValue({
			data: {
				configuration: {},
				journal: { lastRun: { at: 'now', dryRun: true, repositories: {} } },
			},
		})
		const wrapper = mount(IssueTrackerSyncSettings)
		await flushPromises()

		expect(wrapper.find('[data-testid="issue-sync-last-run"]').text()).toContain(
			'Dry run at now',
		)
		expect(wrapper.find('[data-testid="issue-sync-unmapped"]').text()).toContain(
			'Every login maps to a user.',
		)
		expect(
			wrapper.find('[data-testid="issue-sync-conflicts"]').text(),
		).toContain('No conflicts.')
	})

	it('saves the configuration, adds and removes rows', async () => {
		get.mockResolvedValue({ data: { configuration: STORED, journal: {} } })
		put.mockResolvedValue({
			data: { configuration: { ...STORED, dryRun: false } },
		})
		const wrapper = mount(IssueTrackerSyncSettings)
		await flushPromises()

		await wrapper.find('[data-testid="issue-sync-users-add"]').trigger('click')
		expect(wrapper.vm.form.users).toHaveLength(2)
		await wrapper
			.find('[data-testid="issue-sync-statuses-add"]')
			.trigger('click')
		expect(wrapper.vm.form.statuses[2]).toEqual({ key: '', value: 'open' })
		expect(wrapper.vm.stateOption('closed:completed').id).toBe(
			'closed:completed',
		)
		expect(wrapper.vm.stateOption('nothing')).toBeNull()
		wrapper.vm.form.dryRun = false
		await wrapper.find('[data-testid="issue-sync-save"]').trigger('click')
		await flushPromises()

		expect(put).toHaveBeenCalledWith(
			'/apps/integriq/api/issue-tracker/settings',
			{
				configuration: expect.objectContaining({
					dryRun: false,
					repositories: ['example-org/example-repo'],
				}),
			},
		)
		expect(wrapper.find('[data-testid="issue-sync-saved"]').exists()).toBe(true)
		expect(wrapper.find('[data-testid="issue-sync-dry-run"]').exists()).toBe(
			false,
		)
	})

	it('keeps everything typed and picked in the form', async () => {
		get.mockResolvedValue({ data: { configuration: STORED, journal: {} } })
		const wrapper = mount(IssueTrackerSyncSettings)
		await flushPromises()
		const emit = async (component, value) => {
			component.vm.$emit('update:modelValue', value)
			await flushPromises()
		}
		const byTestId = (name, id) =>
			wrapper
				.findAllComponents({ name })
				.find((c) => c.attributes('data-testid') === id)

		await emit(
			byTestId('NcCheckboxRadioSwitch', 'issue-sync-dry-run-switch'),
			false,
		)
		await emit(
			byTestId('NcCheckboxRadioSwitch', 'issue-sync-backfill-switch'),
			true,
		)
		await emit(byTestId('NcTextField', 'issue-sync-credential'), 'gh-app')
		await emit(
			byTestId('NcTextArea', 'issue-sync-repositories'),
			'example-org/a\nexample-org/b',
		)
		await emit(byTestId('NcTextField', 'issue-sync-default-case-type'), 'bug')
		expect(wrapper.vm.form).toMatchObject({
			dryRun: false,
			backfillClosed: true,
			credentialId: 'gh-app',
			repositories: 'example-org/a\nexample-org/b',
			defaultCaseType: 'bug',
		})

		const users = wrapper.find('[data-testid="issue-sync-users"]')
		const [key, value] = users
			.find('.issueSync__row')
			.findAllComponents({ name: 'NcTextField' })
		await emit(key, 'octocat')
		await emit(value, 'admin')
		expect(wrapper.vm.form.users[0]).toEqual({ key: 'octocat', value: 'admin' })

		const status = wrapper
			.find('[data-testid="issue-sync-statuses"]')
			.findComponent({ name: 'NcSelect' })
		await emit(status, { id: 'closed:completed' })
		expect(wrapper.vm.form.statuses[0].value).toBe('closed:completed')
		await emit(status, null)
		expect(wrapper.vm.form.statuses[0].value).toBe('open')

		const before = wrapper.vm.form.users.length
		await users
			.find('.issueSync__row')
			.findComponent({ name: 'NcButton' })
			.trigger('click')
		expect(wrapper.vm.form.users).toHaveLength(before - 1)
	})

	it('names a load or save failure', async () => {
		get.mockRejectedValue({ response: { data: {} } })
		const wrapper = mount(IssueTrackerSyncSettings)
		await flushPromises()
		expect(wrapper.find('[data-testid="issue-sync-error"]').text()).toContain(
			'could not be loaded',
		)

		get.mockResolvedValue({ data: { configuration: {}, journal: {} } })
		put.mockRejectedValue({
			response: { data: { message: 'configuration must be an object' } },
		})
		await wrapper.vm.load()
		await wrapper.vm.save()
		await flushPromises()
		expect(wrapper.find('[data-testid="issue-sync-error"]').text()).toContain(
			'configuration must be an object',
		)
	})
})
