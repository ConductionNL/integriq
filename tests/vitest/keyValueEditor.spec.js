// @vitest-environment jsdom

/*!
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * KeyValueEditor: name/value rows for a source's headers and query
 * parameters. Secret-looking names get a password field, a row being typed
 * survives a parent update, and every change goes up through update:rows.
 *
 * @spec openspec/specs/http-call-engine/spec.md#requirement-a-source-logs-in-with-the-login-it-declares-req-sdl-001
 */

import { mount } from '@vue/test-utils'
import { describe, expect, it, vi } from 'vitest'
import KeyValueEditor from '@/modals/v2/KeyValueEditor.vue'

vi.mock('@nextcloud/vue', async () => {
	const { defineComponent, h } = await import('vue')
	const field = (name) =>
		defineComponent({
			name,
			props: ['modelValue', 'label'],
			emits: ['update:modelValue'],
			render() {
				return h('input', {
					'data-kind': name,
					value: this.modelValue,
					onInput: (e) => this.$emit('update:modelValue', e.target.value),
				})
			},
		})
	return {
		NcTextField: field('NcTextField'),
		NcPasswordField: field('NcPasswordField'),
		NcButton: defineComponent({
			name: 'NcButton',
			emits: ['click'],
			render() {
				return h(
					'button',
					{ onClick: () => this.$emit('click') },
					this.$slots.default?.(),
				)
			},
		}),
	}
})

const props = {
	legend: 'Headers',
	keyLabel: 'Name',
	valueLabel: 'Value',
	addLabel: 'Add header',
}

const make = (rows) => mount(KeyValueEditor, { props: { ...props, rows } })

describe('KeyValueEditor', () => {
	it('shows a password field only for secret-looking names', () => {
		const w = make([
			{ key: 'X-Api-Key', value: 'a' },
			{ key: 'Accept', value: 'b' },
			{ key: 'Authorization', value: 'c' },
		])
		expect(w.findAll('[data-kind="NcPasswordField"]')).toHaveLength(2)
		expect(w.findAll('[data-kind="NcTextField"]')).toHaveLength(4)
		expect(w.vm.looksSecret(undefined)).toBe(false)
		expect(w.vm.looksSecret('db_Passwd')).toBe(true)
	})

	it('emits the edited rows and leaves the others alone', async () => {
		const w = make([
			{ key: 'a', value: '1' },
			{ key: 'b', value: '2' },
		])
		const inputs = w.findAll('input')
		await inputs[1].setValue('9')
		expect(w.emitted('update:rows').at(-1)[0]).toEqual([
			{ key: 'a', value: '9' },
			{ key: 'b', value: '2' },
		])
	})

	it('adds an empty row without emitting, and removes a row with emit', async () => {
		const w = make([{ key: 'a', value: '1' }])
		await w.find('.cn-kv-editor__add').trigger('click')
		expect(w.findAll('.cn-kv-editor__row')).toHaveLength(2)
		expect(w.emitted('update:rows')).toBeUndefined()
		await w.find('.cn-kv-editor__row button').trigger('click')
		expect(w.findAll('.cn-kv-editor__row')).toHaveLength(1)
		expect(w.emitted('update:rows').at(-1)[0]).toEqual([{ key: '', value: '' }])
	})

	it('takes over rows changed elsewhere but keeps a row being typed', async () => {
		const w = make([{ key: 'a', value: '1' }])
		await w.find('.cn-kv-editor__add').trigger('click')
		await w.setProps({
			rows: [
				{ key: 'a', value: '1' },
				{ key: 'z', value: '26' },
			],
		})
		expect(w.vm.localRows).toEqual([
			{ key: 'a', value: '1' },
			{ key: 'z', value: '26' },
			{ key: '', value: '' },
		])
	})

	it('does not touch local rows when the parent sends the same named rows', async () => {
		const w = make([{ key: 'a', value: '1' }])
		const before = w.vm.localRows
		await w.setProps({ rows: [{ key: 'a', value: '1' }] })
		expect(w.vm.localRows).toBe(before)
	})
})
