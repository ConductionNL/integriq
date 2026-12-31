// @vitest-environment jsdom

/*!
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * The controls of the event deliveries page, driven through the template:
 * the status and subscription filters reload the list, the Nextcloud-event
 * switch narrows the rows, a row checkbox selects it and Inspect opens it.
 *
 * @spec openspec/specs/dead-letter-replay/spec.md#requirement-dead-letter-listing-and-detail-must-surface-action-kind-and-nextcloud-event-provenance-req-dlr-013
 */

import { flushPromises, mount } from '@vue/test-utils'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import EventDeliveriesPage from '@/views/EventDelivery/EventDeliveriesPage.vue'

const { get, toasts } = vi.hoisted(() => ({ get: vi.fn(), toasts: [] }))
vi.mock('@nextcloud/axios', () => ({ default: { get, post: vi.fn() } }))
vi.mock('@nextcloud/dialogs', () => ({
	showError: (text) => toasts.push(['error', text]),
	showSuccess: (text) => toasts.push(['success', text]),
}))
vi.mock('@nextcloud/vue', async () => {
	const { defineComponent, h } = await import('vue')
	const stub = (name) =>
		defineComponent({
			name,
			inheritAttrs: false,
			render() {
				return h('div', { class: name }, this.$slots.default?.())
			},
		})
	return new Proxy(
		{},
		{
			get: (_t, key) =>
				typeof key === 'string' && /^Nc/.test(key) ? stub(key) : undefined,
			has: (_t, key) => typeof key === 'string' && /^Nc/.test(key),
		},
	)
})
vi.mock('@/modals/EventDelivery/EventDeliveryDetailModal.vue', () => ({
	default: {
		name: 'EventDeliveryDetailModal',
		props: ['open', 'message'],
		render: () => null,
	},
}))
vi.mock('@/modals/Synchronization/SyncDeadLetterDetailModal.vue', () => ({
	default: {
		name: 'SyncDeadLetterDetailModal',
		props: ['open', 'entry'],
		render: () => null,
	},
}))

const ROWS = [
	{ uuid: 'a', status: 'failed', nextcloudEvent: true },
	{ uuid: 'b', status: 'failed', nextcloudEvent: false },
]

beforeEach(() => {
	get.mockReset()
	toasts.length = 0
	get.mockResolvedValue({ data: { results: ROWS } })
})

/**
 * Mount the page and wait for its first list.
 *
 * @return {Promise<object>} The wrapper.
 */
async function mounted() {
	const wrapper = mount(EventDeliveriesPage, {
		global: { mocks: { t: (a, s) => s } },
	})
	await flushPromises()
	return wrapper
}

describe('EventDeliveriesPage controls', () => {
	it('reloads when the status filter changes', async () => {
		const wrapper = await mounted()
		get.mockClear()
		wrapper
			.findComponent({ name: 'NcSelect' })
			.vm.$emit('update:modelValue', 'discarded')
		await flushPromises()
		expect(get).toHaveBeenCalledTimes(1)
	})

	it('reloads once, after a pause, when the subscription filter is typed', async () => {
		vi.useFakeTimers()
		try {
			const wrapper = await mounted()
			get.mockClear()
			const field = wrapper.findComponent({ name: 'NcTextField' })
			field.vm.$emit('update:modelValue', 'sub')
			field.vm.$emit('update:modelValue', 'sub-1')
			expect(get).not.toHaveBeenCalled()
			vi.advanceTimersByTime(400)
			expect(get).toHaveBeenCalledTimes(1)
		} finally {
			vi.useRealTimers()
		}
	})

	it('shows only Nextcloud-event rows when the switch is on', async () => {
		const wrapper = await mounted()
		expect(wrapper.vm.filteredRows).toHaveLength(2)
		const toggle = wrapper
			.findAllComponents({ name: 'NcCheckboxRadioSwitch' })
			.find((c) => c.vm.$attrs['data-testid'] === 'nextcloud-event-filter')
		toggle.vm.$emit('update:modelValue', true)
		await flushPromises()
		expect(wrapper.vm.filteredRows.map((row) => row.uuid)).toEqual(['a'])
	})

	it('selects and deselects a row from its checkbox', async () => {
		const wrapper = await mounted()
		const rowBox = wrapper
			.findAllComponents({ name: 'NcCheckboxRadioSwitch' })
			.filter((c) =>
				/^Select delivery/.test(c.vm.$attrs['aria-label'] ?? ''),
			)[1]
		rowBox.vm.$emit('update:modelValue', true)
		expect(wrapper.vm.selected).toEqual(['b'])
		rowBox.vm.$emit('update:modelValue', false)
		expect(wrapper.vm.selected).toEqual([])
	})

	it('opens the detail of the row whose Inspect is clicked', async () => {
		const wrapper = await mounted()
		const inspect = wrapper
			.findAllComponents({ name: 'NcButton' })
			.filter((c) => c.text() === 'Inspect')
		inspect[1].vm.$emit('click')
		await flushPromises()
		const modal = wrapper.findComponent({ name: 'EventDeliveryDetailModal' })
		expect(modal.props('open')).toBe(true)
		expect(modal.props('message').uuid).toBe('b')
	})
})
