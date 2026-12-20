// @vitest-environment jsdom

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * DeveloperPortalPage: lists public API products and the developer's own
 * applications from the portal routes, creates applications and requests
 * access (202 = approval asked, 200/201 = granted). A refused load shows the
 * server's reason instead of the page.
 *
 * @spec openspec/specs/api-product-gateway/spec.md#requirement-a-developer-finds-the-published-api-products-req-devp-001
 * @spec openspec/specs/api-product-gateway/spec.md#requirement-a-developer-requests-access-for-their-own-application-req-devp-002
 */
import { flushPromises, mount } from '@vue/test-utils'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import DeveloperPortalPage from '@/views/DeveloperPortal/DeveloperPortalPage.vue'

const { get, post, showError, showSuccess } = vi.hoisted(() => ({
	get: vi.fn(),
	post: vi.fn(),
	showError: vi.fn(),
	showSuccess: vi.fn(),
}))
vi.mock('@nextcloud/axios', () => ({ default: { get, post } }))
vi.mock('@nextcloud/dialogs', () => ({ showError, showSuccess }))
vi.mock('@nextcloud/router', () => ({ generateUrl: (u) => u }))
vi.mock('@/components/CredentialKeysPanel.vue', () => ({
	default: {
		name: 'CredentialKeysPanel',
		props: ['credentialsUrl'],
		template: '<i />',
	},
}))
vi.mock('@nextcloud/vue', async () => {
	const { defineComponent, h } = await import('vue')
	const box = (name) =>
		defineComponent({
			name,
			props: ['name', 'description'],
			render() {
				return h('div', { 'data-c': name }, [
					this.description,
					this.$slots.default?.(),
				])
			},
		})
	return {
		NcLoadingIcon: box('NcLoadingIcon'),
		NcEmptyContent: box('NcEmptyContent'),
		NcSelect: defineComponent({
			name: 'NcSelect',
			props: ['modelValue', 'options'],
			render: () => h('div', { 'data-c': 'NcSelect' }),
		}),
		NcTextField: defineComponent({
			name: 'NcTextField',
			props: ['modelValue'],
			emits: ['update:modelValue'],
			render() {
				return h('input', {
					value: this.modelValue,
					onInput: (e) => this.$emit('update:modelValue', e.target.value),
				})
			},
		}),
		NcButton: defineComponent({
			name: 'NcButton',
			props: ['disabled'],
			emits: ['click'],
			render() {
				return h(
					'button',
					{ disabled: this.disabled, onClick: () => this.$emit('click') },
					this.$slots.default?.(),
				)
			},
		}),
	}
})

const product = {
	id: 'p1',
	name: 'Zaken',
	version: 'v2',
	status: 'deprecated',
	sunsetDate: '2027-03-01T00:00:00Z',
	description: 'Case API',
	openApiUrl: 'https://example.test/openapi.json',
	defaultTier: 'gold',
	tiers: [
		{ name: 'silver', requiresApproval: false },
		{ name: 'gold', requiresApproval: true },
	],
}
const application = {
	id: 'a1',
	name: 'My app',
	subscriptions: [
		{
			id: 's1',
			product: 'p1',
			tier: 'gold',
			status: 'pending_approval',
			expiresAt: '2027-01-01',
		},
	],
}

function loaded (products = [product], applications = [application]) {
	get.mockImplementation((url) =>
		Promise.resolve({
			data: { results: url.endsWith('/products') ? products : applications },
		}),
	)
}

async function mountPage () {
	const w = mount(DeveloperPortalPage)
	await flushPromises()
	return w
}

describe('DeveloperPortalPage', () => {
	beforeEach(() => vi.clearAllMocks())

	it('lists products with deprecation, tiers and the API description link', async () => {
		loaded()
		const w = await mountPage()
		const card = w.find('[data-testid="developer-portal-product"]')
		expect(card.text()).toContain('Zaken')
		expect(card.text()).toContain('Deprecated: retired on 2027-03-01.')
		expect(card.text()).toContain('silver, gold (needs approval)')
		expect(card.find('a').attributes('href')).toBe(
			'https://example.test/openapi.json',
		)
	})

	it('shows the plain deprecation text without a sunset date and the empty hints', async () => {
		loaded([{ ...product, sunsetDate: null }], [])
		const w = await mountPage()
		expect(w.text()).toContain('Deprecated.')
		expect(w.text()).not.toContain('retired on')
		expect(w.text()).toContain('You have no applications yet')
		loaded([], [])
		const empty = await mountPage()
		expect(empty.text()).toContain('No API products are published yet.')
	})

	it('shows each application subscription with product name, tier and status label', async () => {
		loaded()
		const w = await mountPage()
		const app = w.find('[data-testid="developer-portal-application"]')
		expect(app.text()).toContain('Zaken — gold — Waiting for approval')
		expect(app.text()).toContain('ends 2027-01-01')
		expect(w.vm.productName('unknown')).toBe('unknown')
		expect(w.vm.statusLabel('mystery')).toBe('mystery')
		expect(w.vm.tierOptions({ id: 'p1' })).toEqual(['gold', 'silver'])
	})

	it('shows the server refusal instead of the page when loading fails', async () => {
		get.mockRejectedValue({ response: { data: { error: 'Not a developer' } } })
		const w = await mountPage()
		expect(w.find('[data-testid="developer-portal-refused"]').text()).toContain(
			'Not a developer',
		)
		expect(w.find('[data-testid="developer-portal-products"]').exists()).toBe(
			false,
		)

		get.mockRejectedValue(new Error('boom'))
		const generic = await mountPage()
		expect(generic.text()).toContain('The developer portal could not be loaded.')
	})

	it('creates an application and clears the name; ignores a blank name', async () => {
		loaded()
		post.mockResolvedValue({
			data: { id: 'a2', name: 'New', subscriptions: [] },
		})
		const w = await mountPage()
		const create = w.find('[data-testid="developer-portal-create-application"]')
		expect(create.attributes('disabled')).toBeDefined()
		await w.vm.createApplication()
		expect(post).not.toHaveBeenCalled()

		await w.find('input').setValue('  New  ')
		await w
			.find('[data-testid="developer-portal-create-application"]')
			.trigger('click')
		await flushPromises()
		expect(post).toHaveBeenCalledWith('/apps/integriq/api/portal/applications', {
			name: 'New',
		})
		expect(
			w.findAll('[data-testid="developer-portal-application"]'),
		).toHaveLength(2)
		expect(w.vm.newName).toBe('')
		expect(showSuccess).toHaveBeenCalledWith('Application created.')
	})

	it('reports a failed application creation', async () => {
		loaded()
		post.mockRejectedValue({ response: { data: { error: 'Name taken' } } })
		const w = await mountPage()
		await w.find('input').setValue('X')
		await w.vm.createApplication()
		expect(showError).toHaveBeenCalledWith('Name taken')
		expect(w.vm.busy).toBe(false)
	})

	it('requests access: 202 says approvers were asked, 200 says granted, then reloads', async () => {
		loaded()
		const w = await mountPage()
		w.vm.requests.a1 = { product: { id: 'p1' }, tier: 'silver' }
		post.mockResolvedValue({ status: 202 })
		await w.vm.requestAccess(application)
		expect(post).toHaveBeenCalledWith(
			'/apps/integriq/api/portal/applications/a1/subscriptions',
			{ productId: 'p1', tier: 'silver' },
		)
		expect(showSuccess).toHaveBeenLastCalledWith(
			"Access requested. The product's approvers have been asked.",
		)
		post.mockResolvedValue({ status: 200 })
		await w.vm.requestAccess(application)
		expect(showSuccess).toHaveBeenLastCalledWith('Access granted.')
		expect(get).toHaveBeenCalledTimes(6)
	})

	it('reports a failed access request with the server reason or a fallback', async () => {
		loaded()
		const w = await mountPage()
		w.vm.requests.a1 = { product: { id: 'p1' }, tier: '' }
		post.mockRejectedValueOnce({ response: { data: { error: 'Tier closed' } } })
		await w.vm.requestAccess(application)
		expect(showError).toHaveBeenLastCalledWith('Tier closed')
		post.mockRejectedValueOnce(new Error('x'))
		await w.vm.requestAccess(application)
		expect(showError).toHaveBeenLastCalledWith(
			'The access request could not be saved.',
		)
	})
})
