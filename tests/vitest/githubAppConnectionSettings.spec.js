// @vitest-environment jsdom

/*!
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * The GitHub App connection section (github-app-connection, task 3.2): the
 * helpers turn the test answer into rows and warning lines, and the section
 * posts the credential id, shows the App, its permissions and repositories,
 * warns per consumer, and names the failing step with what to check.
 *
 * @spec openspec/changes/archive/2026-12-20-github-app-connection/specs/github-app-connection/spec.md#requirement-the-connection-test-proves-the-app-and-its-installation-req-gha-002
 */

import { enableAutoUnmount, flushPromises, mount } from '@vue/test-utils'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import GitHubAppConnectionSettings from '@/views/admin/GitHubAppConnectionSettings.vue'
import {
	disconnectNotes,
	installUrl,
	levelText,
	permissionRows,
	stepHint,
	warningLines,
} from '@/views/admin/githubAppConnection.js'

const { post, get, del } = vi.hoisted(() => ({
	post: vi.fn(),
	del: vi.fn(),
	get: vi.fn(() => Promise.resolve({ data: { connection: {}, defaultName: '' } })),
}))
vi.mock('@nextcloud/axios', () => ({ default: { post, get, delete: del } }))

vi.mock('@nextcloud/router', () => ({ generateUrl: (url) => url }))

vi.mock('@conduction/nextcloud-vue', async () => {
	const { defineComponent, h } = await import('vue')
	return {
		CnConfirmDialog: defineComponent({
			name: 'CnConfirmDialog',
			props: ['dialogTitle', 'message', 'variant', 'confirmLabel'],
			emits: ['close', 'confirm'],
			render() {
				return h('div', { class: 'CnConfirmDialog' }, [
					h(
						'p',
						{ 'data-testid': 'github-app-disconnect-text' },
						this.message,
					),
					h(
						'button',
						{ class: 'confirm', onClick: () => this.$emit('confirm') },
						this.confirmLabel,
					),
				])
			},
		}),
	}
})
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

const working = {
	ok: true,
	app: { slug: 'example-integriq', name: 'Example integriq' },
	account: 'example-org',
	permissions: { metadata: 'read', issues: 'write' },
	events: ['issues', 'issue_comment', 'label'],
	repositories: ['example-org/example-repo', 'example-org/other-repo'],
	repositoryCount: 2,
	webhookSecret: true,
	warnings: {},
}

describe('github App connection helpers', () => {
	it('names access levels and sorts the permission rows', () => {
		expect(levelText('write')).toBe('Read and write')
		expect(levelText(null)).toBe('No access')
		expect(permissionRows(working.permissions)).toEqual([
			{ name: 'issues', level: 'Read and write' },
			{ name: 'metadata', level: 'Read' },
		])
	})

	it('writes one warning line per consumer that lacks something', () => {
		const lines = warningLines({
			'issue-tracker-sync': {
				permissions: { issues: { needed: 'write', granted: 'read' } },
				events: ['issue_comment', 'label'],
			},
		})
		expect(lines).toEqual([
			{
				consumer: 'issue-tracker-sync',
				text: 'Issue sync needs permissions issues: Read and write; events issue_comment, label.',
			},
		])
		expect(warningLines({})).toEqual([])
	})

	it('gives a hint per failed step', () => {
		expect(stepHint('installation')).toContain('installation id')
		expect(stepHint('repositories')).toContain('suspended')
	})
})

describe('GitHubAppConnectionSettings', () => {
	beforeEach(() => {
		post.mockReset()
	})

	it('shows the App, its permissions and its repositories', async () => {
		post.mockResolvedValue({ data: working })
		const wrapper = mount(GitHubAppConnectionSettings)
		await wrapper.setData({ credentialId: ' conn-1 ' })
		await wrapper.find('[data-testid="github-app-test"]').trigger('click')
		await flushPromises()

		expect(post).toHaveBeenCalledWith(
			'/apps/integriq/api/github-app/connections/test',
			{ credentialId: 'conn-1' },
		)
		expect(wrapper.find('[data-testid="github-app-ok"]').text()).toBe(
			'Connected as Example integriq on example-org.',
		)
		const facts = wrapper.find('[data-testid="github-app-permissions"]').text()
		expect(facts).toContain('issuesRead and write')
		expect(facts).toContain('Stored')
		expect(
			wrapper.findAll('[data-testid="github-app-repositories"] li'),
		).toHaveLength(2)
		expect(wrapper.find('[data-testid^="github-app-warning"]').exists()).toBe(
			false,
		)
	})

	it('warns about what a consumer lacks', async () => {
		post.mockResolvedValue({
			data: {
				...working,
				warnings: {
					'issue-tracker-sync': { permissions: {}, events: ['label'] },
				},
			},
		})
		const wrapper = mount(GitHubAppConnectionSettings)
		await wrapper.setData({ credentialId: 'conn-1' })
		await wrapper.find('[data-testid="github-app-test"]').trigger('click')
		await flushPromises()

		expect(
			wrapper
				.find('[data-testid="github-app-warning-issue-tracker-sync"]')
				.text(),
		).toBe('Issue sync needs events label.')
	})

	it('names the failing step and what to check', async () => {
		post.mockResolvedValue({
			data: {
				ok: false,
				step: 'installation',
				message: 'GitHub answered HTTP 404 at step installation.',
			},
		})
		const wrapper = mount(GitHubAppConnectionSettings)
		await wrapper.setData({ credentialId: 'conn-1' })
		await wrapper.find('[data-testid="github-app-test"]').trigger('click')
		await flushPromises()

		const failed = wrapper.find('[data-testid="github-app-failed"]').text()
		expect(failed).toContain('step installation')
		expect(failed).toContain('installation id')
		expect(wrapper.find('[data-testid="github-app-ok"]').exists()).toBe(false)
	})

	it('shows the server message when the test cannot run', async () => {
		post.mockRejectedValue({ response: { data: { message: 'denied' } } })
		const wrapper = mount(GitHubAppConnectionSettings)
		await wrapper.setData({ credentialId: 'conn-1' })
		await wrapper.find('[data-testid="github-app-test"]').trigger('click')
		await flushPromises()

		expect(wrapper.find('[data-testid="github-app-error"]').text()).toBe(
			'denied',
		)
	})

	it("links to GitHub's install page when the App is installed nowhere", async () => {
		get.mockResolvedValueOnce({
			data: {
				connection: {
					slug: 'example-integriq',
					installationId: '',
					credentialId: 'conn-1',
				},
				defaultName: '',
			},
		})
		post.mockResolvedValue({
			data: { ...working, repositories: [], repositoryCount: 0 },
		})
		const wrapper = mount(GitHubAppConnectionSettings)
		await flushPromises()

		const card = wrapper.find('[data-testid="github-app-install"]')
		expect(card.exists()).toBe(true)
		expect(card.find('a').attributes('href')).toBe(
			'https://github.com/apps/example-integriq/installations/new',
		)
	})

	it('shows no install link once the App sees a repository', async () => {
		get.mockResolvedValueOnce({
			data: {
				connection: {
					slug: 'example-integriq',
					installationId: '42',
					credentialId: 'conn-1',
				},
				defaultName: '',
			},
		})
		post.mockResolvedValue({ data: working })
		const wrapper = mount(GitHubAppConnectionSettings)
		await flushPromises()

		expect(
			wrapper.find('[data-testid="github-app-repositories"]').text(),
		).toContain('example-org/example-repo')
		expect(wrapper.find('[data-testid="github-app-install"]').exists()).toBe(
			false,
		)
	})
})

describe('disconnecting the App', () => {
	beforeEach(() => {
		post.mockReset()
		del.mockReset()
		post.mockResolvedValue({ data: working })
	})

	const connected = () =>
		get.mockResolvedValueOnce({
			data: {
				connection: {
					slug: 'example-integriq',
					name: 'Example integriq',
					installationId: '42',
					credentialId: 'conn-1',
				},
				defaultName: '',
			},
		})

	it('offers Disconnect only for a connected App', async () => {
		const empty = mount(GitHubAppConnectionSettings)
		await flushPromises()
		expect(empty.find('[data-testid="github-app-disconnect"]').exists()).toBe(
			false,
		)

		connected()
		const wrapper = mount(GitHubAppConnectionSettings)
		await flushPromises()
		expect(wrapper.find('[data-testid="github-app-disconnect"]').exists()).toBe(
			true,
		)
	})

	it('confirms, disconnects and links the App on GitHub', async () => {
		connected()
		del.mockResolvedValue({
			data: {
				disconnected: true,
				credentialRemoved: true,
				brokerMessage: '',
				appSettingsUrl: 'https://github.com/settings/apps/example-integriq',
			},
		})
		const wrapper = mount(GitHubAppConnectionSettings)
		await flushPromises()

		await wrapper.find('[data-testid="github-app-disconnect"]').trigger('click')
		expect(
			wrapper.find('[data-testid="github-app-disconnect-text"]').text(),
		).toContain('Example integriq')
		await wrapper.find('.CnConfirmDialog .confirm').trigger('click')
		await flushPromises()

		expect(del).toHaveBeenCalledWith('/apps/integriq/api/github-app/connection')
		expect(
			wrapper.find('[data-testid="github-app-disconnected-success"]').exists(),
		).toBe(true)
		expect(
			wrapper.find('[data-testid="github-app-disconnected-warning"]').exists(),
		).toBe(false)
		expect(
			wrapper
				.find('[data-testid="github-app-disconnected-info"] a')
				.attributes('href'),
		).toBe('https://github.com/settings/apps/example-integriq')
		expect(wrapper.find('[data-testid="github-app-disconnect"]').exists()).toBe(
			false,
		)
		expect(wrapper.find('[data-testid="github-app-ok"]').exists()).toBe(false)
	})

	it('says so when the vault kept the credential', () => {
		const notes = disconnectNotes({
			credentialRemoved: false,
			brokerMessage: 'Refused.',
		})
		expect(notes.map((note) => note.type)).toEqual([
			'success',
			'warning',
			'info',
		])
		expect(notes[1].text).toContain('Refused.')
	})
})

describe('installUrl', () => {
	const page = 'https://github.com/apps/example-integriq/installations/new'

	it('links when no installation id is stored and nothing was tested', () => {
		expect(
			installUrl({ slug: 'example-integriq', installationId: '' }, null),
		).toBe(page)
		expect(
			installUrl({ slug: 'example-integriq', installationId: '7' }, null),
		).toBe('')
	})

	it('links when the test failed at the installation, not at another step', () => {
		const facts = { slug: 'example-integriq', installationId: '7' }
		expect(installUrl(facts, { ok: false, step: 'installation' })).toBe(page)
		expect(installUrl(facts, { ok: false, step: 'app' })).toBe('')
	})

	it('links when a working test sees no repository, takes the slug from the test', () => {
		expect(
			installUrl(
				{},
				{
					...working,
					app: { slug: 'example-integriq' },
					repositoryCount: 0,
				},
			),
		).toBe(page)
		expect(installUrl({}, working)).toBe('')
	})

	it('never links for a slug that is no GitHub slug', () => {
		expect(installUrl({ slug: '../evil' }, null)).toBe('')
		expect(installUrl({ slug: '' }, null)).toBe('')
		expect(installUrl(null, null)).toBe('')
	})
})
