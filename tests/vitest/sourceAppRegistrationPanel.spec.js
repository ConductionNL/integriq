// @vitest-environment jsdom

/*!
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * The source page registers the source's provider app through the generic app
 * registration endpoint (integriq#5633). These tests mount the real panel with
 * the section context CnDetailPage provides and assert when it shows, what it
 * says and where its form posts.
 *
 * @spec openspec/specs/provider-app-registration/spec.md#requirement-a-provider-app-is-registered-from-configuration-req-par-001
 */

import { flushPromises, mount } from '@vue/test-utils'
import { describe, expect, it, vi } from 'vitest'
import SourceAppRegistrationPanel from '@/components/SourceAppRegistrationPanel.vue'

const { del, post } = vi.hoisted(() => ({ del: vi.fn(), post: vi.fn() }))
vi.mock('@nextcloud/axios', () => ({ default: { delete: del, post } }))
vi.mock('@nextcloud/l10n', () => ({ translate: (app, text, vars = {}) => text.replace(/{(\w+)}/g, (m, k) => vars[k] ?? m) }))
vi.mock('@nextcloud/auth', () => ({ getRequestToken: () => 'token-1' }))
vi.mock('@nextcloud/router', () => ({ generateUrl: (path) => '/index.php' + path }))
vi.mock('@nextcloud/vue', async () => {
	const { defineComponent, h } = await import('vue')
	return {
		NcButton: defineComponent({
			name: 'NcButton',
			props: ['variant', 'disabled'],
			emits: ['click'],
			render() {
				return h('button', { type: 'button', disabled: this.disabled, onClick: () => this.$emit('click') }, this.$slots.default?.())
			},
		}),
	}
})

const TEMPLATE = { manifestTemplate: { name: 'Integriq' } }

/**
 * Mount the panel over one loaded source.
 *
 * @param {object} object the source object
 * @param {string} objectId the source id from the section context
 * @return {object} the wrapper
 */
function mountFor(object, objectId = 'src-1') {
	return mount(SourceAppRegistrationPanel, {
		attachTo: document.body,
		global: { provide: { cnSectionContext: { value: { objectId, object } } } },
	})
}

describe('SourceAppRegistrationPanel', () => {
	it('renders nothing for a source without an app registration', () => {
		expect(mountFor({ type: 'api', configuration: {} }).find('[data-testid="source-app-registration-panel"]').exists()).toBe(false)
		expect(mountFor({ configuration: { registration: { manifestTemplate: 'no object' } } }).find('section').exists()).toBe(false)
	})

	it('posts to the start endpoint of this source, with the request token', () => {
		const wrapper = mountFor({ configuration: { registration: TEMPLATE } }, 'a b')
		const form = wrapper.find('[data-testid="source-app-registration-form"]')

		expect(form.attributes('method')).toBe('post')
		expect(form.attributes('action')).toBe('/index.php/apps/integriq/api/sources/a%20b/app-registration/start')
		expect(form.find('input[name="requesttoken"]').element.value).toBe('token-1')
		expect(wrapper.find('[data-testid="source-app-registration-none"]').exists()).toBe(true)
		expect(wrapper.find('[data-testid="source-app-registration-start"]').text()).toBe('Register app')
	})

	it('needs an organisation unless the app is personal', async () => {
		const wrapper = mountFor({ configuration: { registration: TEMPLATE } })
		const start = () => wrapper.find('[data-testid="source-app-registration-start"]')

		expect(start().attributes('disabled')).toBeDefined()
		await wrapper.find('[data-testid="source-app-registration-owner-user"]').setValue(true)
		expect(wrapper.find('[data-testid="source-app-registration-organization"]').exists()).toBe(false)
		expect(start().attributes('disabled')).toBeUndefined()
		await wrapper.find('[data-testid="source-app-registration-owner-organization"]').setValue(true)
		await wrapper.find('[data-testid="source-app-registration-organization"]').setValue('ConductionNL')
		expect(start().attributes('disabled')).toBeUndefined()
		expect(wrapper.find('input[name="organization"]').element.value).toBe('ConductionNL')
	})

	it('submits the form when Register app is pressed', async () => {
		const wrapper = mountFor({ configuration: { registration: TEMPLATE } })
		await wrapper.find('[data-testid="source-app-registration-organization"]').setValue('ConductionNL')
		const submit = vi.spyOn(wrapper.find('form').element, 'submit').mockImplementation(() => {})

		await wrapper.find('[data-testid="source-app-registration-start"]').trigger('click')

		expect(submit).toHaveBeenCalledTimes(1)
	})

	it('does not submit without a source id', async () => {
		const wrapper = mountFor({ configuration: { registration: TEMPLATE } }, '')
		const submit = vi.spyOn(wrapper.find('form').element, 'submit').mockImplementation(() => {})

		await wrapper.find('[data-testid="source-app-registration-start"]').trigger('click')

		expect(submit).not.toHaveBeenCalled()
	})

	it('says the app is connected once the callback stored a credential', () => {
		const wrapper = mountFor({ configuration: { registration: { ...TEMPLATE, state: { credentialId: 'cred-1' } } } })

		expect(wrapper.find('[data-testid="source-app-registration-connected"]').exists()).toBe(true)
		expect(wrapper.find('[data-testid="source-app-registration-start"]').text()).toBe('Register the app again')
	})

	it('disconnects the app and says what happened', async () => {
		del.mockResolvedValueOnce({ data: { disconnected: true, credentialRemoved: true, brokerMessage: '' } })
		const wrapper = mountFor({ configuration: { registration: { ...TEMPLATE, state: { credentialId: 'cred-1' } } } })

		await wrapper.find('[data-testid="source-app-registration-disconnect"]').trigger('click')
		await flushPromises()

		expect(del).toHaveBeenCalledWith('/index.php/apps/integriq/api/sources/src-1/app-registration')
		expect(wrapper.find('[data-testid="source-app-registration-none"]').exists()).toBe(true)
		expect(wrapper.find('[data-testid="source-app-registration-disconnect"]').exists()).toBe(false)
		expect(wrapper.find('[data-testid="source-app-registration-message"]').text()).toContain('stays at the provider')
	})

	it('names the broker refusal, and an error keeps the app connected', async () => {
		del.mockResolvedValueOnce({ data: { disconnected: true, credentialRemoved: false, brokerMessage: 'refused (X)' } })
		const wrapper = mountFor({ configuration: { registration: { ...TEMPLATE, state: { credentialId: 'cred-1' } } } })
		await wrapper.find('[data-testid="source-app-registration-disconnect"]').trigger('click')
		await flushPromises()
		expect(wrapper.find('[data-testid="source-app-registration-message"]').text()).toContain('refused (X)')

		del.mockRejectedValueOnce({ response: { data: { message: 'This source does not exist.' } } })
		const other = mountFor({ configuration: { registration: { ...TEMPLATE, state: { credentialId: 'cred-1' } } } })
		await other.find('[data-testid="source-app-registration-disconnect"]').trigger('click')
		await flushPromises()
		expect(other.find('[data-testid="source-app-registration-connected"]').exists()).toBe(true)
		expect(other.find('[data-testid="source-app-registration-message"]').text()).toBe('This source does not exist.')
	})

	it('connects a hand-made app with the fields the registration names', async () => {
		post.mockResolvedValueOnce({ data: { outcome: 'connected' } })
		const credential = { fieldMap: { appId: 'id', privateKeyPem: 'pem', webhookSecret: 'webhook_secret' }, defaults: { installationId: '' } }
		const wrapper = mountFor({ configuration: { registration: { ...TEMPLATE, credential } } })

		expect(wrapper.find('[data-testid="source-app-registration-manual-privateKeyPem"]').element.tagName).toBe('TEXTAREA')
		expect(wrapper.find('[data-testid="source-app-registration-manual-webhookSecret"]').attributes('type')).toBe('password')
		expect(wrapper.find('[data-testid="source-app-registration-manual-installationId"]').attributes('type')).toBe('text')
		await wrapper.find('[data-testid="source-app-registration-manual-appId"]').setValue('4242')
		await wrapper.find('[data-testid="source-app-registration-manual-privateKeyPem"]').setValue('pem')
		await wrapper.find('[data-testid="source-app-registration-manual-save"]').trigger('click')
		await flushPromises()

		expect(post).toHaveBeenCalledWith('/index.php/apps/integriq/api/sources/src-1/app-registration/manual', { appId: '4242', privateKeyPem: 'pem' })
		expect(wrapper.find('[data-testid="source-app-registration-connected"]').exists()).toBe(true)
		expect(wrapper.find('[data-testid="source-app-registration-message"]').text()).toBe('The app is connected.')
	})

	it('shows the refusal when a hand-made app cannot be connected', async () => {
		post.mockRejectedValueOnce({ response: { data: { message: 'Fill in privateKeyPem.' } } })
		const wrapper = mountFor({ configuration: { registration: { ...TEMPLATE, credential: { fieldMap: { appId: 'id' } } } } })

		await wrapper.find('[data-testid="source-app-registration-manual-save"]').trigger('click')
		await flushPromises()

		expect(wrapper.find('[data-testid="source-app-registration-none"]').exists()).toBe(true)
		expect(wrapper.find('[data-testid="source-app-registration-message"]').text()).toBe('Fill in privateKeyPem.')
	})
})
