// @vitest-environment jsdom

/**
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
	levelText,
	permissionRows,
	stepHint,
	warningLines,
} from '@/views/admin/githubAppConnection.js'

const { post, get } = vi.hoisted(() => ({
	post: vi.fn(),
	get: vi.fn(() => Promise.resolve({ data: { connection: {}, defaultName: '' } })),
}))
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
})
