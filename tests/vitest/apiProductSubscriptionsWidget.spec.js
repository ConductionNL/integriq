// @vitest-environment jsdom

/*!
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * ApiProductSubscriptionsWidget on its own: it finds the product id in the
 * detail page's section context (or its prop), lists that product's
 * subscriptions, and offers Approve and Reject only on pending ones. The page
 * spec (apiProductDetail.spec.js) covers the gate calls and their toasts.
 *
 * @spec openspec/specs/api-product-gateway/spec.md#requirement-subscription-approval-gate-reuses-the-hitl-approvalservice-req-apg-004
 */

import { flushPromises, mount } from '@vue/test-utils'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import ApiProductSubscriptionsWidget from '@/views/ApiProducts/ApiProductSubscriptionsWidget.vue'

const http = vi.hoisted(() => ({ get: vi.fn(), post: vi.fn() }))
vi.mock('@nextcloud/axios', () => ({ default: http }))
vi.mock('@nextcloud/dialogs', () => ({ showError: vi.fn(), showSuccess: vi.fn() }))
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
					{ onClick: () => this.$emit('click') },
					this.$slots.default?.(),
				)
			},
		}),
	}
})

const SUBS_URL =
	'/index.php/apps/openregister/api/objects/integriq/api_product_subscription'

/**
 * Mount the widget with a section context holding the given object id.
 *
 * @param {object} options `objectId` for the context, `productId` for the prop.
 * @return {Promise<import('@vue/test-utils').VueWrapper>}
 */
async function mountWidget({ objectId = 'p1', productId = '' } = {}) {
	const wrapper = mount(ApiProductSubscriptionsWidget, {
		props: productId ? { productId } : {},
		global: {
			provide: { cnSectionContext: { value: { objectId, object: null } } },
		},
	})
	await flushPromises()
	return wrapper
}

beforeEach(() => {
	http.get.mockReset()
	http.post.mockReset()
	http.get.mockResolvedValue({
		data: {
			results: [
				{
					id: 's1',
					consumer: 'Gemeente A',
					tier: 'gold',
					status: 'pending_approval',
				},
				{ id: 's2', consumer: 'Gemeente B', tier: 'free', status: 'active' },
			],
		},
	})
})

describe('ApiProductSubscriptionsWidget', () => {
	it('lists the subscriptions of the product in the section context', async () => {
		await mountWidget({ objectId: 'p1' })
		expect(http.get).toHaveBeenCalledWith(SUBS_URL, {
			params: { product: 'p1', _limit: 100 },
		})
	})

	it('prefers the product id prop over the section context', async () => {
		await mountWidget({ objectId: 'p1', productId: 'p2' })
		expect(http.get.mock.calls[0][1].params.product).toBe('p2')
	})

	it('does not call the API without a product id', async () => {
		const wrapper = await mountWidget({ objectId: null })
		expect(http.get).not.toHaveBeenCalled()
		expect(wrapper.text()).toContain('No subscriptions yet.')
	})

	it('offers approve and reject on the pending subscription only', async () => {
		const wrapper = await mountWidget()
		const rows = wrapper.findAll('li')
		expect(rows).toHaveLength(2)
		expect(rows[0].findAll('button').map((b) => b.text())).toEqual([
			'Approve',
			'Reject',
		])
		expect(rows[1].findAll('button')).toHaveLength(0)
	})

	it('approves through the product subscription route and reloads', async () => {
		http.post.mockResolvedValue({ data: {} })
		const wrapper = await mountWidget()
		await wrapper.findAll('li')[0].findAll('button')[0].trigger('click')
		await flushPromises()
		expect(http.post).toHaveBeenCalledWith(
			'/index.php/apps/integriq/api/products/subscriptions/s1/approve',
		)
		expect(http.get).toHaveBeenCalledTimes(2)
	})
})
