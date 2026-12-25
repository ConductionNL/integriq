// @vitest-environment jsdom

/*!
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * SourceFormFields beyond its golden render: the brokered-credential login
 * and picker, the digital post binding picker (fetch, soft-fail, a binding
 * this instance does not carry, a type switched after opening), which schema
 * fields it shows, and the headers, query parameters and other settings it
 * writes into `configuration`.
 *
 * @spec openspec/specs/http-call-engine/spec.md#requirement-credentialref-source-authentication-contract-req-sbc-001
 * @spec openspec/changes/berichtenbox-digital-post-adapter/specs/digital-post-adapter/spec.md#requirement-one-provider-seam-with-log-berichtenbox-and-postex-bindings-req-dpa-001
 * @spec openspec/changes/archive/2026-11-24-messaging-sms-providers-and-notifynl-mail/specs/notifynl-sms-channel/spec.md#requirement-a-caller-picks-the-sms-source-and-the-form-picks-the-provider-req-smsp-003
 */

import { flushPromises, mount } from '@vue/test-utils'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { reactive } from 'vue'
import SourceFormFields from '@/modals/v2/SourceFormFields.vue'
import SourceLoginFields from '@/modals/v2/SourceLoginFields.vue'
import SourceSchemaField from '@/modals/v2/SourceSchemaField.vue'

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

/**
 * The type field of a mounted form.
 *
 * @param {object} wrapper the mounted form
 * @return {object} the SourceSchemaField instance rendering `type`
 */
function typeField(wrapper) {
	return wrapper
		.findAllComponents(SourceSchemaField)
		.find((field) => field.props('field').key === 'type').vm
}

describe('SourceFormFields behaviour', () => {
	beforeEach(() => {
		get.mockReset()
		vi.spyOn(console, 'warn').mockImplementation(() => {})
	})
	afterEach(() => {
		vi.restoreAllMocks()
	})

	it('maps widgets to input types and passes an unknown source type through', () => {
		const { wrapper } = mountFields({ type: 'graphql' })

		expect(
			['email', 'url', 'date', 'datetime', 'text', undefined].map((widget) =>
				typeField(wrapper).textFieldType({ widget }),
			),
		).toEqual(['email', 'url', 'date', 'datetime-local', 'text', 'text'])
		expect(typeField(wrapper).selectedTypeOption).toEqual({
			id: 'graphql',
			label: 'graphql',
		})
		expect(
			typeField(mountFields({ type: 'soap' }).wrapper).selectedTypeOption,
		).toEqual({
			id: 'soap',
			label: 'SOAP',
		})
		expect(typeField(mountFields({}).wrapper).selectedTypeOption).toBeNull()
	})

	it('a type picked in place loads the digital post bindings and the SMS providers', async () => {
		get.mockResolvedValue({ data: { providers: [{ providerId: 'log' }] } })
		const formData = reactive({})
		const wrapper = mount(SourceFormFields, {
			props: {
				fields: FIELDS,
				formData,
				updateField: (key, value) => {
					formData[key] = value
				},
			},
		})
		await flushPromises()
		expect(get).not.toHaveBeenCalled()

		typeField(wrapper).onTypePick({ id: 'digitalPost' })
		await flushPromises()
		expect(get.mock.calls[0][0]).toContain(
			'/apps/integriq/api/digital-post/providers',
		)
		expect(wrapper.vm.digitalPostProviderOptions).toEqual([
			{ id: 'log', label: 'log' },
		])

		typeField(wrapper).onTypePick({ id: 'sms' })
		await flushPromises()
		expect(get).toHaveBeenCalledTimes(2)
	})

	it('the picked digital post binding shows the text settings its schema declares', async () => {
		get.mockResolvedValue({
			data: {
				providers: [
					{
						providerId: 'berichtenbox',
						configSchema: {
							properties: {
								senderOin: {
									type: 'string',
									title: 'Sender OIN',
									description: 'The OIN.',
								},
								certificateRef: {
									type: 'string',
									title: 'Certificate',
								},
								adapterUrl: { type: 'string' },
								berichtTypes: {
									type: 'object',
									title: 'BerichtType per category',
								},
							},
							required: ['senderOin', 'certificateRef'],
						},
					},
					{ providerId: 'log', configSchema: { type: 'object' } },
				],
			},
		})
		const { wrapper, writes } = mountFields({
			type: 'digitalPost',
			configuration: { provider: 'berichtenbox', cpaId: 'x' },
		})
		await flushPromises()

		expect(wrapper.vm.digitalPostProviderFields).toEqual([
			{
				key: 'senderOin',
				label: 'Sender OIN',
				description: 'The OIN.',
				required: true,
				placeholder: '',
			},
			{
				key: 'adapterUrl',
				label: 'adapterUrl',
				description: '',
				required: false,
				placeholder: '',
			},
		])
		wrapper.vm.onSmsConfigInput('senderOin', '00000001234567890000')
		expect(writes.at(-1)).toEqual([
			'configuration',
			{
				provider: 'berichtenbox',
				cpaId: 'x',
				senderOin: '00000001234567890000',
			},
		])

		await wrapper.setProps({
			formData: { type: 'digitalPost', configuration: { provider: 'log' } },
		})
		expect(wrapper.vm.digitalPostProviderFields).toEqual([])
		await wrapper.setProps({
			formData: { type: 'digitalPost', configuration: {} },
		})
		expect(wrapper.vm.digitalPostProviderFields).toEqual([])
	})

	it('offers digital post as a source type, so the binding picker can be reached', () => {
		const { wrapper, writes } = mountFields({})

		expect(typeField(wrapper).typeOptions.map((option) => option.id)).toContain(
			'digitalPost',
		)
		typeField(wrapper).onTypePick({ id: 'digitalPost' })
		expect(writes).toEqual([['type', 'digitalPost']])
		expect(
			typeField(
				mountFields({ type: 'digitalPost', configuration: {} }).wrapper,
			).selectedTypeOption,
		).toEqual({ id: 'digitalPost', label: 'Digital post' })
	})

	it('writes the picked type, or null when cleared', () => {
		const { wrapper, writes } = mountFields({})

		typeField(wrapper).onTypePick({ id: 'dso' })
		typeField(wrapper).onTypePick(null)

		expect(writes).toEqual([
			['type', 'dso'],
			['type', null],
		])
	})

	it('shows neither the raw configuration nor the deprecated login fields, and gives an empty object for a non-object configuration', async () => {
		get.mockResolvedValue({ data: { results: [] } })
		const { wrapper } = mountFields({
			type: 'case-system',
			configuration: ['not', 'an', 'object'],
		})
		await flushPromises()

		expect(wrapper.vm.isCaseSystem).toBe(true)
		expect(wrapper.vm.ownsConfiguration).toBe(true)
		expect(wrapper.vm.showsRequestSettings).toBe(false)
		expect(wrapper.vm.mainFields.map((field) => field.key)).toEqual([
			'name',
			'type',
		])
		expect(wrapper.vm.caseSystemConfiguration).toEqual({})
		const api = mountFields({ type: 'api' }, [
			...FIELDS,
			{ key: 'version', widget: 'text' },
			{ key: 'retryPolicy', widget: 'json' },
		]).wrapper.vm
		expect(api.mainFields).toHaveLength(2)
		expect(api.advancedFields.map((field) => field.key)).toEqual([
			'retryPolicy',
			'version',
		])
		expect(api.ownsConfiguration).toBe(false)
		expect(api.showsRequestSettings).toBe(true)
		expect(mountFields({}, 'not an array').wrapper.vm.mainFields).toEqual([])
		expect(mountFields({}, 'not an array').wrapper.vm.advancedFields).toEqual([])
	})

	it('picking the broker as the login loads the credentials once; picking another login clears the reference', async () => {
		get.mockResolvedValue({
			data: {
				results: [{ id: 'cred-1', name: 'Mollie test', provider: 'mollie' }],
			},
		})
		const configuration = {
			authentication: { credentialRef: { credentialId: 'cred-1' } },
			base: 'https://api.example',
		}
		const { wrapper, writes } = mountFields({
			type: 'api',
			configuration: { base: 'https://api.example' },
		})

		wrapper.vm.onLoginMethod('broker')
		await flushPromises()
		expect(get).toHaveBeenCalledTimes(1)
		expect(get.mock.calls[0][0]).toContain('/apps/openregister/api/credentials')
		expect(wrapper.vm.credentialOptions.map((option) => option.id)).toEqual([
			'cred-1',
		])
		expect(wrapper.vm.credentialsLoading).toBe(false)

		wrapper.vm.onLoginMethod('broker')
		wrapper.vm.onLoginMethod('basic')
		expect(get).toHaveBeenCalledTimes(1)

		await wrapper.setProps({ formData: { type: 'api', configuration } })
		const login = wrapper.findComponent(SourceLoginFields)
		expect(login.vm.method).toBe('broker')
		login.vm.onMethodPick({ id: 'none' })
		expect(login.vm.method).toBe('none')
		const [key, cleared] = writes[writes.length - 1]
		expect(key).toBe('configuration')
		expect(cleared.authentication?.credentialRef).toBeUndefined()
		expect(cleared.base).toBe('https://api.example')
	})

	it('a brokered source opens on the broker login and resolves the picked credential', async () => {
		get.mockResolvedValue({
			data: {
				results: [{ id: 'cred-1', name: 'Mollie test', provider: 'mollie' }],
			},
		})
		const { wrapper } = mountFields({
			type: 'api',
			configuration: {
				authentication: { credentialRef: { credentialId: 'cred-1' } },
			},
		})
		await flushPromises()

		expect(get).toHaveBeenCalledTimes(1)
		expect(wrapper.findComponent(SourceLoginFields).vm.method).toBe('broker')
		expect(wrapper.vm.mainFields.map((field) => field.key)).not.toContain(
			'apikey',
		)
		expect(wrapper.vm.selectedCredential.id).toBe('cred-1')
		expect(wrapper.vm.selectedCredential.label).not.toBe('')
	})

	it('a credential the broker does not list is shown as its id', async () => {
		get.mockResolvedValue({ data: { results: [] } })
		const { wrapper } = mountFields({
			type: 'api',
			configuration: {
				authentication: { credentialRef: { credentialId: 'gone' } },
			},
		})
		await flushPromises()

		expect(wrapper.vm.selectedCredential).toEqual({
			id: 'gone',
			label: 'gone',
			name: 'gone',
			provider: '',
		})
		expect(mountFields({ type: 'api' }).wrapper.vm.selectedCredential).toBeNull()
	})

	it('picking a credential writes the reference; clearing the picker removes it', () => {
		const { wrapper, writes } = mountFields({
			type: 'api',
			configuration: { base: 'x' },
		})

		wrapper.vm.onCredentialPick({ id: 42 })
		wrapper.vm.onCredentialPick(null)

		expect(writes[0][1].authentication.credentialRef).toEqual({
			credentialId: '42',
		})
		expect(writes[1][1].authentication?.credentialRef).toBeUndefined()
		expect(writes[1][1].base).toBe('x')
	})

	it('a failing credential fetch soft-fails to the broker-unavailable note', async () => {
		get.mockRejectedValue(new Error('404'))
		const { wrapper } = mountFields({ type: 'api' })

		wrapper.vm.onLoginMethod('broker')
		await flushPromises()

		expect(wrapper.vm.brokerUnavailable).toBe(true)
		expect(wrapper.vm.credentialOptions).toEqual([])
		expect(wrapper.vm.credentialsLoading).toBe(false)

		wrapper.vm.onLoginMethod('broker')
		expect(get).toHaveBeenCalledTimes(1)
	})

	it('a digital post source loads the bindings and keeps a stored binding this instance lacks', async () => {
		get.mockResolvedValue({
			data: {
				providers: [
					{ providerId: 'berichtenbox' },
					{ providerId: 'postex' },
				],
			},
		})
		const { wrapper } = mountFields({
			type: 'digitalPost',
			configuration: { provider: 'retired-binding' },
		})
		await flushPromises()

		expect(get.mock.calls[0][0]).toContain(
			'/apps/integriq/api/digital-post/providers',
		)
		expect(wrapper.vm.digitalPostProviderOptions).toEqual([
			{ id: 'berichtenbox', label: 'berichtenbox' },
			{ id: 'postex', label: 'postex' },
		])
		expect(wrapper.vm.selectedDigitalPostProvider).toEqual({
			id: 'retired-binding',
			label: 'retired-binding',
		})
		expect(wrapper.vm.digitalPostLoading).toBe(false)

		await wrapper.setProps({
			formData: { type: 'digitalPost', configuration: { provider: 'postex' } },
		})
		expect(wrapper.vm.selectedDigitalPostProvider).toEqual({
			id: 'postex',
			label: 'postex',
		})
		expect(get).toHaveBeenCalledTimes(1)
		await wrapper.setProps({
			formData: { type: 'digitalPost', configuration: {} },
		})
		expect(wrapper.vm.selectedDigitalPostProvider).toBeNull()
	})

	it('picking a binding writes it onto the configuration, keeping the rest', () => {
		const { wrapper, writes } = mountFields({
			type: 'api',
			configuration: { timeout: 30 },
		})

		wrapper.vm.onDigitalPostProviderPick({ id: 'postex' })
		wrapper.vm.onDigitalPostProviderPick(null)

		expect(writes).toEqual([
			['configuration', { timeout: 30, provider: 'postex' }],
			['configuration', { timeout: 30, provider: '' }],
		])
	})

	it('switching to digital post after opening loads the bindings; a failed or odd answer is an empty list', async () => {
		get.mockRejectedValueOnce(new Error('no endpoint'))
		const { wrapper } = mountFields({ type: 'api' })
		expect(get).not.toHaveBeenCalled()

		await wrapper.setProps({
			formData: { type: 'digitalPost', configuration: {} },
		})
		await flushPromises()
		expect(get).toHaveBeenCalledTimes(1)
		expect(wrapper.vm.digitalPostProviders).toEqual([])
		expect(wrapper.vm.digitalPostLoading).toBe(false)

		get.mockResolvedValueOnce({ data: { providers: 'not a list' } })
		await wrapper.vm.fetchDigitalPostProviders()
		expect(wrapper.vm.digitalPostProviders).toEqual([])
	})

	it('an SMS source lists the five providers by name and shows the settings the picked one reads', async () => {
		get.mockResolvedValue({
			data: {
				providers: [
					{
						providerId: 'log',
						name: 'Log',
						configSchema: {
							properties: { provider: { type: 'string' } },
						},
					},
					{ providerId: 'notifynl', name: 'NotifyNL', configSchema: {} },
					{
						providerId: 'cmcom',
						name: 'CM.com',
						configSchema: {
							required: ['senderId', 'authentication'],
							properties: {
								provider: { type: 'string' },
								baseUrl: {
									type: 'string',
									default: 'https://gw.cmtelecom.com/v1.0',
								},
								senderId: {
									type: 'string',
									description: 'The sender name.',
								},
								authentication: { type: 'object' },
							},
						},
					},
					{
						providerId: 'messagebird',
						name: 'MessageBird',
						configSchema: {},
					},
					{ providerId: 'twilio', name: 'Twilio', configSchema: {} },
					{ name: 'no id' },
				],
			},
		})
		const { wrapper } = mountFields({
			type: 'sms',
			configuration: { provider: 'cmcom' },
		})
		await flushPromises()

		expect(get.mock.calls[0][0]).toContain('/apps/integriq/api/sms/providers')
		expect(wrapper.vm.smsProviderOptions.map((option) => option.label)).toEqual([
			'Log',
			'NotifyNL',
			'CM.com',
			'MessageBird',
			'Twilio',
		])
		expect(wrapper.vm.selectedSmsProvider).toEqual({
			id: 'cmcom',
			label: 'CM.com',
		})
		expect(wrapper.vm.smsProviderFields).toEqual([
			{
				key: 'baseUrl',
				label: 'Base URL',
				description: '',
				required: false,
				placeholder: 'https://gw.cmtelecom.com/v1.0',
			},
			{
				key: 'senderId',
				label: 'Sender',
				description: 'The sender name.',
				required: true,
				placeholder: '',
			},
		])
		expect(typeField(wrapper).typeOptions.map((option) => option.id)).toContain(
			'sms',
		)
		expect(wrapper.vm.showsRequestSettings).toBe(false)

		await wrapper.setProps({
			formData: { type: 'sms', configuration: { provider: 'retired' } },
		})
		expect(wrapper.vm.selectedSmsProvider).toEqual({
			id: 'retired',
			label: 'retired',
		})
		expect(wrapper.vm.smsProviderFields).toEqual([])
		expect(get).toHaveBeenCalledTimes(1)
	})

	it('picking an SMS provider and typing its settings writes them onto the configuration', () => {
		const { wrapper, writes } = mountFields({
			type: 'sms',
			configuration: { senderId: 'Gemeente' },
		})
		get.mockResolvedValue({ data: { providers: [] } })

		wrapper.vm.onSmsProviderPick({ id: 'twilio' })
		wrapper.vm.onSmsConfigInput('accountSid', 'AC123')
		wrapper.vm.onSmsConfigInput('senderId', '')
		wrapper.vm.onSmsProviderPick(null)

		expect(writes).toEqual([
			['configuration', { senderId: 'Gemeente', provider: 'twilio' }],
			['configuration', { senderId: 'Gemeente', accountSid: 'AC123' }],
			['configuration', {}],
			['configuration', { senderId: 'Gemeente', provider: '' }],
		])
	})

	it('a failed or odd SMS provider answer is an empty list, and switching to SMS loads it', async () => {
		get.mockRejectedValueOnce(new Error('no endpoint'))
		const { wrapper } = mountFields({ type: 'api' })
		expect(get).not.toHaveBeenCalled()

		await wrapper.setProps({ formData: { type: 'sms', configuration: {} } })
		await flushPromises()
		expect(get).toHaveBeenCalledTimes(1)
		expect(wrapper.vm.smsProviders).toEqual([])
		expect(wrapper.vm.smsLoading).toBe(false)

		get.mockResolvedValueOnce({ data: { providers: { not: 'a list' } } })
		await wrapper.vm.fetchSmsProviders()
		expect(wrapper.vm.smsProviders).toEqual([])
	})

	it('a provider that posts delivery status shows its callback URL once saved, and a signing key field when it signs', async () => {
		get.mockResolvedValue({
			data: {
				providers: [
					{
						providerId: 'log',
						name: 'Log',
						configSchema: {},
						statusCallback: null,
					},
					{
						providerId: 'cmcom',
						name: 'CM.com',
						configSchema: {},
						statusCallback: { signed: false },
					},
					{
						providerId: 'twilio',
						name: 'Twilio',
						configSchema: {},
						statusCallback: { signed: true },
					},
				],
			},
		})
		const { wrapper } = mountFields({
			type: 'sms',
			configuration: { provider: 'twilio', statusCallbackToken: 'abc123' },
		})
		await flushPromises()

		expect(wrapper.vm.smsStatusCallback).toEqual({ signed: true })
		expect(wrapper.vm.smsCallbackUrl).toBe(
			window.location.origin
				+ '/index.php/apps/integriq/api/sms/twilio/status/abc123',
		)
		expect(wrapper.vm.smsSigningKeyField.key).toBe('webhookSigningKey')

		await wrapper.setProps({
			formData: { type: 'sms', configuration: { provider: 'cmcom' } },
		})
		expect(wrapper.vm.smsStatusCallback).toEqual({ signed: false })
		expect(wrapper.vm.smsCallbackUrl).toBe('')

		await wrapper.setProps({
			formData: {
				type: 'sms',
				configuration: {
					provider: 'log',
					statusCallbackToken: 'bad token!',
				},
			},
		})
		expect(wrapper.vm.smsStatusCallback).toBeNull()
		expect(wrapper.vm.smsCallbackUrl).toBe('')
	})

	it('writes headers and query parameters as nested groups, and the other settings around them', async () => {
		const configuration = {
			'headers.API-KEY': 'oud',
			query: { page: '1' },
			auth: ['u', 'p'],
			listMethod: 'POST',
		}
		const { wrapper, writes } = mountFields({ type: 'api', configuration })

		expect(wrapper.vm.headerRows).toEqual([{ key: 'API-KEY', value: 'oud' }])
		expect(wrapper.vm.queryRows).toEqual([{ key: 'page', value: '1' }])
		expect(JSON.parse(wrapper.vm.otherConfigurationText)).toEqual({
			listMethod: 'POST',
		})

		wrapper.vm.onPairs('headers', [{ key: 'API-KEY', value: 'nieuw' }])
		expect(writes.at(-1)[1]).toEqual({
			query: { page: '1' },
			auth: ['u', 'p'],
			listMethod: 'POST',
			headers: { 'API-KEY': 'nieuw' },
		})

		wrapper.vm.onOtherConfiguration('{"mock": true, "auth": ["x", "y"]}')
		expect(writes.at(-1)[1]).toEqual({
			'headers.API-KEY': 'oud',
			query: { page: '1' },
			auth: ['u', 'p'],
			mock: true,
		})
		expect(wrapper.vm.otherConfigurationError).toBe('')

		const count = writes.length
		wrapper.vm.onOtherConfiguration('[1, 2]')
		wrapper.vm.onOtherConfiguration('{ half')
		expect(writes).toHaveLength(count)
		expect(wrapper.vm.otherConfigurationError).toContain('Invalid JSON')
		expect(wrapper.vm.otherConfigurationText).toBe('{ half')

		await wrapper.setProps({ formData: { type: 'api', configuration: {} } })
		expect(wrapper.vm.otherConfigurationText).toBe('')
	})

	it('the header and query editors write their rows through their own events, and a payment source writes its provider settings', async () => {
		const configuration = { 'headers.Accept': 'json', listMethod: 'GET' }
		const { wrapper, writes } = mountFields({ type: 'api', configuration })

		const editors = wrapper.findAllComponents({ name: 'KeyValueEditor' })
		expect(editors).toHaveLength(2)

		editors[0].vm.$emit('update:rows', [{ key: 'X-Key', value: 'abc' }])
		expect(writes.at(-1)).toEqual([
			'configuration',
			{ listMethod: 'GET', headers: { 'X-Key': 'abc' } },
		])

		editors[1].vm.$emit('update:rows', [{ key: 'page', value: '2' }])
		expect(writes.at(-1)).toEqual([
			'configuration',
			{ 'headers.Accept': 'json', listMethod: 'GET', query: { page: '2' } },
		])

		await wrapper.setProps({
			formData: { type: 'payment', configuration: { provider: 'mollie' } },
		})
		const payment = wrapper.findComponent({ name: 'PaymentProviderFields' })
		expect(payment.exists()).toBe(true)
		expect(payment.props('configuration')).toEqual({ provider: 'mollie' })
		payment.vm.$emit('update:configuration', { provider: 'stripe' })
		expect(writes.at(-1)).toEqual(['configuration', { provider: 'stripe' }])
	})
})
