// @vitest-environment jsdom

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * The one-click GitHub App creation (github-app-manifest-flow): the manifest
 * is posted to GitHub as a top-level form, the result GitHub's redirects bring
 * back becomes a banner, and Create GitHub App asks integriq for the manifest
 * with the chosen owner and name.
 *
 * @spec openspec/changes/github-app-manifest-flow/specs/github-app-connection/spec.md#requirement-an-administrator-creates-the-github-app-with-one-click-req-gha-005
 */
import { enableAutoUnmount, flushPromises, mount } from '@vue/test-utils'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import GitHubAppCreate from '@/views/admin/GitHubAppCreate.vue'
import { postManifest, resultBanner } from '@/views/admin/githubAppManifest.js'

const { post, get } = vi.hoisted(() => ({ post: vi.fn(), get: vi.fn() }))
vi.mock('@nextcloud/axios', () => ({ default: { post, get } }))
vi.mock('@nextcloud/router', () => ({ generateUrl: (url) => url }))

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
	it('posts the manifest as a hidden field of a top-level form', () => {
		const submit = vi
			.spyOn(HTMLFormElement.prototype, 'submit')
			.mockImplementation(() => {})
		const form = postManifest(
			'https://github.com/organizations/example-org/settings/apps/new?state=abc',
			'{"name":"x"}',
		)
		expect(form.method).toBe('post')
		expect(form.action).toBe(
			'https://github.com/organizations/example-org/settings/apps/new?state=abc',
		)
		expect(form.querySelector('input[name="manifest"]').value).toBe(
			'{"name":"x"}',
		)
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

	it('asks integriq for the manifest and posts it to GitHub', async () => {
		const submit = vi
			.spyOn(HTMLFormElement.prototype, 'submit')
			.mockImplementation(() => {})
		post.mockResolvedValue({
			data: {
				action: 'https://github.com/organizations/example-org/settings/apps/new?state=s1',
				manifest: '{"name":"Example Cloud integriq"}',
				webhookActive: false,
			},
		})
		const wrapper = mount(GitHubAppCreate)
		await flushPromises()
		wrapper.vm.organization = 'example-org'
		await wrapper.vm.create()
		expect(post).toHaveBeenCalledWith('/apps/integriq/api/github-app/manifest', {
			ownerType: 'organization',
			organization: 'example-org',
			name: 'Example Cloud integriq',
		})
		expect(submit).toHaveBeenCalledOnce()
		expect(wrapper.vm.banner.type).toBe('warning')
		submit.mockRestore()
	})

	it('shows why the creation could not start', async () => {
		post.mockRejectedValue({
			response: {
				data: {
					message:
						'Name a GitHub organisation, or choose your personal account.',
				},
			},
		})
		const wrapper = mount(GitHubAppCreate)
		await flushPromises()
		await wrapper.vm.create()
		await flushPromises()
		expect(
			wrapper.find('[data-testid="github-app-create-error"]').text(),
		).toContain('Name a GitHub organisation')
	})
})
