// @vitest-environment jsdom

/*!
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * The one-click "Create GitHub App" section: what it takes over from the
 * stored facts, the gate on the create button, what it hands to GitHub, and
 * the "I already have an App" form.
 *
 * @spec openspec/changes/github-app-manifest-flow/specs/github-app-connection/spec.md#requirement-an-administrator-creates-the-github-app-with-one-click-req-gha-005
 */

import { enableAutoUnmount, flushPromises, mount } from '@vue/test-utils'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import GitHubAppCreate from '@/views/admin/GitHubAppCreate.vue'

const { loadConnection, startCreation, saveManual } = vi.hoisted(() => ({
	loadConnection: vi.fn(),
	startCreation: vi.fn(),
	saveManual: vi.fn(),
}))
vi.mock('@/views/admin/githubAppManifest.js', async (importOriginal) => ({
	...(await importOriginal()),
	loadConnection,
	startCreation,
	saveManual,
}))
vi.mock('@nextcloud/auth', () => ({ getRequestToken: () => 'token-1' }))
vi.mock('@nextcloud/vue', async () => {
	const { defineComponent, h } = await import('vue')
	const stub = (name, props = []) =>
		defineComponent({
			name,
			props: [...props, 'disabled'],
			emits: ['click', 'update:modelValue'],
			render() {
				return h(
					'div',
					{
						class: name,
						'data-disabled': this.disabled ? 'yes' : undefined,
						onClick: () => this.$emit('click'),
					},
					[this.$slots.default?.()],
				)
			},
		})
	return {
		NcButton: stub('NcButton', ['variant', 'disabled']),
		NcNoteCard: stub('NcNoteCard', ['type']),
		NcTextField: stub('NcTextField', [
			'modelValue',
			'label',
			'helperText',
			'error',
		]),
		NcPasswordField: stub('NcPasswordField', ['modelValue', 'label']),
		NcCheckboxRadioSwitch: stub('NcCheckboxRadioSwitch', [
			'modelValue',
			'type',
			'value',
			'name',
		]),
	}
})

enableAutoUnmount(afterEach)

beforeEach(() => {
	loadConnection.mockReset()
	startCreation.mockReset()
	saveManual.mockReset()
	loadConnection.mockResolvedValue({ connection: {}, defaultName: '' })
	window.history.replaceState({}, '', '/')
})

/**
 * Mount the section and wait for the stored facts.
 *
 * @return {Promise<object>} the wrapper
 */
async function mountSection() {
	const wrapper = mount(GitHubAppCreate, {
		global: { mocks: { t: (app, text) => text } },
	})
	await flushPromises()
	return wrapper
}

/**
 * The stub with this test id.
 *
 * @param {object} wrapper the section
 * @param {string} id the data-testid
 * @return {object} the stub's wrapper
 */
function byId(wrapper, id) {
	return wrapper.getComponent(`[data-testid="${id}"]`)
}

describe('the stored facts', () => {
	it('prefills the App name and announces a connected App', async () => {
		loadConnection.mockResolvedValue({
			connection: {
				slug: 'my-app',
				name: 'My app',
				owner: 'acme',
				credentialId: 'cred-1',
			},
			defaultName: 'integriq-acme',
			webhookPublic: true,
		})
		const wrapper = await mountSection()

		expect(byId(wrapper, 'github-app-name').props('modelValue')).toBe(
			'integriq-acme',
		)
		expect(wrapper.get('[data-testid="github-app-current"]').text()).toBe(
			'Connected App: My app on acme',
		)
		expect(wrapper.emitted('connected')).toEqual([['cred-1']])
		expect(wrapper.find('[data-testid="github-app-result"]').exists()).toBe(
			false,
		)
	})

	it('warns when GitHub cannot reach the webhook, unless a result banner is up', async () => {
		loadConnection.mockResolvedValue({
			connection: {},
			defaultName: '',
			webhookPublic: false,
		})
		const warned = await mountSection()
		expect(warned.get('[data-testid="github-app-result"]').text()).toContain(
			'Webhooks need a public URL',
		)
		expect(warned.emitted('connected')).toBeUndefined()

		window.history.replaceState({}, '', '/?githubAppError=Name%20taken')
		const withResult = await mountSection()
		expect(withResult.get('[data-testid="github-app-result"]').text()).toBe(
			'Name taken',
		)
	})

	it('still works when the stored facts cannot be read', async () => {
		loadConnection.mockRejectedValue(new Error('offline'))
		const wrapper = await mountSection()
		expect(
			wrapper.find('[data-testid="github-app-create-button"]').exists(),
		).toBe(true)
		expect(wrapper.find('[data-testid="github-app-current"]').exists()).toBe(
			false,
		)
	})
})

describe('creating the App', () => {
	it('keeps the button off until an organisation is named', async () => {
		const wrapper = await mountSection()
		const button = () => wrapper.get('[data-testid="github-app-create-button"]')
		expect(button().attributes('data-disabled')).toBe('yes')

		byId(wrapper, 'github-app-organization').vm.$emit(
			'update:modelValue',
			'  acme ',
		)
		await flushPromises()
		expect(button().attributes('data-disabled')).toBeUndefined()

		byId(wrapper, 'github-app-owner-user').vm.$emit('update:modelValue', 'user')
		await flushPromises()
		expect(
			wrapper.find('[data-testid="github-app-organization"]').exists(),
		).toBe(false)
	})

	it('hands the trimmed fields and the request token to GitHub, and goes busy', async () => {
		const wrapper = await mountSection()
		byId(wrapper, 'github-app-organization').vm.$emit(
			'update:modelValue',
			'  acme ',
		)
		byId(wrapper, 'github-app-name').vm.$emit('update:modelValue', ' My App ')
		await flushPromises()

		await wrapper
			.get('[data-testid="github-app-create-button"]')
			.trigger('click')

		expect(startCreation).toHaveBeenCalledWith({
			ownerType: 'organization',
			organization: 'acme',
			name: 'My App',
			requesttoken: 'token-1',
		})
		expect(
			wrapper
				.get('[data-testid="github-app-create-button"]')
				.attributes('data-disabled'),
		).toBe('yes')
	})
})

describe('a refused organisation', () => {
	it('keeps the typed name and shows why under the field, until it is changed', async () => {
		window.history.replaceState(
			{},
			'',
			'/?githubAppError=Conduction%20is%20a%20personal%20GitHub%20account&githubAppOrganization=Conduction',
		)
		const wrapper = await mountSection()
		const field = byId(wrapper, 'github-app-organization')
		expect(field.props('modelValue')).toBe('Conduction')
		expect(field.props('error')).toBe(true)
		expect(field.props('helperText')).toBe(
			'Conduction is a personal GitHub account',
		)
		expect(wrapper.find('[data-testid="github-app-result"]').exists()).toBe(
			false,
		)

		field.vm.$emit('update:modelValue', 'ConductionNL')
		await flushPromises()
		expect(field.props('error')).toBe(false)
		expect(field.props('helperText')).toBe('')
	})
})

describe('an existing App', () => {
	/**
	 * Fill the three text fields and the key.
	 *
	 * @param {object} wrapper the section
	 * @param {string} pem the key text
	 * @return {Promise<void>}
	 */
	async function fill(wrapper, pem) {
		byId(wrapper, 'github-app-manual-app-id').vm.$emit('update:modelValue', '42')
		byId(wrapper, 'github-app-manual-installation-id').vm.$emit(
			'update:modelValue',
			' 7 ',
		)
		byId(wrapper, 'github-app-manual-webhook-secret').vm.$emit(
			'update:modelValue',
			's',
		)
		const input = wrapper.get('[data-testid="github-app-manual-key"]')
		const file = { text: () => Promise.resolve(pem) }
		await wrapper.vm.readKey({ target: { files: pem === null ? [] : [file] } })
		await flushPromises()
		return input
	}

	it('saves only once the ids and the key are all there', async () => {
		const wrapper = await mountSection()
		const save = () => wrapper.get('[data-testid="github-app-manual-save"]')
		expect(save().attributes('data-disabled')).toBe('yes')

		await fill(wrapper, null)
		expect(wrapper.vm.manual.privateKeyPem).toBe('')
		expect(save().attributes('data-disabled')).toBe('yes')

		await fill(wrapper, '-----BEGIN KEY-----')
		expect(wrapper.vm.manual.privateKeyPem).toBe('-----BEGIN KEY-----')
		expect(save().attributes('data-disabled')).toBeUndefined()

		byId(wrapper, 'github-app-manual-installation-id').vm.$emit(
			'update:modelValue',
			'  ',
		)
		await flushPromises()
		expect(save().attributes('data-disabled')).toBe('yes')

		byId(wrapper, 'github-app-manual-installation-id').vm.$emit(
			'update:modelValue',
			'7',
		)
		byId(wrapper, 'github-app-manual-app-id').vm.$emit('update:modelValue', ' ')
		await flushPromises()
		expect(save().attributes('data-disabled')).toBe('yes')
	})

	it('stores the App, forgets the key and announces the credential', async () => {
		saveManual.mockResolvedValue({ credentialId: 'cred-9' })
		const wrapper = await mountSection()
		await fill(wrapper, 'PEM')

		await wrapper.get('[data-testid="github-app-manual-save"]').trigger('click')
		await flushPromises()

		expect(saveManual).toHaveBeenCalledWith({
			appId: '42',
			installationId: ' 7 ',
			webhookSecret: 's',
			privateKeyPem: 'PEM',
		})
		expect(wrapper.vm.manual.privateKeyPem).toBe('')
		expect(wrapper.emitted('connected')).toEqual([['cred-9']])
		expect(wrapper.vm.busy).toBe(false)
		expect(
			wrapper.find('[data-testid="github-app-create-error"]').exists(),
		).toBe(false)
	})

	it.each([
		[{ response: { data: { message: 'Bad key' } } }, 'Bad key'],
		[new Error('boom'), 'The App could not be saved.'],
	])('names why the App was not saved (%#)', async (failure, text) => {
		saveManual.mockRejectedValue(failure)
		const wrapper = await mountSection()
		await fill(wrapper, 'PEM')

		await wrapper.get('[data-testid="github-app-manual-save"]').trigger('click')
		await flushPromises()

		expect(wrapper.get('[data-testid="github-app-create-error"]').text()).toBe(
			text,
		)
		expect(wrapper.vm.manual.privateKeyPem).toBe('PEM')
		expect(wrapper.emitted('connected')).toBeUndefined()
		expect(wrapper.vm.busy).toBe(false)
	})
})
