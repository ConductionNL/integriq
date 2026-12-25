// @vitest-environment jsdom

/*!
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * A configuration package is imported from a zip or from its folder. A zip is
 * uploaded as multipart for the preview and again, with confirmed, on import;
 * a folder is joined in the browser and sent as one JSON document.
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

/**
 * A chosen folder file holding a JSON value, under its path in the folder
 * (File-like: jsdom's File has no text()).
 *
 * @param {string} path the path in the chosen folder
 * @param {object} value the JSON value
 * @return {object} the file
 */
function inFolder(path, value) {
	return {
		name: path.split('/').pop(),
		webkitRelativePath: path,
		text: () => Promise.resolve(JSON.stringify(value)),
	}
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

	it('joins a chosen folder into one JSON document for the preview and the import', async () => {
		const wrapper = await opened()
		const files = [
			inFolder('jira-package/integriq-configuration.json', {
				configuration: 'jira',
				files: { sources: ['sources/jira-api.json'] },
				format: 1,
			}),
			inFolder('jira-package/sources/jira-api.json', { slug: 'jira-api' }),
		]
		post.mockResolvedValueOnce({ data: PREVIEW })

		await wrapper.vm.onFolderChosen({ target: { files } })
		await flushPromises()

		const joined = {
			components: {
				sources: { 'jira-api': { slug: 'jira-api' } },
				mappings: {},
				rules: {},
				endpoints: {},
				synchronizations: {},
				jobs: {},
			},
		}
		expect(post.mock.calls[0][1]).toEqual({ document: joined })
		expect(wrapper.vm.upload).toBeNull()
		expect(wrapper.vm.step).toBe('preview')

		post.mockResolvedValueOnce({ data: { ...PREVIEW, written: {} } })
		await wrapper.vm.confirmImport()
		await flushPromises()

		expect(post.mock.calls[1][1]).toEqual({ document: joined, confirmed: true })
	})

	it('sends a folder of more files than max_file_uploads as one request', async () => {
		const wrapper = await opened()
		const listed = Array.from({ length: 57 }, (_, n) => `mappings/m-${n}.json`)
		const files = [
			inFolder('pkg/integriq-configuration.json', {
				files: { mappings: listed },
			}),
			...listed.map((path) => inFolder(`pkg/${path}`, { name: path })),
		]
		post.mockResolvedValueOnce({ data: PREVIEW })

		await wrapper.vm.onFolderChosen({ target: { files } })
		await flushPromises()

		expect(wrapper.vm.errorMessage).toBe('')
		expect(post).toHaveBeenCalledTimes(1)
		const sent = post.mock.calls[0][1]
		expect(sent).not.toBeInstanceOf(FormData)
		expect(Object.keys(sent.document.components.mappings)).toHaveLength(57)
	})

	it('shows why a chosen folder is no package and posts nothing', async () => {
		const wrapper = await opened()

		await wrapper.vm.onFolderChosen({
			target: { files: [inFolder('pkg/sources/a.json', { slug: 'a' })] },
		})
		await flushPromises()

		expect(post).not.toHaveBeenCalled()
		expect(wrapper.vm.errorMessage).toContain('integriq-configuration.json')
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
