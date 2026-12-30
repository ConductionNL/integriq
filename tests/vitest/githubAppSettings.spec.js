// @vitest-environment jsdom

/*!
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * The Connections tab's GitHub App section draws the registration panel of the
 * `github-app` source, so the one way to create the App is that source's
 * registration (integriq#5809).
 *
 * @spec openspec/specs/github-app-connection/spec.md#requirement-the-github-app-is-connected-through-the-github-app-sources-registration-req-gha-011
 */

import { flushPromises, mount } from '@vue/test-utils'
import { afterEach, describe, expect, it, vi } from 'vitest'
import GitHubAppSettings, { githubAppSource, registrationOutcome } from '@/views/admin/GitHubAppSettings.vue'

const { get } = vi.hoisted(() => ({ get: vi.fn() }))
vi.mock('@nextcloud/axios', () => ({ default: { get } }))
vi.mock('@nextcloud/l10n', () => ({ translate: (app, text) => text }))
vi.mock('@nextcloud/auth', () => ({ getRequestToken: () => 'token-1' }))
vi.mock('@nextcloud/router', () => ({ generateUrl: (path) => '/index.php' + path }))
vi.mock('@nextcloud/vue', async () => {
	const { defineComponent, h } = await import('vue')
	return {
		NcButton: defineComponent({
			name: 'NcButton',
			props: ['variant', 'disabled'],
			render() {
				return h('button', { type: 'button' }, this.$slots.default?.())
			},
		}),
		NcNoteCard: defineComponent({
			name: 'NcNoteCard',
			props: ['type'],
			render() {
				return h('div', { class: 'note', 'data-type': this.type }, this.$slots.default?.())
			},
		}),
	}
})

const SOURCE = {
	'@self': { id: 'gh-src' },
	slug: 'github-app',
	configuration: { registration: { manifestTemplate: { name: 'x' } } },
}

afterEach(() => {
	get.mockReset()
	window.history.replaceState(null, '', '/')
})

describe('GitHubAppSettings', () => {
	it('draws the registration of the github-app source, posting to its start endpoint', async () => {
		get.mockResolvedValue({ data: { results: [{ slug: 'github-api' }, SOURCE] } })
		const wrapper = mount(GitHubAppSettings, { attachTo: document.body })
		await flushPromises()

		expect(get).toHaveBeenCalledWith('/index.php/apps/openregister/api/objects/integriq/source', { params: { slug: 'github-app', _limit: 5 } })
		const form = wrapper.find('[data-testid="source-app-registration-form"]')
		expect(form.attributes('action')).toBe('/index.php/apps/integriq/api/sources/gh-src/app-registration/start')
		expect(wrapper.find('[data-testid="github-app-missing"]').exists()).toBe(false)
	})

	it('says to import the package when there is no github-app source', async () => {
		get.mockResolvedValue({ data: { results: [] } })
		const wrapper = mount(GitHubAppSettings)
		await flushPromises()

		expect(wrapper.find('[data-testid="github-app-missing"]').text()).toContain('github-app configuration package')
		expect(wrapper.find('[data-testid="source-app-registration-panel"]').exists()).toBe(false)
	})

	it('treats a failed lookup as a missing source', async () => {
		get.mockRejectedValue(new Error('down'))
		const wrapper = mount(GitHubAppSettings)
		await flushPromises()

		expect(wrapper.find('[data-testid="github-app-missing"]').exists()).toBe(true)
	})

	it('shows the outcome the registration callback came back with', async () => {
		get.mockResolvedValue({ data: { results: [SOURCE] } })
		window.history.replaceState(null, '', '/?appRegistrationError=Start+again#connections')
		const wrapper = mount(GitHubAppSettings)
		await flushPromises()

		const note = wrapper.find('[data-testid="github-app-outcome"]')
		expect([note.attributes('data-type'), note.text()]).toEqual(['error', 'Start again'])
	})
})

describe('registrationOutcome', () => {
	it('reads an error, an installation, or nothing', () => {
		expect(registrationOutcome('?appRegistrationError=No')).toEqual({ type: 'error', text: 'No' })
		expect(registrationOutcome('?appRegistration=installed')).toEqual({ type: 'success', text: 'The GitHub App is installed and connected.' })
		expect(registrationOutcome('?appRegistration=created')).toBeNull()
		expect(registrationOutcome('')).toBeNull()
	})
})

describe('githubAppSource', () => {
	it('picks the github-app row only', () => {
		expect(githubAppSource({ data: { results: [{ slug: 'other' }, SOURCE] } })).toBe(SOURCE)
		expect(githubAppSource({ data: { results: [{ slug: 'other' }] } })).toBeNull()
		expect(githubAppSource(undefined)).toBeNull()
	})
})
