// @vitest-environment jsdom

/*!
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * The opt-out list (read only, paged by 50) and the dead-letters shell that
 * switches between the event and synchronization queues.
 *
 * @spec openspec/specs/outbound-sender-identity/spec.md
 * @spec openspec/specs/dead-letter-replay/spec.md
 */

import { enableAutoUnmount, flushPromises, mount } from '@vue/test-utils'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import DeadLettersPage from '@/views/Operations/DeadLettersPage.vue'
import RecipientOptOutsPage from '@/views/RecipientOptOuts/RecipientOptOutsPage.vue'

const { get, showError } = vi.hoisted(() => ({ get: vi.fn(), showError: vi.fn() }))
vi.mock('@nextcloud/axios', () => ({ default: { get } }))
vi.mock('@nextcloud/router', () => ({ generateUrl: (url) => url }))
vi.mock('@nextcloud/dialogs', () => ({ showError }))

vi.mock('@nextcloud/vue', async () => {
	const { defineComponent, h } = await import('vue')
	const stub = (name, props = []) =>
		defineComponent({
			name,
			props,
			emits: ['click'],
			render() {
				return h(
					'div',
					{ class: name, onClick: () => this.$emit('click') },
					[this.$slots.default?.()],
				)
			},
		})
	return {
		NcAppContent: stub('NcAppContent'),
		NcButton: stub('NcButton', ['variant', 'disabled']),
		NcEmptyContent: stub('NcEmptyContent', ['name', 'description']),
		NcLoadingIcon: stub('NcLoadingIcon', ['size']),
	}
})

vi.mock('@/views/EventDelivery/EventDeliveriesPage.vue', async () => {
	const { defineComponent, h } = await import('vue')
	return {
		default: defineComponent({
			name: 'EventDeliveriesPage',
			render: () => h('p', 'events queue'),
		}),
	}
})
vi.mock('@/views/Synchronization/SyncDeadLetterPage.vue', async () => {
	const { defineComponent, h } = await import('vue')
	return {
		default: defineComponent({
			name: 'SyncDeadLetterPage',
			render: () => h('p', 'sync queue'),
		}),
	}
})

enableAutoUnmount(afterEach)

/**
 * A page of opt-out rows.
 *
 * @param {number} count How many rows.
 * @param {number} start The first id.
 * @return {Array<object>} The rows.
 */
function rows(count, start = 1) {
	return Array.from({ length: count }, (_, i) => ({
		id: start + i,
		createdAt: '2026-12-01T10:00:00Z',
		address: `r${start + i}@example.com`,
		scope: 'case',
		caseRef: 'zaak-1',
		source: 'unsubscribe-link',
	}))
}

describe('RecipientOptOutsPage', () => {
	beforeEach(() => {
		get.mockReset()
		showError.mockReset()
	})

	it('says there are no opt-outs yet', async () => {
		get.mockResolvedValue({ data: { results: [], total: 0 } })
		const wrapper = mount(RecipientOptOutsPage)
		await flushPromises()

		expect(get).toHaveBeenCalledWith('/apps/integriq/api/outbound/opt-outs', {
			params: { limit: 50, offset: 0 },
		})
		expect(wrapper.find('[data-testid="opt-outs-empty"]').exists()).toBe(true)
		expect(wrapper.find('[data-testid="opt-outs-table"]').exists()).toBe(false)
	})

	it('lists the opt-outs with scope, case and source', async () => {
		get.mockResolvedValue({
			data: {
				results: [
					{
						id: 1,
						createdAt: 'not a date',
						address: 'a@example.com',
						scope: 'case',
						caseRef: 'zaak-9',
						source: 'one-click',
					},
					{
						id: 2,
						createdAt: '2026-12-01T10:00:00Z',
						address: 'b@example.com',
						scope: 'instance',
						caseRef: '',
						source: '',
					},
				],
				total: 2,
			},
		})
		const wrapper = mount(RecipientOptOutsPage)
		await flushPromises()

		const cells = wrapper
			.findAll('tbody tr')
			.map((tr) => tr.findAll('td').map((td) => td.text()))
		expect(cells[0]).toEqual([
			'-',
			'a@example.com',
			'This case',
			'zaak-9',
			'one-click',
		])
		expect(cells[1].slice(1)).toEqual(['b@example.com', 'Everything', '-', '-'])
		expect(cells[1][0]).not.toBe('-')
		expect(wrapper.find('.recipientOptOuts__count').text()).toBe('2 of 2')
		expect(wrapper.findComponent({ name: 'NcButton' }).exists()).toBe(false)
	})

	it('loads the next page after the rows shown', async () => {
		get.mockResolvedValueOnce({ data: { results: rows(50), total: 60 } })
		get.mockResolvedValueOnce({ data: { results: rows(10, 51), total: 60 } })
		const wrapper = mount(RecipientOptOutsPage)
		await flushPromises()
		expect(wrapper.find('.recipientOptOuts__count').text()).toBe('50 of 60')

		await wrapper.findComponent({ name: 'NcButton' }).trigger('click')
		await flushPromises()

		expect(get).toHaveBeenLastCalledWith(
			'/apps/integriq/api/outbound/opt-outs',
			{ params: { limit: 50, offset: 50 } },
		)
		expect(wrapper.findAll('tbody tr')).toHaveLength(60)
		expect(wrapper.findComponent({ name: 'NcButton' }).exists()).toBe(false)
	})

	it('reports a failed load', async () => {
		get.mockRejectedValue(new Error('down'))
		const wrapper = mount(RecipientOptOutsPage)
		await flushPromises()

		expect(showError).toHaveBeenCalledWith('Failed to load the opt-outs')
		expect(wrapper.vm.loading).toBe(false)
	})
})

describe('DeadLettersPage', () => {
	/**
	 * Mount the page with a route query and a router spy.
	 *
	 * @param {object} query The route query.
	 * @return {{wrapper: object, replace: Function}} The page and the router replace spy.
	 */
	function mountWith(query) {
		const replace = vi.fn(() => Promise.resolve())
		const wrapper = mount(DeadLettersPage, {
			global: { mocks: { $route: { query }, $router: { replace } } },
		})
		return { wrapper, replace }
	}

	it('opens the event queue by default', () => {
		const { wrapper } = mountWith({})

		expect(wrapper.text()).toContain('events queue')
		expect(
			wrapper
				.find('[data-testid="dead-letters-queue-events"]')
				.attributes('aria-selected'),
		).toBe('true')
		expect(
			wrapper
				.find('[data-testid="dead-letters-queue-sync"]')
				.attributes('aria-selected'),
		).toBe('false')
	})

	it('opens the sync queue from the route', () => {
		const { wrapper } = mountWith({ queue: 'sync' })

		expect(wrapper.text()).toContain('sync queue')
		expect(wrapper.text()).not.toContain('events queue')
	})

	it('switches queue and keeps the other query parameters in the route', async () => {
		const { wrapper, replace } = mountWith({ page: '2' })

		await wrapper
			.find('[data-testid="dead-letters-queue-sync"]')
			.trigger('click')

		expect(wrapper.text()).toContain('sync queue')
		expect(replace).toHaveBeenCalledWith({ query: { page: '2', queue: 'sync' } })
	})

	it('does nothing when the open queue is chosen again', async () => {
		const { wrapper, replace } = mountWith({})

		await wrapper
			.find('[data-testid="dead-letters-queue-events"]')
			.trigger('click')

		expect(replace).not.toHaveBeenCalled()
	})

	it('follows a route change to another queue', async () => {
		const route = { query: {} }
		const wrapper = mount(DeadLettersPage, {
			global: {
				mocks: {
					$route: route,
					$router: { replace: vi.fn(() => Promise.resolve()) },
				},
			},
		})

		wrapper.vm.$options.watch['$route.query.queue'].call(wrapper.vm, 'sync')
		await wrapper.vm.$nextTick()
		expect(wrapper.text()).toContain('sync queue')

		wrapper.vm.$options.watch['$route.query.queue'].call(wrapper.vm, 'anything')
		await wrapper.vm.$nextTick()
		expect(wrapper.text()).toContain('events queue')
	})
})
