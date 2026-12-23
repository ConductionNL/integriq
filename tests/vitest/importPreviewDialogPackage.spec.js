// @vitest-environment jsdom

/*!
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * A configuration package is imported from a zip or from its folder: the
 * dialog uploads the files as multipart for the preview, and sends the same
 * files again, with confirmed, on import.
 *
 * @spec openspec/changes/archive/2026-11-30-platform-integrations-as-code/specs/integrations-as-code/spec.md#requirement-a-directory-imports-with-a-preview-and-only-when-confirmed-req-iac-003
 */

import { translate } from '@nextcloud/l10n'
import { flushPromises, mount } from '@vue/test-utils'
import { beforeEach, describe, expect, it, vi } from 'vitest'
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

const PREVIEW = { creates: [{ type: 'source', slug: 'jira-api' }], updates: [] }

/**
 * An open dialog.
 *
 * @return {Promise<object>} the wrapper
 */
async function opened() {
	const wrapper = mount(ImportPreviewDialog, {
		props: { open: false },
		global: { mocks: { t: translate } },
	})
	await wrapper.setProps({ open: true })
	return wrapper
}

/**
 * The files a FormData carries under a key, with the name each was sent as.
 *
 * @param {FormData} form the form
 * @param {string} key the key
 * @return {Array<string>} the file names
 */
function sentNames(form, key) {
	return form.getAll(key).map((file) => file.name)
}

beforeEach(() => post.mockReset())

describe('ImportPreviewDialog packages', () => {
	it('uploads a chosen zip for the preview and again with confirmed on import', async () => {
		const wrapper = await opened()
		const zip = new File(['PK'], 'jira-package.zip', { type: 'application/zip' })
		post.mockResolvedValueOnce({ data: PREVIEW })

		await wrapper.vm.onFileChosen({ target: { files: [zip] } })
		await flushPromises()

		const previewForm = post.mock.calls[0][1]
		expect(previewForm).toBeInstanceOf(FormData)
		expect(sentNames(previewForm, 'file')).toEqual(['jira-package.zip'])
		expect(wrapper.vm.step).toBe('preview')

		post.mockResolvedValueOnce({ data: { ...PREVIEW, written: {} } })
		await wrapper.vm.confirmImport()
		await flushPromises()

		const importForm = post.mock.calls[1][1]
		expect(post.mock.calls[1][0]).toContain('/api/configurations/import')
		expect(importForm.get('confirmed')).toBe('true')
		expect(sentNames(importForm, 'file')).toEqual(['jira-package.zip'])
		expect(wrapper.vm.step).toBe('done')
	})

	it('uploads a chosen folder with each file under its path in the folder', async () => {
		const wrapper = await opened()
		const index = new File(['{}'], 'integriq-configuration.json')
		Object.defineProperty(index, 'webkitRelativePath', {
			value: 'jira-package/integriq-configuration.json',
		})
		const source = new File(['{}'], 'jira-api.json')
		Object.defineProperty(source, 'webkitRelativePath', {
			value: 'jira-package/sources/jira-api.json',
		})
		post.mockResolvedValueOnce({ data: PREVIEW })

		await wrapper.vm.onFolderChosen({ target: { files: [index, source] } })
		await flushPromises()

		expect(sentNames(post.mock.calls[0][1], 'file[]')).toEqual([
			'jira-package/integriq-configuration.json',
			'jira-package/sources/jira-api.json',
		])
		expect(wrapper.vm.step).toBe('preview')
	})

	it('still sends a chosen JSON document as JSON', async () => {
		const wrapper = await opened()
		post.mockResolvedValueOnce({ data: PREVIEW })

		await wrapper.vm.onFileChosen({
			target: {
				files: [
					{
						name: 'config.json',
						text: () => Promise.resolve('{"components":{}}'),
					},
				],
			},
		})
		await flushPromises()

		expect(post.mock.calls[0][1]).toEqual({ document: { components: {} } })
		expect(wrapper.vm.upload).toBeNull()
	})
})
