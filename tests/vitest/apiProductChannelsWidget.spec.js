// @vitest-environment jsdom

/*!
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * ApiProductChannelsWidget on its own: it finds the product id in the detail
 * page's section context (or its prop), lists the product's channels, and
 * keeps the form when a save fails. The page spec
 * (apiProductDetailChannels.spec.js) covers adding, editing and refusals.
 *
 * @spec openspec/changes/archive/2026-11-20-events-async-api-products/specs/api-product-gateway/spec.md#requirement-an-api-product-can-declare-event-channels-req-aapi-001
 */

import { flushPromises, mount } from '@vue/test-utils'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import ApiProductChannelsWidget from '@/views/ApiProducts/ApiProductChannelsWidget.vue'

const http = vi.hoisted(() => ({ get: vi.fn(), patch: vi.fn() }))
vi.mock('@nextcloud/axios', () => ({ default: http }))
const toast = vi.hoisted(() => ({ showError: vi.fn(), showSuccess: vi.fn() }))
vi.mock('@nextcloud/dialogs', () => toast)
vi.mock('@nextcloud/vue', async () => {
	const { defineComponent, h } = await import('vue')
	return {
		NcButton: defineComponent({
			name: 'NcButton',
			props: ['variant', 'disabled', 'type', 'ariaLabel'],
			emits: ['click'],
			render() {
				return h(
					'button',
					{
						type: this.type || 'button',
						onClick: () => this.$emit('click'),
					},
					this.$slots.default?.(),
				)
			},
		}),
	}
})

const PRODUCT_URL =
	'/index.php/apps/openregister/api/objects/integriq/api_product/p1'
const CHANNEL = { slug: 'zaken', title: 'Zaken', types: ['nl.zaak.created'] }

/**
 * Mount the widget with a section context holding the given object id.
 *
 * @param {object} options `objectId` for the context, `productId` for the prop.
 * @return {Promise<import('@vue/test-utils').VueWrapper>}
 */
async function mountWidget({ objectId = 'p1', productId = '' } = {}) {
	const wrapper = mount(ApiProductChannelsWidget, {
		props: productId ? { productId } : {},
		global: {
			provide: { cnSectionContext: { value: { objectId, object: null } } },
		},
	})
	await flushPromises()
	return wrapper
}

beforeEach(() => {
	for (const fn of [...Object.values(http), ...Object.values(toast)])
		fn.mockReset()
	http.get.mockResolvedValue({
		data: { id: 'p1', productSlug: 'zaken-api', channels: [CHANNEL] },
	})
	http.patch.mockResolvedValue({ data: {} })
})

describe('ApiProductChannelsWidget', () => {
	it('reads the product in the section context', async () => {
		await mountWidget({ objectId: 'p1' })
		expect(http.get).toHaveBeenCalledWith(PRODUCT_URL)
	})

	it('prefers the product id prop over the section context', async () => {
		await mountWidget({ objectId: 'p1', productId: 'p2' })
		expect(http.get).toHaveBeenCalledWith(
			'/index.php/apps/openregister/api/objects/integriq/api_product/p2',
		)
	})

	it('does not call the API without a product id', async () => {
		const wrapper = await mountWidget({ objectId: null })
		expect(http.get).not.toHaveBeenCalled()
		expect(wrapper.find('table').exists()).toBe(false)
	})

	it('lists the channels and links their AsyncAPI document', async () => {
		const wrapper = await mountWidget()
		expect(wrapper.find('tbody tr td').text()).toBe('zaken')
		expect(wrapper.find('a').attributes('href')).toBe(
			'/index.php/apps/integriq/api/products/zaken-api/asyncapi.json',
		)
	})

	it('keeps the form and shows no success when the save fails', async () => {
		const wrapper = await mountWidget()
		wrapper.vm.newChannel = {
			slug: 'besluiten',
			title: 'Besluiten',
			types: 'nl.besluit.created',
			description: '',
		}
		http.patch.mockRejectedValueOnce({
			response: { data: { message: 'Locked' } },
		})
		await wrapper.vm.saveChannel()
		expect(toast.showError).toHaveBeenCalledWith(
			'Failed to update API product: Locked',
		)
		expect(toast.showSuccess).not.toHaveBeenCalled()
		expect(wrapper.vm.newChannel.slug).toBe('besluiten')
	})
})
