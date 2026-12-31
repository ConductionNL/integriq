// @vitest-environment jsdom
/*!
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * The cells of the action-authorization matrix (src/views/admin/ActionAuthMatrix.vue)
 * are native checkboxes with one translated label template: the matrix holds
 * ~150 actions x up to 13 columns, and one NcCheckboxRadioSwitch plus one
 * interpolating t() call per cell made the admin page's first tab the slowest
 * page of the settings (admin-settings-tabs task 2, speed).
 *
 * @spec openspec/changes/archive/2026-11-29-admin-settings-tabs/tasks.md#task-2-live
 */

import { mount } from '@vue/test-utils'
import { describe, expect, it, vi } from 'vitest'
import { nextTick } from 'vue'

vi.mock('@nextcloud/axios', () => ({
	default: {
		get: () =>
			Promise.resolve({
				data: {
					actions: ['job.run', 'object.mapping.update'],
					groups: ['admin', 'ops'],
					matrix: {
						'job.run': ['ops'],
						'object.mapping.update': ['admin'],
					},
					labels: {
						'job.run': 'Run jobs',
						'object.mapping.update': 'Edit mappings',
					},
					areas: {
						'job.run': 'Jobs',
						'object.mapping.update': 'Configuration objects',
					},
				},
			}),
		put: () => Promise.resolve({ data: {} }),
	},
}))
vi.mock('@nextcloud/dialogs', () => ({ showError: () => {}, showSuccess: () => {} }))
vi.mock('@nextcloud/vue', () => ({
	NcButton: { template: '<button><slot /></button>' },
}))

const ActionAuthMatrix = (await import('@/views/admin/ActionAuthMatrix.vue')).default

/**
 * Interpolating t() stub that counts its calls per source string.
 *
 * @param {Map<string, number>} calls Counter.
 * @return {Function} The stub.
 */
function translator(calls) {
	return (app, text, vars) => {
		calls.set(text, (calls.get(text) || 0) + 1)
		return text.replace(/\{(\w+)\}/g, (m, key) =>
			vars && key in vars ? vars[key] : m,
		)
	}
}

/**
 * Mount the matrix and wait for its load.
 *
 * @param {Map<string, number>} calls t() call counter.
 * @return {Promise<object>} The wrapper.
 */
async function mountMatrix(calls) {
	const wrapper = mount(ActionAuthMatrix, {
		global: { config: { globalProperties: { t: translator(calls) } } },
	})
	await new Promise((resolve) => setTimeout(resolve, 0))
	await nextTick()
	return wrapper
}

describe('action matrix cells', () => {
	it('names a cell from the template, also for names holding replacement patterns', () => {
		const ctx = {
			cellLabelTemplate: 'Allow group {group} to perform {action}',
			columnTitle: (group) => group,
		}
		const label = ActionAuthMatrix.methods.cellLabel.bind(ctx)

		expect(label('job.run', 'ops')).toBe('Allow group ops to perform job.run')
		expect(label('a.$&', 'g$1')).toBe('Allow group g$1 to perform a.$&')
	})

	it('renders native checkboxes with the accessible name, ticks and the fixed admin column', async () => {
		const calls = new Map()
		const wrapper = await mountMatrix(calls)
		const boxes = wrapper.findAll('input[type="checkbox"]')

		// Jobs: admin + ops; Configuration objects: admin + every signed-in user + ops.
		expect(boxes).toHaveLength(5)
		const byName = Object.fromEntries(
			boxes.map((box) => [box.attributes('aria-label'), box]),
		)
		expect(byName['Allow group ops to perform job.run'].element.checked).toBe(
			true,
		)
		expect(byName['Allow group admin to perform job.run'].element.checked).toBe(
			true,
		)
		expect(
			byName['Allow group admin to perform job.run'].attributes('disabled'),
		).toBeDefined()
		expect(
			byName['Allow group ops to perform object.mapping.update'].element
				.checked,
		).toBe(false)
		expect(
			byName[
				'Allow group Every signed-in user to perform object.mapping.update'
			],
		).toBeDefined()

		// One translation of the label template per render, not one per cell.
		expect(calls.get('Allow group {group} to perform {action}')).toBe(1)
	})

	it('a click on a cell grants and revokes the group in the local matrix', async () => {
		const wrapper = await mountMatrix(new Map())
		const box = wrapper.find(
			'input[aria-label="Allow group ops to perform object.mapping.update"]',
		)

		box.element.checked = true
		await box.trigger('change')
		expect(wrapper.vm.matrix['object.mapping.update']).toContain('ops')

		box.element.checked = false
		await box.trigger('change')
		expect(wrapper.vm.matrix['object.mapping.update']).not.toContain('ops')
	})
})
