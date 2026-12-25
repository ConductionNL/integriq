// @vitest-environment jsdom

/*!
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * The one-click GitHub App creation (github-app-manifest-flow): the manifest
 * is posted to GitHub as a top-level form, the result GitHub's redirects bring
 * back becomes a banner, and Create GitHub App posts
 * the chosen owner and name to integriq.
 *
 * @spec openspec/changes/github-app-manifest-flow/specs/github-app-connection/spec.md#requirement-an-administrator-creates-the-github-app-with-one-click-req-gha-005
 */

import { enableAutoUnmount, flushPromises, mount } from '@vue/test-utils'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import GitHubAppCreate from '@/views/admin/GitHubAppCreate.vue'
import {
	refusedOwner,
	resultBanner,
	startCreation,
} from '@/views/admin/githubAppManifest.js'

const { post, get } = vi.hoisted(() => ({ post: vi.fn(), get: vi.fn() }))
vi.mock('@nextcloud/axios', () => ({ default: { post, get } }))
vi.mock('@nextcloud/router', () => ({ generateUrl: (url) => url }))
vi.mock('@nextcloud/auth', () => ({ getRequestToken: () => 'token-1' }))

vi.mock('@nextcloud/vue', async () => {
	const { defineComponent, h } = await import('vue')
	const stub = (name, props = []) =>
		defineComponent({
			name,
			props,
			emits: ['click', 'update:modelValue'],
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
		NcNoteCard: stub('NcNoteCard', ['type']),
		NcTextField: stub('NcTextField', ['modelValue', 'label', 'helperText']),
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

describe('github App manifest helpers', () => {
	it('posts the owner, name and request token to integriq as a top-level form', () => {
		const submit = vi
			.spyOn(HTMLFormElement.prototype, 'submit')
			.mockImplementation(() => {})
		const form = startCreation({
			ownerType: 'organization',
			organization: 'example-org',
			name: 'x',
			requesttoken: 'token-1',
		})
		expect(form.method).toBe('post')
		expect(form.getAttribute('action')).toBe(
			'/apps/integriq/api/github-app/manifest',
		)
		const fields = Object.fromEntries(
			[...form.querySelectorAll('input')].map((input) => [
				input.name,
				input.value,
			]),
		)
		expect(fields).toEqual({
			ownerType: 'organization',
			organization: 'example-org',
			name: 'x',
			requesttoken: 'token-1',
		})
		expect(submit).toHaveBeenCalledOnce()
		submit.mockRestore()
	})

	it('turns the redirect result into a banner', () => {
		expect(resultBanner('?githubApp=installed').type).toBe('success')
		expect(resultBanner('?githubApp=installed-test-failed').type).toBe('warning')
		expect(resultBanner('?githubAppError=Start%20again')).toEqual({
			type: 'error',
			text: 'Start again',
		})
		expect(resultBanner('')).toBeNull()
		expect(
			resultBanner('?githubAppError=No&githubAppOrganization=Conduction'),
		).toBeNull()
		expect(
			refusedOwner('?githubAppError=No&githubAppOrganization=Conduction'),
		).toEqual({
			organization: 'Conduction',
			error: 'No',
		})
		expect(refusedOwner('?githubAppError=No')).toBeNull()
		expect(resultBanner('?githubApp=constructor')).toBeNull()
	})
})

describe('GitHubAppCreate', () => {
	beforeEach(() => {
		post.mockReset()
		get.mockReset()
		get.mockResolvedValue({
			data: {
				connection: {
					credentialId: 'cred-1',
					slug: 'example-integriq',
					name: 'Example integriq',
					owner: 'example-org',
				},
				defaultName: 'Example Cloud integriq',
			},
		})
	})

	it('prefills the name, shows the connected App and hands its id up', async () => {
		const wrapper = mount(GitHubAppCreate)
		await flushPromises()
		expect(wrapper.vm.name).toBe('Example Cloud integriq')
		expect(wrapper.find('[data-testid="github-app-current"]').text()).toContain(
			'example-org',
		)
		expect(wrapper.emitted('connected')).toEqual([['cred-1']])
	})

	it('posts the chosen owner and name to integriq', async () => {
		const submit = vi
			.spyOn(HTMLFormElement.prototype, 'submit')
			.mockImplementation(() => {})
		const wrapper = mount(GitHubAppCreate)
		await flushPromises()
		wrapper.vm.organization = ' example-org '
		wrapper.vm.create()
		const form = submit.mock.contexts[0]
		expect(new FormData(form).get('organization')).toBe('example-org')
		expect(new FormData(form).get('name')).toBe('Example Cloud integriq')
		expect(wrapper.vm.busy).toBe(true)
		submit.mockRestore()
	})

	it('warns when webhooks cannot reach this instance', async () => {
		get.mockResolvedValue({
			data: { connection: {}, defaultName: 'x', webhookPublic: false },
		})
		const wrapper = mount(GitHubAppCreate)
		await flushPromises()
		expect(wrapper.vm.banner.type).toBe('warning')
		expect(wrapper.emitted('connected')).toBeUndefined()
	})
})
