// @vitest-environment jsdom

/*!
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * KeyValueEditor (source headers and query parameters) and the script rule
 * form: rows are kept while typed, secrets are masked, and the script limits
 * are stored as numbers or removed when cleared.
 */

import { translate } from '@nextcloud/l10n'
import { mount } from '@vue/test-utils'
import { describe, expect, it, vi } from 'vitest'
import KeyValueEditor from '@/modals/v2/KeyValueEditor.vue'
import ScriptForm from '@/views/Rule/actionForms/ScriptForm.vue'

vi.mock('@nextcloud/vue', async () => {
	const { defineComponent, h } = await import('vue')
	const stub = (name) =>
		defineComponent({
			name,
			props: [
				'modelValue',
				'label',
				'type',
				'placeholder',
				'variant',
				'ariaLabel',
			],
			emits: ['click', 'update:modelValue'],
			render() {
				return h(
					'div',
					{
						class: name,
						'data-label': this.label,
						onClick: () => this.$emit('click'),
					},
					[this.$slots.default?.()],
				)
			},
		})
	return {
		NcButton: stub('NcButton'),
		NcPasswordField: stub('NcPasswordField'),
		NcTextField: stub('NcTextField'),
	}
})

const LABELS = {
	legend: 'Headers',
	keyLabel: 'Name',
	valueLabel: 'Value',
	addLabel: 'Add header',
}

/**
 * Mount the editor with rows.
 *
 * @param {Array<object>} rows The rows.
 * @param {object} extra Extra props.
 * @return {object} The wrapper.
 */
function editor(rows, extra = {}) {
	return mount(KeyValueEditor, { props: { ...LABELS, rows, ...extra } })
}

describe('KeyValueEditor', () => {
	it('shows the legend, help and a row per pair, masking secret-looking values', () => {
		const wrapper = editor(
			[
				{ key: 'Accept', value: 'application/json' },
				{ key: 'X-Api-Key', value: 'abc' },
			],
			{ help: 'Sent with every call.' },
		)

		expect(wrapper.find('legend').text()).toBe('Headers')
		expect(wrapper.find('.cn-kv-editor__help').text()).toBe(
			'Sent with every call.',
		)
		expect(wrapper.findAll('.cn-kv-editor__row')).toHaveLength(2)
		expect(wrapper.findAllComponents({ name: 'NcPasswordField' })).toHaveLength(
			1,
		)
		expect(
			wrapper
				.findAllComponents({ name: 'NcPasswordField' })[0]
				.props('modelValue'),
		).toBe('abc')
	})

	it('has no help line without help', () => {
		expect(editor([]).find('.cn-kv-editor__help').exists()).toBe(false)
	})

	it.each([
		['Authorization', true],
		['client_secret', true],
		['Password', true],
		['access-token', true],
		['credentialName', true],
		['Accept', false],
		['', false],
		[undefined, false],
	])('treats %s as secret: %s', (name, secret) => {
		expect(editor([]).vm.looksSecret(name)).toBe(secret)
	})

	it('adds an empty row without telling the parent, then emits on typing', async () => {
		const wrapper = editor([{ key: 'Accept', value: 'a' }])

		await wrapper.findAllComponents({ name: 'NcButton' }).at(-1).trigger('click')
		expect(wrapper.findAll('.cn-kv-editor__row')).toHaveLength(2)
		expect(wrapper.emitted('update:rows')).toBeUndefined()

		const nameField = wrapper
			.findAll('.cn-kv-editor__row')[1]
			.findAllComponents({ name: 'NcTextField' })[0]
		nameField.vm.$emit('update:modelValue', 'X-Trace')
		expect(wrapper.emitted('update:rows').at(-1)[0]).toEqual([
			{ key: 'Accept', value: 'a' },
			{ key: 'X-Trace', value: '' },
		])
	})

	it('removes a row and tells the parent', async () => {
		const wrapper = editor([
			{ key: 'A', value: '1' },
			{ key: 'B', value: '2' },
		])

		await wrapper
			.findAll('.cn-kv-editor__row')[0]
			.findComponent({ name: 'NcButton' })
			.trigger('click')

		expect(wrapper.emitted('update:rows')[0][0]).toEqual([
			{ key: 'B', value: '2' },
		])
		expect(wrapper.findAll('.cn-kv-editor__row')).toHaveLength(1)
	})

	it('keeps a row being typed when the parent echoes the named rows back', async () => {
		const wrapper = editor([{ key: 'A', value: '1' }])
		wrapper.vm.onAdd()

		await wrapper.setProps({ rows: [{ key: 'A', value: '1' }] })
		expect(wrapper.vm.localRows).toEqual([
			{ key: 'A', value: '1' },
			{ key: '', value: '' },
		])

		await wrapper.setProps({ rows: [{ key: 'C', value: '3' }] })
		expect(wrapper.vm.localRows).toEqual([
			{ key: 'C', value: '3' },
			{ key: '', value: '' },
		])
	})
})

describe('ScriptForm', () => {
	/**
	 * Mount the form with a value.
	 *
	 * @param {object} value The rule configuration.
	 * @return {object} The wrapper.
	 */
	function form(value) {
		return mount(ScriptForm, {
			props: { value },
			global: { mocks: { t: translate } },
		})
	}

	it('shows the script and limits', () => {
		const wrapper = form({ source: 'return item', timeoutMs: 500, memoryMb: 16 })

		expect(wrapper.find('textarea').element.value).toBe('return item')
		const fields = wrapper.findAllComponents({ name: 'NcTextField' })
		expect(fields.map((f) => f.props('modelValue'))).toEqual(['500', '16'])
	})

	it('shows empty fields for a new rule', () => {
		const wrapper = form({})

		expect(wrapper.find('textarea').element.value).toBe('')
		expect(
			wrapper
				.findAllComponents({ name: 'NcTextField' })
				.map((f) => f.props('modelValue')),
		).toEqual(['', ''])
	})

	it('emits the typed script', async () => {
		const wrapper = form({ timeoutMs: 500 })

		await wrapper.find('textarea').setValue('return 1')
		expect(wrapper.emitted('update:value').at(-1)[0]).toEqual({
			timeoutMs: 500,
			source: 'return 1',
		})
	})

	it('stores a limit as a number, removes a cleared one and ignores text', () => {
		const wrapper = form({ source: 's', timeoutMs: 500, memoryMb: 16 })
		const [timeout, memory] = wrapper.findAllComponents({ name: 'NcTextField' })

		timeout.vm.$emit('update:modelValue', '750')
		expect(wrapper.emitted('update:value').at(-1)[0]).toEqual({
			source: 's',
			timeoutMs: 750,
			memoryMb: 16,
		})

		memory.vm.$emit('update:modelValue', '')
		expect(wrapper.emitted('update:value').at(-1)[0]).toEqual({
			source: 's',
			timeoutMs: 500,
		})

		const before = wrapper.emitted('update:value').length
		memory.vm.$emit('update:modelValue', 'lots')
		expect(wrapper.emitted('update:value')).toHaveLength(before)
	})
})
