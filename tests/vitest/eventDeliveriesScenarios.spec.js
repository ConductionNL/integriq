// @vitest-environment jsdom

/*!
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * The Event deliveries scenarios of dead-letter-replay, driven through the
 * rendered page: an action-kind badge per row, the Nextcloud-event filter
 * and the empty state.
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

beforeEach(() => {
	get.mockReset()
	toasts.length = 0
})

/**
 * Mount the page on the given listing and wait for it.
 *
 * @param {Array<object>} rows The rows the listing answers.
 * @return {Promise<object>} The wrapper.
 */
async function mountedWith(rows) {
	get.mockResolvedValue({ data: { results: rows } })
	const wrapper = mount(EventDeliveriesPage, {
		global: { mocks: { t: (a, s) => s, n: (a, s, p, c) => (c === 1 ? s : p) } },
	})
	await flushPromises()
	return wrapper
}

describe('Event deliveries scenarios', () => {
	/**
	 * @spec openspec/specs/dead-letter-replay/spec.md#scenario-the-dead-letter-list-shows-the-action-kind-per-row
	 */
	it('shows each row a badge with its own action kind', async () => {
		const wrapper = await mountedWith([
			{ uuid: 'w', status: 'abandoned', actionKind: 'webhook' },
			{ uuid: 's', status: 'abandoned', actionKind: 'synchronization' },
			{ uuid: 'j', status: 'failed', actionKind: 'job' },
		])
		const badges = wrapper.findAll('[data-testid="action-kind-badge"]')
		expect(badges.map((badge) => badge.text())).toEqual(['webhook', 'synchronization', 'job'])
	})

	/**
	 * @spec openspec/specs/dead-letter-replay/spec.md#scenario-an-admin-filters-the-dead-letter-list-to-nextcloud-native-events-only
	 */
	it('keeps only Nextcloud-native rows under the Nextcloud event filter, not OR-object ones', async () => {
		// The listing marks provenance from event.source (EventsControllerTest::testDeadLetterIndexProvenanceUsesSourceNotType).
		const wrapper = await mountedWith([
			{ uuid: 'nc', status: 'failed', payload: { source: '/nextcloud/files', type: 'com.nextcloud.files.node.created' }, nextcloudEvent: true },
			{ uuid: 'or', status: 'failed', payload: { source: '/objects/person', type: 'com.nextcloud.openregister.object.created' }, nextcloudEvent: false },
		])
		expect(wrapper.findAll('[data-testid="action-kind-badge"]')).toHaveLength(2)
		const toggle = wrapper
			.findAllComponents({ name: 'NcCheckboxRadioSwitch' })
			.find((c) => c.vm.$attrs['data-testid'] === 'nextcloud-event-filter')
		toggle.vm.$emit('update:modelValue', true)
		await flushPromises()
		const rows = wrapper.findAll('[data-testid="deliveries-table"] tbody tr')
		expect(rows).toHaveLength(1)
		expect(rows[0].text()).toContain('com.nextcloud.files.node.created')
		expect(wrapper.text()).not.toContain('com.nextcloud.openregister.object.created')
	})

	/**
	 * @spec openspec/specs/dead-letter-replay/spec.md#scenario-empty-dead-letter-queue-shows-an-empty-state
	 */
	it('renders an empty state instead of an empty table when nothing is dead-lettered', async () => {
		const wrapper = await mountedWith([])
		expect(wrapper.find('[data-testid="empty-state"]').text()).toBe('No dead-lettered event deliveries')
		expect(wrapper.find('[data-testid="deliveries-table"]').exists()).toBe(false)
	})
})
