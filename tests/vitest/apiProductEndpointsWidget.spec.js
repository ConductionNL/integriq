// @vitest-environment jsdom

/*!
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * ApiProductEndpointsWidget on its own: it finds the product id in the detail
 * page's section context (or its prop), lists the attached endpoints, and
 * PATCHes the product's endpoints on add and remove. The page spec
 * (apiProductDetail.spec.js) covers the picker and the toasts in more detail.
 *
 * @spec openspec/specs/api-product-gateway/spec.md#requirement-api-products-management-ui-req-apg-002
 */

import { flushPromises, mount } from '@vue/test-utils'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import ApiProductEndpointsWidget from '@/views/ApiProducts/ApiProductEndpointsWidget.vue'

const http = vi.hoisted(() => ({ get: vi.fn(), patch: vi.fn() }))
vi.mock('@nextcloud/axios', () => ({ default: http }))
const toast = vi.hoisted(() => ({ showError: vi.fn(), showSuccess: vi.fn() }))
vi.mock('@nextcloud/dialogs', () => toast)
vi.mock('@nextcloud/vue', async () => {
	const { defineComponent, h } = await import('vue')
	return {
		NcButton: defineComponent({
			name: 'NcButton',
			props: ['variant', 'disabled', 'ariaLabel'],
			emits: ['click'],
			render() {
				return h(
					'button',
					{ onClick: () => this.$emit('click') },
					this.$slots.default?.(),
				)
			},
		}),
		NcSelect: defineComponent({
			name: 'NcSelect',
			props: ['modelValue', 'options', 'loading', 'multiple'],
			emits: ['update:modelValue'],
			render() {
				return h('div', { class: 'NcSelect' })
			},
		}),
	}
})

const PRODUCT_URL =
	'/index.php/apps/openregister/api/objects/integriq/api_product/p1'
const ENDPOINTS_URL = '/index.php/apps/openregister/api/objects/integriq/endpoint'

/**
 * Mount the widget with a section context holding the given object id.
 *
 * @param {object} options `objectId` for the context, `productId` for the prop.
 * @return {Promise<import('@vue/test-utils').VueWrapper>}
 */
async function mountWidget({ objectId = 'p1', productId = '' } = {}) {
	const wrapper = mount(ApiProductEndpointsWidget, {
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
	http.get.mockImplementation((url) =>
		Promise.resolve({
			data:
				url === ENDPOINTS_URL
					? {
							results: [
								{ id: 'e1', name: 'Cases' },
								{ id: 'e2', endpoint: '/documents' },
							],
						}
					: { id: 'p1', endpoints: ['e1'] },
		}),
	)
	http.patch.mockResolvedValue({ data: {} })
})

describe('ApiProductEndpointsWidget', () => {
	it('reads the product in the section context and the endpoints', async () => {
		await mountWidget({ objectId: 'p1' })
		expect(http.get.mock.calls).toEqual(
			expect.arrayContaining([
				[PRODUCT_URL],
				[ENDPOINTS_URL, { params: { _limit: 500 } }],
			]),
		)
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
		expect(wrapper.text()).toContain('No endpoints attached yet.')
	})

	it('lists the attached endpoint and offers the other one', async () => {
		const wrapper = await mountWidget()
		expect(
			wrapper.findAll('li').map((li) => li.text().replace(/\s+/g, ' ')),
		).toEqual(['Cases Remove'])
		expect(wrapper.findComponent({ name: 'NcSelect' }).props('options')).toEqual(
			[{ id: 'e2', label: '/documents' }],
		)
	})

	it('adds the picked endpoints and keeps the pick when the save fails', async () => {
		const wrapper = await mountWidget()
		wrapper
			.findComponent({ name: 'NcSelect' })
			.vm.$emit('update:modelValue', [{ id: 'e2' }])
		await wrapper.vm.$nextTick()
		http.patch.mockRejectedValueOnce({
			response: { data: { message: 'Locked' } },
		})
		await wrapper.vm.addSelectedEndpoints()
		expect(toast.showError).toHaveBeenCalledWith(
			'Failed to update API product: Locked',
		)
		expect(toast.showSuccess).not.toHaveBeenCalled()
		expect(wrapper.vm.selectedEndpoints).toEqual([{ id: 'e2' }])
		await wrapper.vm.addSelectedEndpoints()
		expect(http.patch).toHaveBeenLastCalledWith(PRODUCT_URL, {
			endpoints: ['e1', 'e2'],
		})
		expect(wrapper.vm.selectedEndpoints).toEqual([])
		expect(toast.showSuccess).toHaveBeenCalledWith('1 endpoint added')
	})

	it('removes an endpoint by its id', async () => {
		const wrapper = await mountWidget()
		await wrapper.find('li button').trigger('click')
		await flushPromises()
		expect(http.patch).toHaveBeenCalledWith(PRODUCT_URL, { endpoints: [] })
	})
})
