// @vitest-environment jsdom

/*!
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * "Connect a bank account" on the Bank feeds page (psd2-ais-bank-feed-connector,
 * #2174 row id-psd2). The three /api/psd2 routes had no caller in src/. These
 * tests mount the real dialog and assert what it sends: a PSD2 source by its
 * uuid, the bank's code and this page as the return address; that a bank
 * return is forwarded to the callback only when this browser went to the
 * bank; and that the callback's return reads the accounts.
 *
 * @spec openspec/specs/psd2-ais-bank-feed-connector/spec.md#requirement-redirect-based-sca-consent-flow-req-002
 */

import { flushPromises, mount } from '@vue/test-utils'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import BankConnectDialog from '@/dialogs/BankConnectDialog.vue'
import {
	bankReturnTarget,
	consentReturn,
	markPending,
	psd2SourceOptions,
	returnUrl,
} from '@/dialogs/bankConnect.js'

const { get, post } = vi.hoisted(() => ({ get: vi.fn(), post: vi.fn() }))
vi.mock('@nextcloud/axios', () => ({ default: { get, post } }))
vi.mock('@nextcloud/router', () => ({
	generateUrl: (url, params = {}) =>
		url.replace(/\{(\w+)\}/g, (_m, key) => String(params[key] ?? '')),
}))

vi.mock('@conduction/nextcloud-vue', async () => ({
	CnDialog: (await import('@nextcloud/vue')).CnDialog,
}))
vi.mock('@nextcloud/vue', async () => {
	const { defineComponent, h } = await import('vue')
	const stub = (name, props = []) =>
		defineComponent({
			name,
			props,
			emits: ['click', 'update:modelValue', 'update:open'],
			render() {
				return h(
					'div',
					{ class: name, onClick: () => this.$emit('click') },
					[this.$slots.default?.(), this.$slots.actions?.()],
				)
			},
		})
	return {
		NcButton: stub('NcButton', ['variant', 'disabled']),
		CnDialog: stub('CnDialog', ['open', 'name', 'size']),
		NcNoteCard: stub('NcNoteCard', ['type']),
		NcSelect: stub('NcSelect', [
			'modelValue',
			'options',
			'inputLabel',
			'loading',
		]),
		NcTextField: stub('NcTextField', ['modelValue', 'label', 'helperText']),
	}
})

/**
 * A minimal session storage.
 *
 * @return {Storage} the store
 */
function memoryStorage() {
	const items = {}
	return {
		getItem: (key) => (key in items ? items[key] : null),
		setItem: (key, value) => {
			items[key] = String(value)
		},
		removeItem: (key) => {
			delete items[key]
		},
	}
}

const SOURCES = {
	results: [
		{ '@self': { id: 'src-uuid-1' }, name: 'Bank data provider', type: 'psd2' },
		{
			'@self': { id: 'src-uuid-2' },
			name: 'Disabled provider',
			type: 'psd2',
			isEnabled: false,
		},
		{ '@self': { id: 'src-uuid-3' }, name: 'Some API', type: 'api' },
	],
}

describe('the bank connect helpers', () => {
	it('offers only enabled PSD2 sources, by uuid', () => {
		expect(psd2SourceOptions(SOURCES)).toEqual([
			{ id: 'src-uuid-1', label: 'Bank data provider' },
		])
		expect(psd2SourceOptions(null)).toEqual([])
	})

	it('returns to this page without an earlier return or bank reference', () => {
		expect(
			returnUrl(
				'https://nc.example/apps/integriq/bank-feeds?connectionId=x&consent=granted&ref=R&page=2#top',
			),
		).toBe('https://nc.example/apps/integriq/bank-feeds?page=2')
	})

	it('reads a granted return, and nothing else', () => {
		expect(consentReturn('?connectionId=c-1&consent=granted')).toBe('c-1')
		expect(consentReturn('?connectionId=c-1')).toBeNull()
		expect(consentReturn('?consent=granted')).toBeNull()
	})

	it('forwards a bank reference to the callback only after this browser went to the bank, once', () => {
		const storage = memoryStorage()
		const callback = '/apps/integriq/api/psd2/callback'
		expect(bankReturnTarget('?ref=REQ-1', storage, callback)).toBeNull()
		markPending(storage, 'c-1')
		expect(bankReturnTarget('?page=2', storage, callback)).toBeNull()
		expect(bankReturnTarget('?ref=REQ 1', storage, callback)).toBe(
			'/apps/integriq/api/psd2/callback?ref=REQ%201',
		)
		expect(bankReturnTarget('?ref=REQ-1', storage, callback)).toBeNull()
	})
})

describe('the dialog', () => {
	let assign

	beforeEach(() => {
		get.mockReset()
		post.mockReset()
		assign = vi.fn()
		vi.stubGlobal('location', {
			href: 'https://nc.example/apps/integriq/bank-feeds',
			assign,
		})
	})

	afterEach(() => {
		vi.unstubAllGlobals()
	})

	it('asks for PSD2 sources, picks the only one, and goes to the bank with this page as the return', async () => {
		get.mockResolvedValue({ data: SOURCES })
		post.mockResolvedValue({
			data: {
				redirectUrl: 'https://bank.example/sca/REQ-1',
				reference: 'REQ-1',
				connectionId: 'c-1',
			},
		})
		const wrapper = mount(BankConnectDialog, { props: { open: true } })
		await flushPromises()

		expect(get.mock.calls[0][1].params).toEqual({ type: 'psd2', _limit: 500 })
		expect(wrapper.vm.selectedSource).toEqual({
			id: 'src-uuid-1',
			label: 'Bank data provider',
		})
		expect(wrapper.vm.canConnect).toBe(false)

		wrapper.vm.institutionId = ' SANDBOX_BANK '
		await wrapper.vm.connect()

		expect(post).toHaveBeenCalledWith('/apps/integriq/api/psd2/connect', {
			sourceSlug: 'src-uuid-1',
			institutionId: 'SANDBOX_BANK',
			redirectUrl: 'https://nc.example/apps/integriq/bank-feeds',
		})
		expect(assign).toHaveBeenCalledWith('https://bank.example/sca/REQ-1')
	})

	it('says why the connection could not start', async () => {
		get.mockResolvedValue({ data: SOURCES })
		post.mockRejectedValue({
			response: {
				data: {
					error: 'PSD2 source "x" is disabled. Enable it before connecting bank accounts.',
				},
			},
		})
		const wrapper = mount(BankConnectDialog, { props: { open: true } })
		await flushPromises()
		wrapper.vm.institutionId = 'X'
		await wrapper.vm.connect()
		await flushPromises()

		expect(assign).not.toHaveBeenCalled()
		expect(wrapper.find('[data-testid="bank-connect-error"]').text()).toContain(
			'is disabled',
		)
	})

	it('says when there is no PSD2 source yet', async () => {
		get.mockResolvedValue({ data: { results: [] } })
		const wrapper = mount(BankConnectDialog, { props: { open: true } })
		await flushPromises()
		expect(wrapper.find('[data-testid="bank-connect-no-source"]').exists()).toBe(
			true,
		)
	})

	it('back from the bank, reads and lists the accounts of the new connection', async () => {
		post.mockResolvedValue({
			data: {
				accounts: [
					{
						iban: 'NL00BANK0000000001',
						currency: 'EUR',
						aggregatorAccountId: 'A-1',
					},
				],
			},
		})
		const wrapper = mount(BankConnectDialog, {
			props: { open: true, connectionId: 'c-1' },
		})
		await flushPromises()

		expect(get).not.toHaveBeenCalled()
		expect(post).toHaveBeenCalledWith(
			'/apps/integriq/api/psd2/connections/c-1/accounts',
		)
		expect(wrapper.find('[data-testid="bank-connect-granted"]').exists()).toBe(
			true,
		)
		expect(
			wrapper.find('[data-testid="bank-connect-accounts"]').text(),
		).toContain('NL00BANK0000000001')
	})

	it('connects with the source and bank picked and typed in the form', async () => {
		get.mockResolvedValue({ data: SOURCES })
		post.mockResolvedValue({
			data: { redirectUrl: 'https://bank.example/sca/R', connectionId: 'c' },
		})
		const wrapper = mount(BankConnectDialog, { props: { open: false } })
		await wrapper.setProps({ open: true })
		await flushPromises()
		const pick = (testid, value) =>
			['NcSelect', 'NcTextField']
				.flatMap((name) => wrapper.findAllComponents({ name }))
				.find((c) => c.attributes('data-testid') === testid)
				.vm.$emit('update:modelValue', value)

		pick('bank-connect-source', { id: 'other-uuid', label: 'Other' })
		pick('bank-connect-institution', 'ING_NL')
		await flushPromises()
		expect(wrapper.vm.canConnect).toBe(true)
		await wrapper.vm.connect()

		expect(post).toHaveBeenCalledWith(
			'/apps/integriq/api/psd2/connect',
			expect.objectContaining({
				sourceSlug: 'other-uuid',
				institutionId: 'ING_NL',
			}),
		)
	})

	it('loads nothing while closed, and treats an unreadable source list as none', async () => {
		get.mockRejectedValue(new Error('down'))
		const wrapper = mount(BankConnectDialog, { props: { open: false } })
		await flushPromises()
		expect(get).not.toHaveBeenCalled()

		await wrapper.setProps({ open: true })
		await flushPromises()
		expect(wrapper.vm.sources).toEqual([])
		expect(wrapper.find('[data-testid="bank-connect-no-source"]').exists()).toBe(
			true,
		)
	})

	it('does not leave for the bank when the server gives no redirect', async () => {
		get.mockResolvedValue({ data: SOURCES })
		post.mockResolvedValue({ data: { reference: 'R' } })
		const wrapper = mount(BankConnectDialog, { props: { open: true } })
		await flushPromises()
		wrapper.vm.institutionId = 'X'
		await wrapper.vm.connect()
		await flushPromises()

		expect(assign).not.toHaveBeenCalled()
		expect(wrapper.find('[data-testid="bank-connect-error"]').exists()).toBe(
			true,
		)
	})

	it('says the accounts could not be read when the bank refuses', async () => {
		post.mockRejectedValue(new Error('down'))
		const wrapper = mount(BankConnectDialog, {
			props: { open: true, connectionId: 'c-1' },
		})
		await flushPromises()

		expect(wrapper.vm.accounts).toEqual([])
		expect(wrapper.find('[data-testid="bank-connect-error"]').text()).toContain(
			'The accounts could not be read from the bank.',
		)
		expect(wrapper.vm.busy).toBe(false)
	})
})
