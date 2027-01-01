// @vitest-environment jsdom

/*!
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * TraceSteps, the body widget of the TraceDetail page: it draws the step
 * timeline, and offers Save as test case only when a step can be recorded.
 *
 * @spec openspec/specs/execution-trace/spec.md#requirement-traces-ui--typed-list-and-detail-timeline-req-007
 */

import { flushPromises, mount } from '@vue/test-utils'
import { describe, expect, it, vi } from 'vitest'
import TraceSteps from '@/components/ExecutionTrace/TraceSteps.vue'

vi.mock('@nextcloud/vue', async () => {
	const { defineComponent, h } = await import('vue')
	return {
		NcButton: defineComponent({
			name: 'NcButton',
			props: ['variant'],
			emits: ['click'],
			render() {
				return h(
					'button',
					{
						'data-testid': this.$attrs['data-testid'],
						onClick: () => this.$emit('click'),
					},
					this.$slots.default?.(),
				)
			},
		}),
	}
})

vi.mock('@/modals/SaveTestCaseModal.vue', async () => {
	const { defineComponent, h } = await import('vue')
	return {
		__esModule: true,
		default: defineComponent({
			name: 'SaveTestCaseModal',
			props: ['open', 'traceId', 'steps'],
			emits: ['close'],
			render: () => h('div', { class: 'save-case-modal' }),
		}),
	}
})

const STEPS = [
	{ order: 1, id: 's1', name: 'map', type: 'mapping', status: 'success' },
]

describe('TraceSteps', () => {
	it('draws the steps it is given as the timeline', () => {
		const wrapper = mount(TraceSteps, {
			props: { traceId: 't-7', steps: STEPS },
		})

		expect(
			wrapper.findComponent({ name: 'TraceTimelineWidget' }).props('steps'),
		).toEqual(STEPS)
	})

	it('opens Save as test case for a trace with a recordable step and closes it again', async () => {
		const wrapper = mount(TraceSteps, {
			props: { traceId: 't-7', steps: STEPS },
		})
		expect(wrapper.find('.save-case-modal').exists()).toBe(false)

		await wrapper.get('[data-testid="save-as-test-case"]').trigger('click')
		await flushPromises()
		await vi.waitFor(() =>
			expect(
				wrapper.findComponent({ name: 'SaveTestCaseModal' }).exists(),
			).toBe(true),
		)
		const modal = wrapper.findComponent({ name: 'SaveTestCaseModal' })
		expect(modal.props('traceId')).toBe('t-7')
		expect(modal.props('steps')).toEqual(STEPS)

		modal.vm.$emit('close')
		await flushPromises()
		expect(wrapper.findComponent({ name: 'SaveTestCaseModal' }).exists()).toBe(
			false,
		)
	})

	it('offers no Save as test case when no step can be recorded', () => {
		const wrapper = mount(TraceSteps, {
			props: {
				traceId: 't-7',
				steps: [{ order: 1, id: 's2', type: 'call', status: 'success' }],
			},
		})

		expect(wrapper.find('[data-testid="save-as-test-case"]').exists()).toBe(
			false,
		)
	})
})
