// @vitest-environment jsdom

/*!
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * SourceLoginFields: the login part of the source form. It detects the login
 * method from the stored configuration, shows the fields of that method, and
 * writes every edit back as a whole configuration.
 */

import { mount } from '@vue/test-utils'
import { describe, expect, it, vi } from 'vitest'
import SourceLoginFields from '@/modals/v2/SourceLoginFields.vue'

vi.mock('@nextcloud/vue', async () => {
	const { defineComponent, h } = await import('vue')
	const stub = (name) =>
		defineComponent({
			name,
			props: [
				'modelValue',
				'label',
				'type',
				'placeholder',
				'options',
				'ariaLabelCombobox',
				'inputId',
				'clearable',
			],
			emits: ['update:modelValue'],
			render() {
				return h('div', {
					class: name,
					'data-label': this.label ?? this.ariaLabelCombobox,
				})
			},
		})
	return {
		NcPasswordField: stub('NcPasswordField'),
		NcSelect: stub('NcSelect'),
		NcTextField: stub('NcTextField'),
	}
})

/**
 * Mount the fields for a configuration.
 *
 * @param {object} configuration The source configuration.
 * @param {object} slots Slots.
 * @return {object} The wrapper.
 */
function fields(configuration, slots = {}) {
	return mount(SourceLoginFields, { props: { configuration }, slots })
}

/**
 * The stubbed field with this label.
 *
 * @param {object} wrapper The wrapper.
 * @param {string} label The label.
 * @return {object} The field.
 */
function field(wrapper, label) {
	return ['NcTextField', 'NcPasswordField', 'NcSelect']
		.flatMap((name) => wrapper.findAllComponents({ name }))
		.find((c) => c.attributes('data-label') === label)
}

/**
 * The last configuration emitted.
 *
 * @param {object} wrapper The wrapper.
 * @return {object} The configuration.
 */
function lastConfiguration(wrapper) {
	return wrapper.emitted('update:configuration').at(-1)[0]
}

describe('SourceLoginFields', () => {
	it('shows only the method picker for a source without a login', () => {
		const wrapper = fields({})

		expect(
			field(wrapper, 'How this source logs in').props('modelValue').id,
		).toBe('none')
		expect(
			field(wrapper, 'How this source logs in')
				.props('options')
				.map((o) => o.id),
		).toEqual(['none', 'basic', 'oauth', 'jwt', 'other', 'broker'])
		expect(field(wrapper, 'Username')).toBeUndefined()
		expect(wrapper.find('textarea').exists()).toBe(false)
	})

	it('edits a Basic login', () => {
		const wrapper = fields({ auth: ['jan', 'pw'] })

		expect(field(wrapper, 'Username').props('modelValue')).toBe('jan')
		expect(field(wrapper, 'Password').props('modelValue')).toBe('pw')

		field(wrapper, 'Username').vm.$emit('update:modelValue', 'piet')
		expect(lastConfiguration(wrapper)).toEqual({ auth: ['piet', 'pw'] })
		field(wrapper, 'Password').vm.$emit('update:modelValue', 'new')
		expect(lastConfiguration(wrapper)).toEqual({ auth: ['jan', 'new'] })
	})

	it('edits an OAuth login, with username and password only for the password grant', () => {
		const configuration = {
			authentication: {
				grant_type: 'client_credentials',
				tokenUrl: 'https://idp.example.com/token',
				client_id: 'c',
				authentication: 'body',
			},
		}
		const wrapper = fields(configuration)

		expect(field(wrapper, 'Grant type').props('modelValue').id).toBe(
			'client_credentials',
		)
		expect(field(wrapper, 'Token URL').props('modelValue')).toBe(
			'https://idp.example.com/token',
		)
		expect(field(wrapper, 'Client secret').props('modelValue')).toBe('')
		expect(
			field(wrapper, 'Send the client ID and secret').props('modelValue').id,
		).toBe('body')
		expect(field(wrapper, 'Username')).toBeUndefined()
		expect(wrapper.text()).toContain('oauthToken(source)')

		field(wrapper, 'Grant type').vm.$emit('update:modelValue', {
			id: 'password',
		})
		expect(lastConfiguration(wrapper).authentication.grant_type).toBe('password')
		field(wrapper, 'Send the client ID and secret').vm.$emit(
			'update:modelValue',
			{ id: 'basic_auth' },
		)
		expect(lastConfiguration(wrapper).authentication.authentication).toBe(
			'basic_auth',
		)
		field(wrapper, 'Scope').vm.$emit('update:modelValue', 'read')
		expect(lastConfiguration(wrapper).authentication.scope).toBe('read')
	})

	it('writes each OAuth field typed, and username and password for the password grant', () => {
		const wrapper = fields({
			authentication: { grant_type: 'password', tokenUrl: 'https://a' },
		})

		for (const [label, key, value] of [
			['Token URL', 'tokenUrl', 'https://idp.example/token'],
			['Client ID', 'client_id', 'client-7'],
			['Client secret', 'client_secret', 's3cret'],
			['Username', 'username', 'svc'],
			['Password', 'password', 'pw'],
		]) {
			field(wrapper, label).vm.$emit('update:modelValue', value)
			expect(lastConfiguration(wrapper).authentication[key], label).toBe(value)
		}
	})

	it('writes the JWT shared secret typed', () => {
		const wrapper = fields({ authentication: { algorithm: 'HS256' } })
		field(wrapper, 'Shared secret').vm.$emit('update:modelValue', 'k')
		expect(lastConfiguration(wrapper).authentication.secret).toBe('k')
	})

	it('reads a missing configuration as no login', () => {
		const wrapper = mount(SourceLoginFields)
		expect(
			field(wrapper, 'How this source logs in').props('modelValue').id,
		).toBe('none')
	})

	it('drops the token field when it is cleared', async () => {
		const wrapper = fields({
			authentication: { grant_type: 'password', tokenLocation: 'jwt' },
		})

		expect(field(wrapper, 'Username').exists()).toBe(true)
		const tokenField = field(wrapper, 'Token field in the response (optional)')
		expect(tokenField.props('modelValue')).toBe('jwt')

		tokenField.vm.$emit('update:modelValue', '')
		expect(lastConfiguration(wrapper).authentication).toStrictEqual({
			grant_type: 'password',
		})
		tokenField.vm.$emit('update:modelValue', 'token')
		expect(lastConfiguration(wrapper).authentication.tokenLocation).toBe('token')
	})

	it('names the JWT key after the algorithm and edits the token contents', async () => {
		const wrapper = fields({
			authentication: { algorithm: 'HS256', secret: 's', payload: '{}' },
		})

		expect(field(wrapper, 'Shared secret').props('modelValue')).toBe('s')
		expect(wrapper.text()).toContain('jwtToken(source)')
		await wrapper.find('#cn-source-login-payload').setValue('{"iss":"me"}')
		expect(lastConfiguration(wrapper).authentication.payload).toBe(
			'{"iss":"me"}',
		)

		await wrapper.setProps({
			configuration: { authentication: { algorithm: 'RS256' } },
		})
		expect(field(wrapper, 'Private key (base64-encoded PEM)').exists()).toBe(
			true,
		)
		field(wrapper, 'Signing algorithm').vm.$emit('update:modelValue', {
			id: 'PS256',
		})
		expect(lastConfiguration(wrapper).authentication.algorithm).toBe('PS256')
	})

	it('edits another token flow as JSON and reports invalid JSON', async () => {
		const wrapper = fields({ endpoint: 'x', authentication: { flow: 'custom' } })

		const area = wrapper.find('#cn-source-login-other')
		expect(JSON.parse(area.element.value)).toEqual({ flow: 'custom' })

		await area.setValue('{"flow":"other"}')
		expect(lastConfiguration(wrapper)).toEqual({
			endpoint: 'x',
			authentication: { flow: 'other' },
		})

		await area.setValue('')
		expect(lastConfiguration(wrapper)).toEqual({
			endpoint: 'x',
			authentication: {},
		})

		const count = wrapper.emitted('update:configuration').length
		await area.setValue('{not json')
		expect(wrapper.find('.cn-source-login__help--error').text()).toMatch(
			/^Invalid JSON: /,
		)
		expect(wrapper.emitted('update:configuration')).toHaveLength(count)
	})

	it('edits the username of a token flow whose password is brokered', async () => {
		const password = {
			credentialRef: { credentialName: 'jira-cloud-api-token' },
		}
		const wrapper = fields({
			authentication: { username: '', password },
			auth: ['{{ a }}', '{{ b }}'],
		})

		field(wrapper, 'Username').vm.$emit('update:modelValue', 'ops@example.nl')

		expect(lastConfiguration(wrapper)).toEqual({
			authentication: { username: 'ops@example.nl', password },
			auth: ['{{ a }}', '{{ b }}'],
		})
		await wrapper.vm.$nextTick()
		expect(
			JSON.parse(wrapper.find('#cn-source-login-other').element.value),
		).toEqual({ username: 'ops@example.nl', password })
	})

	it('shows no username for a token flow without one', () => {
		const wrapper = fields({ authentication: { flow: 'custom' } })

		expect(field(wrapper, 'Username')).toBeUndefined()
	})

	it('shows the broker slot for a broker credential', () => {
		const wrapper = fields(
			{ authentication: { credentialRef: 'c-1' } },
			{ broker: '<p class="broker">pick</p>' },
		)

		expect(wrapper.find('.broker').exists()).toBe(true)
	})

	it('switches method, resets the JSON draft and tells the parent', async () => {
		const wrapper = fields({ authentication: { flow: 'x' } })
		await wrapper.find('#cn-source-login-other').setValue('{bad')

		field(wrapper, 'How this source logs in').vm.$emit('update:modelValue', {
			id: 'jwt',
		})
		await wrapper.vm.$nextTick()

		expect(wrapper.emitted('update:method').at(-1)).toEqual(['jwt'])
		expect(lastConfiguration(wrapper).authentication).toEqual({
			algorithm: 'HS256',
			secret: '',
			payload: '{}',
		})
		expect(wrapper.vm.otherError).toBe('')
		expect(JSON.parse(wrapper.vm.otherDraft)).toEqual({
			algorithm: 'HS256',
			secret: '',
			payload: '{}',
		})

		field(wrapper, 'How this source logs in').vm.$emit('update:modelValue', null)
		expect(wrapper.emitted('update:method').at(-1)).toEqual(['none'])
	})

	it('keeps a picked method while the parent still holds no login, and follows a stored one', async () => {
		const wrapper = fields({})
		field(wrapper, 'How this source logs in').vm.$emit('update:modelValue', {
			id: 'basic',
		})

		await wrapper.setProps({ configuration: {} })
		expect(wrapper.vm.method).toBe('basic')

		await wrapper.setProps({
			configuration: { authentication: { tokenUrl: 'u' } },
		})
		expect(wrapper.vm.method).toBe('oauth')
	})
})
