// @vitest-environment jsdom

/*!
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * ApiProductAnalyticsWidget on its own: it finds the product id in the detail
 * page's section context (or its prop), loads the analytics for that id, and
 * renders the summary and the per-consumer and per-endpoint tables.
 *
 * @spec openspec/specs/api-product-gateway/spec.md#requirement-gateway-analytics-per-api-product-req-apg-007
 */

import { flushPromises, mount } from '@vue/test-utils'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import ApiProductAnalyticsWidget from '@/views/ApiProducts/ApiProductAnalyticsWidget.vue'

const http = vi.hoisted(() => ({ get: vi.fn() }))
vi.mock('@nextcloud/axios', () => ({ default: http }))
vi.mock('@nextcloud/vue', async () => {
	const { defineComponent, h } = await import('vue')
	return {
		NcLoadingIcon: defineComponent({
			name: 'NcLoadingIcon',
			render() {
				return h('div', { class: 'NcLoadingIcon' })
			},
		}),
	}
})

const ANALYTICS = {
	requestCount: 42,
	errorRate: 0.0125,
	latency: { p50: 12.2, p95: 80.6 },
	byConsumer: [
		{
			consumer: 'c1',
			name: 'Gemeente A',
			requestCount: 30,
			errorRate: 0,
			latency: { p50: 10, p95: 40, p99: 70 },
		},
	],
	byEndpoint: [],
}

/**
 * Mount the widget with a section context holding the given object id.
 *
 * @param {object} options `objectId` for the context, `productId` for the prop.
 * @return {Promise<import('@vue/test-utils').VueWrapper>}
 */
async function mountWidget({ objectId = 'p1', productId = '' } = {}) {
	const wrapper = mount(ApiProductAnalyticsWidget, {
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
	http.get.mockResolvedValue({ data: ANALYTICS })
})

describe('ApiProductAnalyticsWidget', () => {
	it('loads the analytics of the product in the section context', async () => {
		await mountWidget({ objectId: 'p1' })
		expect(http.get).toHaveBeenCalledTimes(1)
		expect(http.get.mock.calls[0][0]).toBe(
			'/index.php/apps/integriq/api/products/p1/analytics',
		)
	})

	it('prefers the product id prop over the section context', async () => {
		await mountWidget({ objectId: 'p1', productId: 'p2' })
		expect(http.get.mock.calls[0][0]).toBe(
			'/index.php/apps/integriq/api/products/p2/analytics',
		)
	})

	it('does not call the API without a product id', async () => {
		const wrapper = await mountWidget({ objectId: null })
		expect(http.get).not.toHaveBeenCalled()
		expect(wrapper.find('[data-testid="analytics-summary"]').exists()).toBe(
			false,
		)
	})

	it('formats the error rate and latency percentiles', async () => {
		const wrapper = await mountWidget()
		const values = wrapper
			.findAll('[data-testid="analytics-summary"] dd')
			.map((d) => d.text())
		expect(values).toEqual(['42', '1.25%', '12 ms', '81 ms', '—'])
	})

	it('renders one row per consumer and an empty note for the endpoint split', async () => {
		const wrapper = await mountWidget()
		const consumer = wrapper.find('[data-testid="analytics-consumer"]')
		expect(consumer.findAll('tbody tr')).toHaveLength(1)
		expect(consumer.find('tbody th').text()).toBe('Gemeente A')
		expect(consumer.findAll('tbody td').map((d) => d.text())).toEqual([
			'30',
			'0.00%',
			'10 ms',
			'40 ms',
			'70 ms',
		])
		const endpoint = wrapper.find('[data-testid="analytics-endpoint"]')
		expect(endpoint.find('table').exists()).toBe(false)
		expect(endpoint.text()).toContain('No traffic in this period.')
	})

	it('hides the numbers when the analytics fail', async () => {
		http.get.mockRejectedValue(new Error('403'))
		const wrapper = await mountWidget()
		expect(wrapper.find('[data-testid="analytics-summary"]').exists()).toBe(
			false,
		)
		expect(wrapper.find('[data-testid="analytics-consumer"]').exists()).toBe(
			false,
		)
	})
})
