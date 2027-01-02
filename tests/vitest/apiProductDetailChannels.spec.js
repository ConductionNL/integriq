// @vitest-environment jsdom

/*!
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * The product's Channels widget and the analytics widget's usage split, mounted against the
 * same routed axios fake as apiProductDetail.spec.js: the channel table and
 * AsyncAPI link, adding, editing and removing a channel (each PATCHed as the
 * whole channels list), every refusal of the form, and the per-consumer and
 * per-endpoint usage tables.
 *
 * @spec openspec/changes/archive/2026-11-20-events-async-api-products/specs/api-product-gateway/spec.md#requirement-an-api-product-can-declare-event-channels-req-aapi-001
 * @spec openspec/changes/archive/2026-11-24-gateway-usage-per-consumer-and-endpoint/specs/api-product-gateway/spec.md#requirement-product-usage-is-split-per-consumer-and-per-endpoint-req-apgu-001
 */

import { flushPromises, mount } from '@vue/test-utils'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import ApiProductAnalyticsWidget from '@/views/ApiProducts/ApiProductAnalyticsWidget.vue'
import ApiProductChannelsWidget from '@/views/ApiProducts/ApiProductChannelsWidget.vue'

const http = vi.hoisted(() => ({ get: vi.fn(), patch: vi.fn(), post: vi.fn() }))
vi.mock('@nextcloud/axios', () => ({ default: http }))
const toast = vi.hoisted(() => ({ showError: vi.fn(), showSuccess: vi.fn() }))
vi.mock('@nextcloud/dialogs', () => toast)
vi.mock('@conduction/nextcloud-vue', async () => ({
	CnDialog: (await import('@nextcloud/vue')).NcDialog,
}))
vi.mock('@nextcloud/vue', async () => {
	const { defineComponent, h } = await import('vue')
	const box = (name) =>
		defineComponent({
			name,
			props: ['name', 'description', 'size'],
			render() {
				return h('div', { class: name }, [
					this.name,
					this.description,
					this.$slots.default?.(),
				])
			},
		})
	return {
		NcButton: defineComponent({
			name: 'NcButton',
			props: ['variant', 'disabled', 'type', 'ariaLabel'],
			emits: ['click'],
			render() {
				return h(
					'button',
					{
						class: 'NcButton',
						type: this.type || 'button',
						disabled: this.disabled || undefined,
						onClick: () => this.$emit('click'),
					},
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
		NcEmptyContent: box('NcEmptyContent'),
		NcLoadingIcon: box('NcLoadingIcon'),
		// The API design findings panel and its waive dialog (gateway-api-design-rules-check).
		NcDialog: box('NcDialog'),
		NcNoteCard: box('NcNoteCard'),
		NcTextField: box('NcTextField'),
	}
})

const PRODUCT_URL =
	'/index.php/apps/openregister/api/objects/integriq/api_product/p1'
const ENDPOINTS_URL = '/index.php/apps/openregister/api/objects/integriq/endpoint'
const ANALYTICS_URL = '/index.php/apps/integriq/api/products/p1/analytics'
const SUBS_URL =
	'/index.php/apps/openregister/api/objects/integriq/api_product_subscription'

const PRODUCT = {
	name: 'Zaken API',
	status: 'deprecated',
	sunsetDate: '2027-01-01',
	endpoints: ['e1', 'gone'],
	tiers: {
		gold: {
			rateLimit: { requestsPerWindow: 100, windowSeconds: 60 },
			requiresApproval: true,
			approverGroup: 'admins',
		},
		free: {},
	},
}
const ENDPOINTS = [
	{ id: 'e1', name: 'Cases' },
	{ uuid: 'e2', endpoint: '/documents' },
	{ id: 'e3' },
]
const ANALYTICS = {
	requestCount: 42,
	errorRate: 0.0125,
	latency: { p50: 12.4, p95: 80.6 },
}
const SUBS = [
	{ id: 's1', consumer: 'Gemeente A', tier: 'gold', status: 'pending_approval' },
	{ uuid: 's2', consumer: 'Gemeente B', tier: 'free', status: 'active' },
]

/**
 * Route GETs to canned responses; a value that is an Error rejects.
 *
 * @param {object} routes url → data or Error
 */
function serve(routes) {
	http.get.mockImplementation(async (url) => {
		const value = routes[url]
		if (value instanceof Error) throw value
		if (value === undefined) throw new Error(`unexpected GET ${url}`)
		return { data: typeof value === 'function' ? value() : value }
	})
}

/**
 * Mount the channels widget on product p1 and let its load settle.
 *
 * @return {Promise<{wrapper: object, push: Function}>} the page and its router push
 */
async function mountPage() {
	const push = vi.fn()
	const wrapper = mount(ApiProductChannelsWidget, {
		props: { productId: 'p1' },
		global: { mocks: { $route: { params: { id: 'p1' } }, $router: { push } } },
	})
	await flushPromises()
	return { wrapper, push }
}

/**
 * The button with the given text, optionally inside a selector.
 *
 * @param {object} wrapper the page
 * @param {string} text the button text
 * @param {string} within a selector to search inside
 * @return {object} the button wrapper
 */
function button(wrapper, text, within = '') {
	const scope = within ? wrapper.find(within) : wrapper
	return scope.findAll('button.NcButton').find((b) => b.text() === text)
}

beforeEach(() => {
	for (const fn of [...Object.values(http), ...Object.values(toast)])
		fn.mockReset()
	serve({
		[PRODUCT_URL]: () => structuredClone(PRODUCT),
		[ENDPOINTS_URL]: { results: ENDPOINTS },
		[ANALYTICS_URL]: ANALYTICS,
		[SUBS_URL]: { results: SUBS },
	})
	http.patch.mockResolvedValue({ data: {} })
	http.post.mockResolvedValue({ data: {} })
})

const CHANNEL = {
	slug: 'zaken',
	title: 'Zaken',
	types: ['nl.zaak.created', 'nl.zaak.closed'],
}

/**
 * Serve the product with the given channels.
 *
 * @param {Array} channels The product's channels.
 * @param {object} analytics The analytics answer.
 */
function withChannels(channels, analytics = ANALYTICS) {
	serve({
		[PRODUCT_URL]: () => ({
			...structuredClone(PRODUCT),
			productSlug: 'zaken api',
			channels,
		}),
		[ENDPOINTS_URL]: { results: ENDPOINTS },
		[ANALYTICS_URL]: analytics,
		[SUBS_URL]: { results: SUBS },
	})
}

/**
 * Fill the channel form.
 *
 * @param {object} wrapper The page.
 * @param {object} values slug, title, types, description
 */
async function fill(wrapper, values) {
	const section = wrapper.find('[data-testid="api-product-channels"]')
	for (const [key, value] of Object.entries(values)) {
		const field = section.find(`[id^="apiProductChannels-${key}-"]`)
		await field.setValue(value)
	}
}

/**
 * Submit the channel form and let the save settle.
 *
 * @param {object} wrapper The page.
 */
async function submit(wrapper) {
	await wrapper.find('[data-testid="api-product-channels"] form').trigger('submit')
	await flushPromises()
}

describe('ApiProductChannelsWidget channels', () => {
	it('says there are no channels and offers no AsyncAPI link', async () => {
		const { wrapper } = await mountPage()
		const section = wrapper.find('[data-testid="api-product-channels"]')

		expect(section.text()).toContain(
			'This product version carries no event channels yet.',
		)
		expect(section.find('a').exists()).toBe(false)
		expect(section.find('table').exists()).toBe(false)
	})

	it('lists the channels with their types and links the AsyncAPI document', async () => {
		withChannels([CHANNEL, { slug: 'bare', title: 'Bare' }])
		const { wrapper } = await mountPage()
		const section = wrapper.find('[data-testid="api-product-channels"]')

		const rows = section
			.findAll('tbody tr')
			.map((row) => row.findAll('td').map((cell) => cell.text()))
		expect(rows.map((row) => row.slice(0, 3))).toEqual([
			['zaken', 'Zaken', 'nl.zaak.created, nl.zaak.closed'],
			['bare', 'Bare', ''],
		])
		expect(section.find('a').attributes('href')).toBe(
			'/index.php/apps/integriq/api/products/zaken%20api/asyncapi.json',
		)
	})

	it('adds a channel as the whole list, trimmed and de-duplicated, then empties the form', async () => {
		withChannels([CHANNEL])
		const { wrapper } = await mountPage()

		await fill(wrapper, {
			slug: ' besluiten ',
			title: ' Besluiten ',
			types: 'nl.besluit.created\nnl.besluit.created, nl.besluit.withdrawn',
			description: ' Decisions ',
		})
		expect(button(wrapper, 'Add channel')).toBeTruthy()
		await submit(wrapper)

		expect(http.patch).toHaveBeenCalledWith(PRODUCT_URL, {
			channels: [
				CHANNEL,
				{
					slug: 'besluiten',
					title: 'Besluiten',
					types: ['nl.besluit.created', 'nl.besluit.withdrawn'],
					description: 'Decisions',
				},
			],
		})
		expect(toast.showSuccess).toHaveBeenCalledWith('Channel saved')
		expect(wrapper.find('[id^="apiProductChannels-slug-"]').element.value).toBe(
			'',
		)
	})

	it.each([
		[
			'a bad slug',
			{ slug: 'Zaken!', title: 'X', types: 'a' },
			'A slug is lower-case letters',
		],
		[
			'no title',
			{ slug: 'x', title: ' ', types: 'a' },
			'Give the channel a title.',
		],
		[
			'no types',
			{ slug: 'x', title: 'X', types: ' ,\n' },
			'Name at least one CloudEvent type.',
		],
		[
			'a taken slug',
			{ slug: 'zaken', title: 'X', types: 'a' },
			'already has a channel with this slug',
		],
	])('refuses %s and saves nothing', async (_, values, message) => {
		withChannels([CHANNEL])
		const { wrapper } = await mountPage()

		await fill(wrapper, values)
		await submit(wrapper)

		expect(http.patch).not.toHaveBeenCalled()
		expect(
			wrapper
				.find('[data-testid="api-product-channels"] [role="alert"]')
				.text(),
		).toContain(message)
		expect(toast.showSuccess).not.toHaveBeenCalled()
	})

	it('edits a channel in place, keeping its slug free for itself', async () => {
		const other = { slug: 'other', title: 'Other', types: ['x'] }
		withChannels([CHANNEL, other])
		const { wrapper } = await mountPage()

		await button(
			wrapper,
			'Edit',
			'[data-testid="api-product-channels"]',
		).trigger('click')
		expect(wrapper.find('[id^="apiProductChannels-types-"]').element.value).toBe(
			'nl.zaak.created\nnl.zaak.closed',
		)
		expect(button(wrapper, 'Save channel')).toBeTruthy()

		await fill(wrapper, { title: 'Zaken v2' })
		await submit(wrapper)

		expect(http.patch).toHaveBeenCalledWith(PRODUCT_URL, {
			channels: [{ ...CHANNEL, title: 'Zaken v2' }, other],
		})
		expect(button(wrapper, 'Add channel')).toBeTruthy()
	})

	it('clears a refusal when a channel is picked for editing', async () => {
		withChannels([CHANNEL])
		const { wrapper } = await mountPage()
		await fill(wrapper, { slug: 'Bad!' })
		await submit(wrapper)
		expect(
			wrapper
				.find('[data-testid="api-product-channels"] [role="alert"]')
				.exists(),
		).toBe(true)

		await button(
			wrapper,
			'Edit',
			'[data-testid="api-product-channels"]',
		).trigger('click')

		expect(
			wrapper
				.find('[data-testid="api-product-channels"] [role="alert"]')
				.exists(),
		).toBe(false)
	})

	it('removes a channel and empties the form when it was being edited', async () => {
		const other = { slug: 'other', title: 'Other', types: ['x'] }
		withChannels([CHANNEL, other])
		const { wrapper } = await mountPage()
		const section = '[data-testid="api-product-channels"]'

		await button(wrapper, 'Edit', section).trigger('click')
		await button(wrapper, 'Remove', section).trigger('click')
		await flushPromises()

		expect(http.patch).toHaveBeenCalledWith(PRODUCT_URL, { channels: [other] })
		expect(wrapper.find('[id^="apiProductChannels-slug-"]').element.value).toBe(
			'',
		)
		expect(button(wrapper, 'Add channel')).toBeTruthy()
	})

	it('keeps the form when another channel is removed', async () => {
		const other = { slug: 'other', title: 'Other', types: ['x'] }
		withChannels([CHANNEL, other])
		const { wrapper } = await mountPage()
		const section = wrapper.find('[data-testid="api-product-channels"]')

		await section
			.findAll('button.NcButton')
			.filter((b) => b.text() === 'Edit')[0]
			.trigger('click')
		await section
			.findAll('button.NcButton')
			.filter((b) => b.text() === 'Remove')[1]
			.trigger('click')
		await flushPromises()

		expect(http.patch).toHaveBeenCalledWith(PRODUCT_URL, { channels: [CHANNEL] })
		expect(wrapper.find('[id^="apiProductChannels-slug-"]').element.value).toBe(
			'zaken',
		)
	})
})

describe('ApiProductAnalyticsWidget usage split', () => {
	it('tables the usage per consumer and per endpoint, naming anonymous traffic', async () => {
		withChannels([], {
			...ANALYTICS,
			byConsumer: [
				{
					consumer: 'c-1',
					name: 'Partner',
					requestCount: 3,
					errorRate: 0.5,
					latency: { p50: 1, p95: 2, p99: 3 },
				},
				{ consumer: '', requestCount: 1, errorRate: 0 },
			],
			byEndpoint: [{ endpoint: '/zaken', requestCount: 7, errorRate: 0.1 }],
		})
		const wrapper = mount(ApiProductAnalyticsWidget, {
			props: { productId: 'p1' },
		})
		await flushPromises()

		const rows = (key) =>
			wrapper
				.find(`[data-testid="analytics-${key}"]`)
				.findAll('tbody tr')
				.map((row) =>
					row
						.findAll('th, td')
						.map((cell) => cell.text().trim())
						.join('|'),
				)
		const consumer = rows('consumer')
		expect(consumer).toHaveLength(2)
		expect(consumer[0]).toBe('Partner|3|50.00%|1 ms|2 ms|3 ms')
		expect(consumer[1]).toMatch(/^Anonymous\|1\|/)
		expect(rows('endpoint')[0]).toMatch(/^\/zaken\|7\|10/)
		expect(wrapper.find('[data-testid="analytics-consumer"]').text()).toContain(
			'Per consumer',
		)
	})

	it('says there was no traffic for an empty split', async () => {
		const wrapper = mount(ApiProductAnalyticsWidget, {
			props: { productId: 'p1' },
		})
		await flushPromises()

		for (const key of ['consumer', 'endpoint']) {
			expect(
				wrapper.find(`[data-testid="analytics-${key}"]`).text(),
			).toContain('No traffic in this period.')
		}
	})
})
