// @vitest-environment jsdom

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * The synchronization's API source editor writes the query parameters and
 * headers the engine sends with every page it fetches: `query` and `headers`
 * under `sourceConfig`, as name/value objects, merged over the source's own.
 *
 * @spec openspec/specs/sync-editor-ui/spec.md#requirement-source-target-configuration-widget-req-syncui-002
 */
import { flushPromises, mount } from '@vue/test-utils'
import { describe, expect, it, vi } from 'vitest'
import KeyValueEditor from '@/modals/v2/KeyValueEditor.vue'
import SyncConfigWidget from '@/views/Synchronization/SyncConfigWidget.vue'

vi.mock('@nextcloud/axios', () => ({
	default: { get: vi.fn(() => Promise.resolve({ data: { results: [] } })) },
}))
vi.mock('@nextcloud/router', () => ({ generateUrl: (url) => url }))
vi.mock('@nextcloud/dialogs', () => ({
	FilePickerType: {},
	getFilePickerBuilder: vi.fn(),
}))

vi.mock('@nextcloud/vue', async () => {
	const { defineComponent, h } = await import('vue')
	const stub = (name) =>
		defineComponent({
			name,
			inheritAttrs: false,
			render() {
				return h('div', { class: name })
			},
		})
	return {
		NcButton: stub('NcButton'),
		NcLoadingIcon: stub('NcLoadingIcon'),
		NcPasswordField: stub('NcPasswordField'),
		NcSelect: stub('NcSelect'),
		NcTextField: stub('NcTextField'),
	}
})

// The widget's computed labels call the global `t`, as Nextcloud provides it.
globalThis.t = (app, text) => text

/**
 * Mount one side of the editor.
 *
 * @param {string} kind source or target.
 * @param {object|Array} config The side's config blob.
 * @param {string} type The side's type.
 * @return {Promise<object>} The wrapper.
 */
async function mountWith(kind, config, type = 'api') {
	const wrapper = mount(SyncConfigWidget, {
		props: { kind, type, config },
		global: { mocks: { t: (app, text) => text } },
	})
	await flushPromises()
	return wrapper
}

describe('SyncConfigWidget request settings', () => {
	it('shows query parameters and headers for an API source', async () => {
		const wrapper = await mountWith('source', {
			endpoint: '/zaken',
			query: { zaakstatus: 'open' },
			headers: { Accept: 'application/json' },
		})
		const editors = wrapper.findAllComponents(KeyValueEditor)
		expect(editors.map((editor) => editor.props('legend'))).toEqual([
			'Query parameters',
			'Headers',
		])
		expect(editors[0].props('rows')).toEqual([
			{ key: 'zaakstatus', value: 'open' },
		])
		expect(editors[1].props('rows')).toEqual([
			{ key: 'Accept', value: 'application/json' },
		])
	})

	it('reads an empty stored list as no rows', async () => {
		const wrapper = await mountWith('source', { query: [], headers: [] })
		expect(wrapper.vm.queryRows).toEqual([])
		expect(wrapper.vm.headerRows).toEqual([])
	})

	it('writes named rows into the config blob and keeps the other keys', async () => {
		const wrapper = await mountWith('source', {
			endpoint: '/zaken',
			query: [],
		})
		wrapper.vm.onPairsUpdate('query', [
			{ key: 'zaakstatus', value: 'open' },
			{ key: '', value: 'half typed' },
		])
		expect(wrapper.emitted('update:config').at(-1)[0]).toEqual({
			endpoint: '/zaken',
			query: { zaakstatus: 'open' },
		})
	})

	it('drops the key when the last row is removed', async () => {
		const wrapper = await mountWith('source', {
			endpoint: '/zaken',
			headers: { Accept: 'application/json' },
		})
		wrapper.vm.onPairsUpdate('headers', [])
		expect(wrapper.emitted('update:config').at(-1)[0]).toEqual({
			endpoint: '/zaken',
		})
	})

	it('draws no request settings on the target side or outside api mode', async () => {
		const target = await mountWith('target', {})
		expect(target.findAllComponents(KeyValueEditor)).toHaveLength(0)

		const file = await mountWith('source', {}, 'file')
		expect(file.findAllComponents(KeyValueEditor)).toHaveLength(0)
	})
})
