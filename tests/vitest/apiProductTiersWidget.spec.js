// @vitest-environment jsdom

/*!
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * ApiProductTiersWidget on its own: it finds the product id in the detail
 * page's section context (or its prop), lists the product's tiers, and
 * PATCHes the product's tiers on add and remove. The page spec
 * (apiProductDetail.spec.js) covers the form fields in more detail.
 *
 * @spec openspec/specs/api-product-gateway/spec.md#requirement-api-products-management-ui-req-apg-002
 */

import { flushPromises, mount } from '@vue/test-utils'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import ApiProductTiersWidget from '@/views/ApiProducts/ApiProductTiersWidget.vue'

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

/**
 * Mount the widget with a section context holding the given object id.
 *
 * @param {object} options `objectId` for the context, `productId` for the prop.
 * @return {Promise<import('@vue/test-utils').VueWrapper>}
 */
async function mountWidget({ objectId = 'p1', productId = '' } = {}) {
	const wrapper = mount(ApiProductTiersWidget, {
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
		data: {
			id: 'p1',
			tiers: {
				gold: { rateLimit: { requestsPerWindow: 100, windowSeconds: 60 } },
			},
		},
	})
	http.patch.mockResolvedValue({ data: {} })
})

describe('ApiProductTiersWidget', () => {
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
		expect(wrapper.findAll('tbody tr')).toHaveLength(0)
	})

	it('lists each tier', async () => {
		const wrapper = await mountWidget()
		const cells = wrapper
			.findAll('tbody tr td')
			.slice(0, 5)
			.map((td) => td.text())
		expect(cells).toEqual(['gold', '100', '60', 'No', '—'])
	})

	it('keeps the form when adding fails, and clears it when adding works', async () => {
		const wrapper = await mountWidget()
		await wrapper.find('.apiProductTiers__tierForm input').setValue('silver')
		http.patch.mockRejectedValueOnce(new Error('Network Error'))
		await wrapper.vm.addTier()
		expect(toast.showError).toHaveBeenCalledWith(
			'Failed to update API product: Network Error',
		)
		expect(wrapper.vm.newTier.name).toBe('silver')
		expect(toast.showSuccess).not.toHaveBeenCalled()
		await wrapper.vm.addTier()
		expect(Object.keys(http.patch.mock.calls[1][1].tiers)).toEqual([
			'gold',
			'silver',
		])
		expect(wrapper.vm.newTier.name).toBe('')
		expect(toast.showSuccess).toHaveBeenCalledWith('Tier added')
	})

	it('removes a tier by its name', async () => {
		const wrapper = await mountWidget()
		await wrapper.find('tbody tr button').trigger('click')
		await flushPromises()
		expect(http.patch).toHaveBeenCalledWith(PRODUCT_URL, { tiers: {} })
	})
})
