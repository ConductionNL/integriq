// @vitest-environment jsdom

/*!
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * SourceFormDialog, the Source detail page's `form-dialog`: it renders the
 * shared CnFormDialog with SourceFormFields as its form, over the main and
 * advanced source fields plus `configuration`, and hands the slot's confirm
 * result (or the error it threw) back to the dialog.
 *
 * @spec openspec/specs/http-call-engine/spec.md#requirement-credentialref-source-authentication-contract-req-sbc-001
 */

import { flushPromises, mount } from '@vue/test-utils'
import { describe, expect, it, vi } from 'vitest'
import SourceFormDialog from '@/modals/v2/SourceFormDialog.vue'
import { ADVANCED_FIELDS, MAIN_FIELDS } from '@/modals/v2/sourceConfiguration.js'

const { setResult } = vi.hoisted(() => ({ setResult: vi.fn() }))

vi.mock('@conduction/nextcloud-vue', async () => {
	const { defineComponent, h } = await import('vue')
	return {
		CnFormDialog: defineComponent({
			name: 'CnFormDialog',
			props: ['schema', 'item', 'dialogTitle', 'includeFields'],
			emits: ['confirm', 'close'],
			methods: { setResult },
			render() {
				return h(
					'div',
					this.$slots.form?.({ fields: [], formData: { name: 'S' } }),
				)
			},
		}),
	}
})
vi.mock('@/modals/v2/SourceFormFields.vue', async () => {
	const { defineComponent, h } = await import('vue')
	return {
		default: defineComponent({
			name: 'SourceFormFields',
			props: ['fields', 'formData'],
			render: () => h('span'),
		}),
	}
})

/**
 * Mount the dialog.
 *
 * @param {object} props The props.
 * @return {object} The wrapper.
 */
function dialog(props = {}) {
	setResult.mockReset()
	return mount(SourceFormDialog, { props: { show: true, ...props } })
}

describe('SourceFormDialog', () => {
	it('renders nothing while hidden', () => {
		const wrapper = dialog({ show: false })
		expect(wrapper.findComponent({ name: 'CnFormDialog' }).exists()).toBe(false)
	})

	it('edits the main and advanced fields and the configuration through SourceFormFields', () => {
		const item = { id: 's-1' }
		const schema = { slug: 'source' }
		const wrapper = dialog({ item, schema })
		const form = wrapper.findComponent({ name: 'CnFormDialog' })

		expect(form.props()).toMatchObject({
			item,
			schema,
			dialogTitle: 'Edit source',
			includeFields: [...MAIN_FIELDS, ...ADVANCED_FIELDS, 'configuration'],
		})
		expect(
			wrapper.findComponent({ name: 'SourceFormFields' }).props('formData'),
		).toEqual({ name: 'S' })
	})

	it('hands the confirm result to the dialog, or success when there is none', async () => {
		const confirm = vi.fn().mockResolvedValue({ error: 'Name taken' })
		const wrapper = dialog({ confirm })
		const form = wrapper.findComponent({ name: 'CnFormDialog' })

		form.vm.$emit('confirm', { name: 'S' })
		await flushPromises()
		expect(confirm).toHaveBeenCalledWith({ name: 'S' })
		expect(setResult).toHaveBeenLastCalledWith({ error: 'Name taken' })

		confirm.mockResolvedValue(undefined)
		form.vm.$emit('confirm', { name: 'S' })
		await flushPromises()
		expect(setResult).toHaveBeenLastCalledWith({ success: true })
	})

	it('reports a thrown save as an error, with its message or a fallback', async () => {
		const confirm = vi.fn().mockRejectedValue(new Error('Network down'))
		const wrapper = dialog({ confirm })
		const form = wrapper.findComponent({ name: 'CnFormDialog' })

		form.vm.$emit('confirm', {})
		await flushPromises()
		expect(setResult).toHaveBeenLastCalledWith({ error: 'Network down' })

		confirm.mockRejectedValue({})
		form.vm.$emit('confirm', {})
		await flushPromises()
		expect(setResult).toHaveBeenLastCalledWith({
			error: 'Failed to save source',
		})
	})

	it('saves as success without a confirm binding and closes through the slot', async () => {
		const close = vi.fn()
		const wrapper = dialog({ close })
		const form = wrapper.findComponent({ name: 'CnFormDialog' })

		form.vm.$emit('confirm', {})
		await flushPromises()
		expect(setResult).toHaveBeenLastCalledWith({ success: true })

		form.vm.$emit('close')
		expect(close).toHaveBeenCalledTimes(1)
		expect(() =>
			dialog().findComponent({ name: 'CnFormDialog' }).vm.$emit('close'),
		).not.toThrow()
	})
})
