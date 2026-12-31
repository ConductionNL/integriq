// @vitest-environment jsdom

/*!
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * The developer portal page: products with tiers and deprecation, the
 * developer's applications with their subscriptions, creating an application
 * and requesting access.
 *
 * @spec openspec/specs/api-product-gateway/spec.md#requirement-a-developer-finds-the-published-api-products-req-devp-001
 * @spec openspec/specs/api-product-gateway/spec.md#requirement-a-developer-requests-access-for-their-own-application-req-devp-002
 */

import { enableAutoUnmount, flushPromises, mount } from '@vue/test-utils'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import DeveloperPortalPage from '@/views/DeveloperPortal/DeveloperPortalPage.vue'

const { get, post, showError, showSuccess } = vi.hoisted(() => ({
	get: vi.fn(),
	post: vi.fn(),
	showError: vi.fn(),
	showSuccess: vi.fn(),
}))
vi.mock('@nextcloud/axios', () => ({ default: { get, post } }))
vi.mock('@nextcloud/router', () => ({ generateUrl: (url) => url }))
vi.mock('@nextcloud/dialogs', () => ({ showError, showSuccess }))

vi.mock('@nextcloud/vue', async () => {
	const { defineComponent, h } = await import('vue')
	const stub = (name, props = []) =>
		defineComponent({
			name,
			props,
			emits: ['click', 'update:modelValue', 'keyup'],
			render() {
				return h(
					'div',
					{ class: name, onClick: () => this.$emit('click') },
					[this.$slots.default?.()],
				)
			},
		})
	return {
		NcButton: stub('NcButton', ['variant', 'disabled']),
		NcEmptyContent: stub('NcEmptyContent', ['name', 'description']),
		NcLoadingIcon: stub('NcLoadingIcon', ['size']),
		NcSelect: stub('NcSelect', ['modelValue', 'options', 'inputLabel', 'label']),
		NcTextField: stub('NcTextField', ['modelValue', 'label']),
	}
})

vi.mock('@/components/CredentialKeysPanel.vue', async () => {
	const { defineComponent, h } = await import('vue')
	return {
		default: defineComponent({
			name: 'CredentialKeysPanel',
			props: ['credentialsUrl'],
			render() {
				return h('p', { class: 'keys' }, this.credentialsUrl)
			},
		}),
	}
})

enableAutoUnmount(afterEach)

const PRODUCTS = [
	{
		id: 'p1',
		name: 'Zaken',
		version: 'v2',
		description: 'Cases',
		openApiUrl: 'https://example.com/zaken.json',
		defaultTier: 'gold',
		tiers: [{ name: 'free' }, { name: 'gold', requiresApproval: true }],
	},
	{
		id: 'p2',
		name: 'Old',
		status: 'deprecated',
		sunsetDate: '2027-01-31T00:00:00Z',
		tiers: [],
	},
	{ id: 'p3', name: 'Older', status: 'deprecated' },
]

const APPLICATIONS = [
	{
		id: 'app 1',
		name: 'My app',
		subscriptions: [
			{
				id: 's1',
				product: 'p1',
				tier: 'free',
				status: 'active',
				expiresAt: '2027-06-01',
			},
			{ id: 's2', product: 'gone', tier: 'gold', status: 'pending_approval' },
		],
	},
]

/**
 * Answer the product and application lists.
 *
 * @param {Array} products The products.
 * @param {Array} applications The applications.
 * @return {void}
 */
function answer(products, applications) {
	get.mockImplementation((url) =>
		Promise.resolve({
			data: { results: url.endsWith('/products') ? products : applications },
		}),
	)
}

/**
 * The stubbed button with this test id.
 *
 * @param {object} wrapper The page.
 * @param {string} id The data-testid.
 * @return {object} The button.
 */
function button(wrapper, id) {
	return wrapper
		.findAllComponents({ name: 'NcButton' })
		.find((b) => b.attributes('data-testid') === id)
}

beforeEach(() => {
	get.mockReset()
	post.mockReset()
	showError.mockReset()
	showSuccess.mockReset()
})

describe('DeveloperPortalPage', () => {
	it('shows the products with tiers, deprecation and API description link', async () => {
		answer(PRODUCTS, [])
		const wrapper = mount(DeveloperPortalPage)
		await flushPromises()

		const cards = wrapper.findAll('[data-testid="developer-portal-product"]')
		expect(cards).toHaveLength(3)
		expect(cards[0].text()).toContain('Tiers: free, gold (needs approval)')
		expect(cards[0].find('a').attributes('href')).toBe(
			'https://example.com/zaken.json',
		)
		expect(cards[0].find('a').text()).toBe('Read the API description of Zaken')
		expect(cards[1].text()).toContain('Deprecated: retired on 2027-01-31.')
		expect(cards[2].text()).toContain('Deprecated.')
		expect(cards[2].find('a').exists()).toBe(false)
		expect(wrapper.text()).toContain('You have no applications yet.')
		expect(wrapper.vm.productOptions).toEqual([
			{ id: 'p1', label: 'Zaken v2' },
			{ id: 'p2', label: 'Old' },
			{ id: 'p3', label: 'Older' },
		])
	})

	it('says when no products are published', async () => {
		answer([], [])
		const wrapper = mount(DeveloperPortalPage)
		await flushPromises()

		expect(wrapper.text()).toContain('No API products are published yet.')
	})

	it('lists the applications with their subscriptions and key panel', async () => {
		answer(PRODUCTS, APPLICATIONS)
		const wrapper = mount(DeveloperPortalPage)
		await flushPromises()

		const items = wrapper
			.findAll('[data-testid="developer-portal-application"] li')
			.map((li) => li.text().replace(/\s+/g, ' '))
		expect(items[0]).toBe('Zaken — free — Active (ends 2027-06-01)')
		expect(items[1]).toBe('gone — gold — Waiting for approval')
		expect(wrapper.find('.keys').text()).toBe(
			'/apps/integriq/api/portal/applications/{id}/keys',
		)
		expect(wrapper.vm.requests).toEqual({ 'app 1': { product: null, tier: '' } })
		expect(wrapper.vm.tierOptions({ id: 'p1' })).toEqual(['gold', 'free'])
		expect(
			button(wrapper, 'developer-portal-request-access').props('disabled'),
		).toBe(true)
	})

	it('shows why the portal could not be loaded', async () => {
		get.mockRejectedValue({
			response: { data: { error: 'Not a member of the developer group.' } },
		})
		const wrapper = mount(DeveloperPortalPage)
		await flushPromises()

		expect(
			wrapper.find('[data-testid="developer-portal-refused"]').exists(),
		).toBe(true)
		expect(wrapper.vm.refusal).toBe('Not a member of the developer group.')

		get.mockRejectedValue(new Error('down'))
		await wrapper.vm.load()
		expect(wrapper.vm.refusal).toBe('The developer portal could not be loaded.')
	})

	it('creates an application with the trimmed name and ignores a blank one', async () => {
		answer(PRODUCTS, [])
		post.mockResolvedValue({
			data: { id: 'a2', name: 'New', subscriptions: [] },
		})
		const wrapper = mount(DeveloperPortalPage)
		await flushPromises()

		wrapper.vm.newName = '   '
		await wrapper.vm.createApplication()
		expect(post).not.toHaveBeenCalled()

		wrapper.vm.newName = '  New '
		await button(wrapper, 'developer-portal-create-application').trigger('click')
		await flushPromises()
		expect(post).toHaveBeenCalledWith('/apps/integriq/api/portal/applications', {
			name: 'New',
		})
		expect(wrapper.vm.applications.map((a) => a.id)).toEqual(['a2'])
		expect(wrapper.vm.newName).toBe('')
		expect(showSuccess).toHaveBeenCalledWith('Application created.')
	})

	it('reports a failed create', async () => {
		answer(PRODUCTS, [])
		post.mockRejectedValue(new Error('down'))
		const wrapper = mount(DeveloperPortalPage)
		await flushPromises()

		wrapper.vm.newName = 'New'
		await wrapper.vm.createApplication()
		expect(showError).toHaveBeenCalledWith(
			'The application could not be created.',
		)
		expect(wrapper.vm.busy).toBe(false)
	})

	it('requests access for the chosen product and tier, then reloads', async () => {
		answer(PRODUCTS, APPLICATIONS)
		post.mockResolvedValue({ status: 202, data: {} })
		const wrapper = mount(DeveloperPortalPage)
		await flushPromises()
		wrapper.vm.requests['app 1'].product = { id: 'p1', label: 'Zaken v2' }
		wrapper.vm.requests['app 1'].tier = 'gold'
		get.mockClear()

		await wrapper.vm.requestAccess(APPLICATIONS[0])
		await flushPromises()

		expect(post).toHaveBeenCalledWith(
			'/apps/integriq/api/portal/applications/app%201/subscriptions',
			{
				productId: 'p1',
				tier: 'gold',
			},
		)
		expect(showSuccess).toHaveBeenCalledWith(
			"Access requested. The product's approvers have been asked.",
		)
		expect(get).toHaveBeenCalledTimes(2)
		expect(wrapper.vm.requests['app 1'].product).toEqual({
			id: 'p1',
			label: 'Zaken v2',
		})
	})

	it('reports a refused access request with the server reason', async () => {
		answer(PRODUCTS, APPLICATIONS)
		post.mockRejectedValue({ response: { data: { error: 'Tier unknown.' } } })
		const wrapper = mount(DeveloperPortalPage)
		await flushPromises()

		await wrapper.vm.requestAccess(APPLICATIONS[0])
		expect(post).toHaveBeenCalledWith(expect.any(String), {
			productId: undefined,
			tier: '',
		})
		expect(showError).toHaveBeenCalledWith('Tier unknown.')
	})

	it('reports a failed create with the server reason', async () => {
		answer(PRODUCTS, [])
		post.mockRejectedValue({ response: { data: { error: 'Name taken' } } })
		const wrapper = mount(DeveloperPortalPage)
		await flushPromises()

		wrapper.vm.newName = 'X'
		await wrapper.vm.createApplication()
		expect(showError).toHaveBeenCalledWith('Name taken')
		expect(wrapper.vm.busy).toBe(false)
	})

	it('says access was granted when the request answers 200', async () => {
		answer(PRODUCTS, APPLICATIONS)
		post.mockResolvedValue({ status: 200, data: {} })
		const wrapper = mount(DeveloperPortalPage)
		await flushPromises()
		wrapper.vm.requests['app 1'].product = { id: 'p1', label: 'Zaken v2' }
		wrapper.vm.requests['app 1'].tier = 'free'

		await wrapper.vm.requestAccess(APPLICATIONS[0])
		expect(showSuccess).toHaveBeenCalledWith('Access granted.')
	})

	it('reports a failed access request without a server reason', async () => {
		answer(PRODUCTS, APPLICATIONS)
		post.mockRejectedValue(new Error('down'))
		const wrapper = mount(DeveloperPortalPage)
		await flushPromises()

		await wrapper.vm.requestAccess(APPLICATIONS[0])
		expect(showError).toHaveBeenCalledWith(
			'The access request could not be saved.',
		)
		expect(wrapper.vm.busy).toBe(false)
	})

	it('shows an unknown subscription status as it is', async () => {
		answer(PRODUCTS, APPLICATIONS)
		const wrapper = mount(DeveloperPortalPage)
		await flushPromises()

		expect(wrapper.vm.statusLabel('mystery')).toBe('mystery')
	})
})
