// @vitest-environment jsdom

/*!
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * SourceFormFields' "Each user's own account" switch (sources-per-user-oauth):
 * a per-user source opens with the switch on and loads the broker's OAuth 2.0
 * providers, switching clears the shared credential reference either way,
 * picking a provider writes `credentialRef = { provider, perUser: true }`,
 * and a failing catalogue leaves an empty picker.
 *
 * @spec openspec/changes/archive/2026-11-30-sources-per-user-oauth/specs/http-call-engine/spec.md#requirement-a-source-can-call-with-the-signed-in-users-own-account-req-puoa-001
 */

import { flushPromises, mount } from '@vue/test-utils'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import SourceFormFields from '@/modals/v2/SourceFormFields.vue'

const { get } = vi.hoisted(() => ({ get: vi.fn() }))
vi.mock('@nextcloud/axios', () => ({ default: { get } }))

vi.mock('@nextcloud/vue', async () => {
	const { defineComponent, h } = await import('vue')
	const field = (name) =>
		defineComponent({
			name,
			props: ['modelValue', 'label', 'inputLabel', 'options', 'id', 'inputId'],
			emits: ['update:modelValue'],
			render() {
				return h('div', { class: name })
			},
		})
	return {
		NcTextField: field('NcTextField'),
		NcSelect: field('NcSelect'),
		NcCheckboxRadioSwitch: field('NcCheckboxRadioSwitch'),
		NcPasswordField: field('NcPasswordField'),
		NcButton: field('NcButton'),
	}
})

vi.mock('@conduction/nextcloud-vue', async () => {
	const { defineComponent, h } = await import('vue')
	return {
		CnFieldHelper: defineComponent({
			name: 'CnFieldHelper',
			render: () => h('span'),
		}),
	}
})

const FIELDS = [
	{ key: 'name', widget: 'text' },
	{ key: 'type', widget: 'select' },
	{ key: 'configuration', widget: 'json' },
	{ key: 'auth', widget: 'select' },
	{ key: 'apikey', widget: 'text' },
]

/**
 * Mount the fields over a form value, recording every write.
 *
 * @param {object} formData the source being edited
 * @param {Array} fields the field descriptors
 * @return {{wrapper: object, writes: Array}} the wrapper and the writes
 */
function mountFields(formData = {}, fields = FIELDS) {
	const writes = []
	const wrapper = mount(SourceFormFields, {
		props: {
			fields,
			formData,
			updateField: (key, value) => writes.push([key, value]),
		},
	})
	return { wrapper, writes }
}

const PROVIDERS_URL = '/apps/openregister/api/credentials/providers'
const CATALOGUE = [
	{ identifier: 'google', title: 'Google', kind: 'oauth2-token-set' },
	{ identifier: 'github', kind: 'oauth2-token-set' },
	{ identifier: 'mollie', title: 'Mollie', kind: 'api-key' },
	{ identifier: '', title: 'Nameless', kind: 'oauth2-token-set' },
	null,
]

/**
 * Answer the provider catalogue with the given data, and the credential list empty.
 *
 * @param {unknown} providers The catalogue answer, or an Error to reject with.
 */
function serve(providers) {
	get.mockImplementation(async (url) => {
		if (url.endsWith(PROVIDERS_URL)) {
			if (providers instanceof Error) throw providers
			return { data: providers }
		}
		return { data: { results: [] } }
	})
}

/**
 * The number of catalogue reads so far.
 *
 * @return {number} The count.
 */
function catalogueReads() {
	return get.mock.calls.filter(([url]) => url.endsWith(PROVIDERS_URL)).length
}

/**
 * A per-user source over the given provider.
 *
 * @param {string} provider The provider slug.
 * @return {object} The form data.
 */
function perUserSource(provider) {
	return {
		type: 'api',
		configuration: {
			base: 'https://api.example',
			authentication: { credentialRef: { provider, perUser: true } },
		},
	}
}

describe('SourceFormFields per-user account', () => {
	beforeEach(() => {
		get.mockReset()
		vi.spyOn(console, 'warn').mockImplementation(() => {})
	})
	afterEach(() => {
		vi.restoreAllMocks()
	})

	it('opens a per-user source with the switch on and only OAuth 2.0 providers offered', async () => {
		serve({ results: CATALOGUE })
		const { wrapper } = mountFields(perUserSource('google'))
		expect(wrapper.vm.perUserProvidersLoading).toBe(true)
		await flushPromises()

		expect(catalogueReads()).toBe(1)
		expect(wrapper.vm.perUserEnabled).toBe(true)
		expect(wrapper.vm.perUserProvidersLoading).toBe(false)
		expect(wrapper.vm.perUserProviders).toEqual([
			{ id: 'google', label: 'Google' },
			{ id: 'github', label: 'github' },
		])
		expect(wrapper.vm.selectedPerUserProvider).toEqual({
			id: 'google',
			label: 'Google',
		})
		expect(wrapper.text()).toContain('Account provider')
		expect(
			wrapper.find('label[for="cn-source-form-credentialref"]').exists(),
		).toBe(false)
	})

	it('shows a stored provider the catalogue lacks as its id, and reads a bare list', async () => {
		serve(CATALOGUE)
		const { wrapper } = mountFields(perUserSource('azure'))
		await flushPromises()

		expect(wrapper.vm.perUserProviders.map((option) => option.id)).toEqual([
			'google',
			'github',
		])
		expect(wrapper.vm.selectedPerUserProvider).toEqual({
			id: 'azure',
			label: 'azure',
		})
	})

	it('does not load the catalogue for a shared-credential source until the switch is turned on', async () => {
		serve({ results: CATALOGUE })
		const configuration = {
			base: 'https://api.example',
			authentication: { credentialRef: { credentialId: 'cred-1' } },
		}
		const { wrapper, writes } = mountFields({ type: 'api', configuration })
		await flushPromises()
		expect(catalogueReads()).toBe(0)
		expect(wrapper.vm.selectedPerUserProvider).toBeNull()

		wrapper.vm.onTogglePerUser(true)
		await flushPromises()

		expect(catalogueReads()).toBe(1)
		expect(wrapper.vm.perUserEnabled).toBe(true)
		expect(writes).toEqual([['configuration', { base: 'https://api.example' }]])

		wrapper.vm.onTogglePerUser(false)
		wrapper.vm.onTogglePerUser(true)
		await flushPromises()
		expect(catalogueReads()).toBe(1)
		expect(wrapper.vm.perUserEnabled).toBe(true)
		expect(writes).toHaveLength(3)
	})

	it('switching off clears the per-user reference too, so the source never carries both', async () => {
		serve({ results: CATALOGUE })
		const { wrapper, writes } = mountFields(perUserSource('google'))
		await flushPromises()

		wrapper.vm.onTogglePerUser(false)

		expect(wrapper.vm.perUserEnabled).toBe(false)
		expect(writes).toEqual([['configuration', { base: 'https://api.example' }]])
		expect(catalogueReads()).toBe(1)
	})

	it('picking a provider writes the per-user reference, keeping the rest; an empty pick writes nothing', async () => {
		serve({ results: CATALOGUE })
		const { wrapper, writes } = mountFields(perUserSource('google'))
		await flushPromises()

		wrapper.vm.onPerUserProviderPick(null)
		wrapper.vm.onPerUserProviderPick({ label: 'no id' })
		expect(writes).toEqual([])

		wrapper.vm.onPerUserProviderPick({ id: 'github', label: 'github' })
		expect(writes).toEqual([
			[
				'configuration',
				{
					base: 'https://api.example',
					authentication: {
						credentialRef: { provider: 'github', perUser: true },
					},
				},
			],
		])
	})

	it('a failing catalogue leaves an empty picker and warns', async () => {
		serve(new Error('broker down'))
		const { wrapper } = mountFields(perUserSource('google'))
		await flushPromises()

		expect(wrapper.vm.perUserProviders).toEqual([])
		expect(wrapper.vm.perUserProvidersLoading).toBe(false)
		expect(console.warn).toHaveBeenCalledWith(
			'[SourceFormFields] provider catalogue fetch failed',
			expect.any(Error),
		)
		expect(wrapper.vm.selectedPerUserProvider).toEqual({
			id: 'google',
			label: 'google',
		})
	})
})
