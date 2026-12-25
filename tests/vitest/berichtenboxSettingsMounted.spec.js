// @vitest-environment jsdom

/*!
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * The Berichtenbox connection section, mounted (adminSettingsPanels.spec.js
 * and berichtenboxSaveGolden.spec.js drive its methods without a template):
 * what it shows for a live or simulated connection and each certificate
 * state, the values typed in every field reaching the PUT, a new certificate
 * and adapter token sent only when filled in, and the server's field errors
 * shown next to the field they name.
 *
 * @spec openspec/changes/berichtenbox-digital-post-adapter/specs/digital-post-adapter/spec.md#requirement-one-provider-seam-with-log-berichtenbox-and-postex-bindings-req-dpa-001
 */

import { flushPromises, mount } from '@vue/test-utils'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import BerichtenboxSettings from '@/views/admin/BerichtenboxSettings.vue'

const { get, put, toast } = vi.hoisted(() => ({
	get: vi.fn(),
	put: vi.fn(),
	toast: { showError: vi.fn(), showSuccess: vi.fn(), showWarning: vi.fn() },
}))
vi.mock('@nextcloud/axios', () => ({ default: { get, put } }))
vi.mock('@nextcloud/dialogs', () => toast)
vi.mock('@nextcloud/router', () => ({
	generateUrl: (url, params) =>
		url.replace(/\{(\w+)\}/g, (m, k) => (params && k in params ? params[k] : m)),
}))
vi.mock('@nextcloud/vue', async () => {
	const { defineComponent, h } = await import('vue')
	const field = (name) =>
		defineComponent({
			name,
			props: ['modelValue', 'label', 'helperText', 'error', 'placeholder'],
			emits: ['update:modelValue'],
			render() {
				return h('input', {
					class: name,
					value: this.modelValue,
					onInput: (event) =>
						this.$emit('update:modelValue', event.target.value),
				})
			},
		})
	return {
		NcTextField: field('NcTextField'),
		NcPasswordField: field('NcPasswordField'),
		NcButton: defineComponent({
			name: 'NcButton',
			props: ['disabled', 'variant'],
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

const URL = '/apps/integriq/api/admin/berichtenbox/berichtenbox'
const SOURCE = {
	senderOin: '00000001234567890000',
	adapterUrl: 'https://ebms.example/service/rest/v19/ebms',
	cpaId: 'cpa-1',
	berichtTypes: { besluit: 'BESL' },
	adapterToken: 'set',
	certificate: {
		configured: true,
		usable: true,
		subject: 'CN=Gemeente X',
		serialNumber: '00000001234567890000',
		validTo: '2027-06-30T23:59:59Z',
	},
}

/** The app's global translate, as main.js installs it. */
const options = {
	global: {
		mocks: {
			t: (_app, text, vars = {}) =>
				text.replace(/\{(\w+)\}/g, (m, k) =>
					k in vars ? String(vars[k]) : m,
				),
		},
	},
}

/**
 * Mount the section after the GET answered.
 *
 * @param {object} data The GET answer.
 * @return {Promise<object>} The wrapper.
 */
async function mounted(data = { live: true, source: SOURCE }) {
	get.mockResolvedValue({ data })
	const wrapper = mount(BerichtenboxSettings, options)
	await flushPromises()
	return wrapper
}

const byId = (wrapper, id) => wrapper.find(`[data-testid="${id}"]`)

beforeEach(() => {
	get.mockReset()
	put.mockReset()
	for (const fn of Object.values(toast)) fn.mockReset()
})

describe('BerichtenboxSettings, mounted', () => {
	it('shows the stored connection, live, with its certificate', async () => {
		const wrapper = await mounted()

		expect(byId(wrapper, 'admin-berichtenbox-live').text()).toBe(
			'Live: letters are sent to Logius.',
		)
		expect(byId(wrapper, 'admin-berichtenbox-senderOin').element.value).toBe(
			SOURCE.senderOin,
		)
		expect(byId(wrapper, 'admin-berichtenbox-type-besluit').element.value).toBe(
			'BESL',
		)
		expect(byId(wrapper, 'admin-berichtenbox-certificate-state').text()).toBe(
			'Stored: CN=Gemeente X, OIN 00000001234567890000, valid until 2027-06-30. Paste a new one to replace it.',
		)
		expect(
			wrapper
				.findAllComponents({ name: 'NcPasswordField' })
				.at(1)
				.props('placeholder'),
		).toBe('Configured (leave blank to keep unchanged)')
	})

	it('says a connection is simulated and names a missing or broken certificate', async () => {
		let wrapper = await mounted({ live: false, source: null })
		expect(byId(wrapper, 'admin-berichtenbox-live').text()).toContain('Not live')
		expect(byId(wrapper, 'admin-berichtenbox-certificate-state').text()).toBe(
			'No certificate stored: every letter is refused.',
		)

		wrapper = await mounted({
			live: true,
			source: {
				certificate: { configured: true, usable: false, error: 'expired' },
			},
		})
		expect(byId(wrapper, 'admin-berichtenbox-certificate-state').text()).toBe(
			'The stored certificate cannot be used: expired',
		)
		expect(
			wrapper
				.findAllComponents({ name: 'NcPasswordField' })
				.at(1)
				.props('placeholder'),
		).toBe('Not configured')
	})

	it('saves every value typed in the form, the new certificate and the adapter token', async () => {
		put.mockResolvedValue({
			data: { live: true, source: SOURCE, warnings: ['Expires soon'] },
		})
		const wrapper = await mounted({ live: true, source: null })

		await byId(wrapper, 'admin-berichtenbox-senderOin').setValue('0001')
		await byId(wrapper, 'admin-berichtenbox-wusEndpoint').setValue(
			'https://wus.example',
		)
		await byId(wrapper, 'admin-berichtenbox-type-statutory').setValue('WET')
		await byId(wrapper, 'admin-berichtenbox-certificate').setValue('CERT')
		await byId(wrapper, 'admin-berichtenbox-key').setValue('KEY')
		await byId(wrapper, 'admin-berichtenbox-ca').setValue('CA')
		const [passphrase, token] = wrapper.findAll('input.NcPasswordField')
		await passphrase.setValue('secret')
		await token.setValue('tok')

		await byId(wrapper, 'admin-berichtenbox-save').trigger('click')
		await flushPromises()

		expect(put).toHaveBeenCalledWith(
			URL,
			expect.objectContaining({
				senderOin: '0001',
				wusEndpoint: 'https://wus.example',
				berichtTypes: expect.objectContaining({ statutory: 'WET' }),
				certificate: {
					certificatePem: 'CERT',
					privateKeyPem: 'KEY',
					passphrase: 'secret',
					caBundlePem: 'CA',
				},
				adapterToken: 'tok',
			}),
		)
		expect(toast.showSuccess).toHaveBeenCalledWith(
			'Berichtenbox settings saved.',
		)
		expect(toast.showWarning).toHaveBeenCalledWith('Expires soon')
		expect(byId(wrapper, 'admin-berichtenbox-certificate').element.value).toBe(
			'',
		)
	})

	it('shows the field errors the server names next to their fields', async () => {
		put.mockRejectedValue({
			response: {
				data: {
					fieldErrors: {
						senderOin: 'Not 20 digits',
						berichtTypes: 'Too long',
						certificate: 'Key does not match',
					},
					errors: ['OIN invalid', 'Key mismatch'],
				},
			},
		})
		const wrapper = await mounted()

		await byId(wrapper, 'admin-berichtenbox-save').trigger('click')
		await flushPromises()

		const oin = wrapper
			.findAllComponents({ name: 'NcTextField' })
			.find(
				(c) =>
					c.attributes('data-testid') === 'admin-berichtenbox-senderOin',
			)
		expect(oin.props('helperText')).toBe('Not 20 digits')
		expect(oin.props('error')).toBe(true)
		expect(
			wrapper.findAll('[role="alert"]').map((alert) => alert.text()),
		).toEqual(['Too long', 'Key does not match'])
		expect(toast.showError).toHaveBeenCalledWith('OIN invalid Key mismatch')
		expect(put.mock.calls[0][1].certificate).toBeUndefined()
		expect(put.mock.calls[0][1].adapterToken).toBeUndefined()
	})

	it('says loading failed, but keeps the live flag a missing connection reports', async () => {
		get.mockRejectedValue(new Error('down'))
		let wrapper = mount(BerichtenboxSettings, options)
		await flushPromises()
		expect(toast.showError).toHaveBeenCalledWith(
			'Failed to load the Berichtenbox settings.',
		)
		expect(byId(wrapper, 'admin-berichtenbox-save').exists()).toBe(true)

		toast.showError.mockReset()
		get.mockRejectedValue({ response: { status: 404, data: { live: true } } })
		wrapper = mount(BerichtenboxSettings, options)
		await flushPromises()
		expect(toast.showError).not.toHaveBeenCalled()
		expect(byId(wrapper, 'admin-berichtenbox-live').text()).toBe(
			'Live: letters are sent to Logius.',
		)
	})
})
