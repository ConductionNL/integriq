// @vitest-environment jsdom

/*!
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * The flows of a configuration import in ImportPreviewDialog: the preview
 * says per flow whether it is new, changed or unchanged and which draft
 * version the import leaves it on, and the done step shows what the import did.
 *
 * @spec openspec/changes/portable-flows/specs/configuration-export-import/spec.md#requirement-the-import-preview-shows-what-happens-to-each-flow
 */

import { translate } from '@nextcloud/l10n'
import { flushPromises, mount } from '@vue/test-utils'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { actionLabel, outcome } from '@/components/FlowImportPreview.vue'
import ImportPreviewDialog from '@/dialogs/ImportPreviewDialog.vue'

const { post } = vi.hoisted(() => ({ post: vi.fn() }))
vi.mock('@nextcloud/axios', () => ({ default: { post } }))
vi.mock('@conduction/nextcloud-vue', async () => ({
	CnDialog: (await import('@nextcloud/vue')).NcDialog,
}))
vi.mock('@nextcloud/vue', async () => {
	const { defineComponent, h } = await import('vue')
	const stub = (name) =>
		defineComponent({
			name,
			inheritAttrs: false,
			render() {
				return h('div', { class: name }, [
					this.$slots.default?.(),
					this.$slots.actions?.(),
				])
			},
		})
	return new Proxy(
		{},
		{
			get: (_t, key) =>
				typeof key === 'string' && /^Nc/.test(key) ? stub(key) : undefined,
			has: (_t, key) => typeof key === 'string' && /^Nc/.test(key),
		},
	)
})

globalThis.t = translate

const PREVIEW = {
	creates: [],
	updates: [],
	flows: {
		'sync-issues': {
			name: 'Sync issues',
			action: 'update',
			draft: 'new',
			draftVersion: 5,
			needsPublish: true,
		},
		'sync-worklogs': {
			name: 'Sync worklogs',
			action: 'create',
			draft: 'new',
			draftVersion: 1,
			needsPublish: true,
		},
		helper: {
			name: 'Helper',
			action: 'unchanged',
			draft: null,
			draftVersion: null,
			needsPublish: false,
		},
		broken: {
			name: 'Broken',
			action: 'failed',
			message: 'A flow needs a name.',
		},
	},
}

/**
 * An input change event carrying one file with the given text.
 *
 * @param {string} text the file contents
 * @return {object} the event
 */
function chosen(text) {
	return { target: { files: [{ text: () => Promise.resolve(text) }] } }
}

/**
 * An open dialog with a previewed document.
 *
 * @return {Promise<object>} the wrapper
 */
async function previewed() {
	const wrapper = mount(ImportPreviewDialog, {
		props: { open: false },
		global: { mocks: { t: translate } },
	})
	await wrapper.setProps({ open: true })
	post.mockResolvedValueOnce({ data: PREVIEW })
	await wrapper.vm.onFileChosen(chosen('{"components":{}}'))
	await flushPromises()
	return wrapper
}

/**
 * The text of each flow line.
 *
 * @param {object} wrapper the dialog
 * @return {Array<string>} the lines
 */
function flowLines(wrapper) {
	return wrapper.findAll('[data-testid="preview-flows"] li').map((li) => li.text())
}

beforeEach(() => post.mockReset())

describe('ImportPreviewDialog flows', () => {
	it('lists each flow with what happens and its version outcome', async () => {
		const lines = flowLines(await previewed())

		expect(lines).toHaveLength(4)
		expect(lines[0]).toContain('Sync issues')
		expect(lines[0]).toContain('Changed')
		expect(lines[0]).toContain(
			'New draft version 5. The published version keeps running until you publish the draft.',
		)
		expect(lines[1]).toContain('New')
		expect(lines[1]).toContain('Created as a disabled draft.')
		expect(lines[2]).toContain('Unchanged')
		expect(lines[3]).toContain('A flow needs a name.')
	})

	it('shows no flow section when the document carries no flows', async () => {
		const wrapper = mount(ImportPreviewDialog, {
			props: { open: false },
			global: { mocks: { t: translate } },
		})
		await wrapper.setProps({ open: true })
		post.mockResolvedValueOnce({ data: { creates: [] } })
		await wrapper.vm.onFileChosen(chosen('{"components":{}}'))
		await flushPromises()

		expect(wrapper.find('[data-testid="preview-flows"]').exists()).toBe(false)
	})

	it('shows what the import did to each flow on the done step', async () => {
		const wrapper = await previewed()
		post.mockResolvedValueOnce({
			data: {
				...PREVIEW,
				flows: {
					'sync-issues': {
						name: 'Sync issues',
						action: 'update',
						draft: 'existing',
						draftVersion: 5,
					},
				},
				written: { flows: ['sync-issues'] },
			},
		})

		await wrapper.vm.confirmImport()
		await flushPromises()

		expect(wrapper.vm.step).toBe('done')
		expect(flowLines(wrapper)).toEqual([
			expect.stringContaining('Updates draft version 5.'),
		])
	})

	it('words every outcome', () => {
		expect(actionLabel({ action: 'failed' })).toBe('Failed')
		expect(outcome({ action: 'update', draft: null })).toBe(
			'Details updated. The version stays the same.',
		)
		expect(outcome({ action: 'unchanged' })).toBe('')
	})
})
