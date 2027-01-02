// @vitest-environment jsdom

/*!
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * The dead-letters shell that switches between the event and synchronization
 * queues. The opt-out list is a manifest index page now (senderIdentityManifest.spec.js).
 *
 * @spec openspec/specs/outbound-sender-identity/spec.md
 * @spec openspec/specs/dead-letter-replay/spec.md
 */

import { enableAutoUnmount, mount } from '@vue/test-utils'
import { afterEach, describe, expect, it, vi } from 'vitest'
import DeadLettersPage from '@/views/Operations/DeadLettersPage.vue'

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
