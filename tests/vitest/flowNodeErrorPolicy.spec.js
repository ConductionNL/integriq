// @vitest-environment jsdom

import { useFlowStore } from '@conduction/nextcloud-vue/dist/esm/composables/useFlowStore.js'
/**
 * SPDX-FileCopyrightText: 2026 Conduction / Integriq Contributors
 * SPDX-License-Identifier: EUPL-1.2
 *
 * The "When this step fails" choice in the patched flow step dialog.
 *
 * OpenRegister's flow engine reads a step's error policy from `onError` on the
 * step itself. Written inside `config` it is ignored by the engine and the
 * flow save is refused, so the place the dialog writes it is the whole point:
 * these specs assert the node's top level, and that `config` is left alone.
 *
 * @spec openspec/specs/flow-orchestration/spec.md#requirement-per-step-onerror-policy-governs-failure-handling-req-006
 */
import { mount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import CnFlowNodeEditModal from '@/dialogs/nextcloud-vue/CnFlowNodeEditModal.vue'
import {
	storedErrorPolicy,
	withErrorPolicy,
} from '@/dialogs/nextcloud-vue/flowNodeErrorPolicy.js'

vi.mock('@nextcloud/axios', () => ({
	default: { get: vi.fn(), post: vi.fn(), put: vi.fn() },
}))
vi.mock('@nextcloud/auth', () => ({ getCurrentUser: () => ({ uid: 'admin' }) }))

// The dialog's own logic is under test, not the Nextcloud widgets it renders.
vi.mock('@nextcloud/vue', async () => {
	const { defineComponent, h } = await import('vue')
	const stub = (name, props) =>
		defineComponent({ name, props, render: () => h('div', { class: name }) })
	return {
		NcButton: stub('NcButton', ['variant', 'disabled']),
		NcCheckboxRadioSwitch: stub('NcCheckboxRadioSwitch', ['modelValue', 'type']),
		NcDialog: defineComponent({
			name: 'NcDialog',
			props: ['size', 'name'],
			setup:
				(props, { slots }) =>
				() =>
					h('div', [slots.default?.(), slots.actions?.()]),
		}),
		NcSelect: stub('NcSelect', [
			'modelValue',
			'options',
			'inputLabel',
			'clearable',
			'loading',
			'placeholder',
			'multiple',
			'keepOpen',
		]),
		NcTextArea: stub('NcTextArea', [
			'modelValue',
			'label',
			'error',
			'helperText',
			'rows',
		]),
		NcTextField: stub('NcTextField', [
			'modelValue',
			'label',
			'placeholder',
			'helperText',
			'type',
		]),
	}
})
vi.mock(
	'@conduction/nextcloud-vue/dist/esm/components/CnCronField/CnCronField.vue.js',
	async () => {
		const { defineComponent, h } = await import('vue')
		return {
			default: defineComponent({
				name: 'CnCronField',
				render: () => h('div'),
			}),
		}
	},
)

/** Deterministic stand-in for the app's global `t` (see src/main.js). */
const t = (app, text) => text

const sourceCall = {
	id: 'call',
	type: 'openconnector.source-call',
	config: { source: 'src-1', endpoint: '/ping', method: 'GET' },
}
const editFields = { id: 'edit', type: 'openregister.set-fields', config: {} }

describe('withErrorPolicy', () => {
	it('sets the policy on the node itself and leaves config alone', () => {
		const [call, edit] = withErrorPolicy(
			[sourceCall, editFields],
			'call',
			'continue',
		)

		expect(call.onError).toBe('continue')
		expect(call.config).toEqual(sourceCall.config)
		expect(call.config).not.toHaveProperty('onError')
		expect(edit).toBe(editFields)
	})

	it('removes the key for stop, the engine default', () => {
		const [call] = withErrorPolicy(
			[{ ...sourceCall, onError: 'dead_letter' }],
			'call',
			'stop',
		)

		expect(call).not.toHaveProperty('onError')
	})
})

describe('storedErrorPolicy', () => {
	it('reads the policy from the node, not from config', () => {
		expect(storedErrorPolicy({ onError: 'continue' })).toBe('continue')
		expect(storedErrorPolicy({ config: { onError: 'continue' } })).toBeNull()
	})
})

describe('CnFlowNodeEditModal (patched)', () => {
	let store

	beforeEach(() => {
		setActivePinia(createPinia())
		store = useFlowStore()
		store.flow = { id: 'flow-1', nodes: [sourceCall, editFields], edges: [] }
		store.editingNodeId = 'call'
	})

	/**
	 * Mount the dialog on the store's editing node.
	 *
	 * @return {object} The wrapper.
	 */
	function mountDialog() {
		return mount(CnFlowNodeEditModal, {
			global: {
				mocks: { t },
			},
		})
	}

	it('offers stop, continue and dead letter, with stop selected by default', () => {
		const wrapper = mountDialog()

		expect(wrapper.vm.errorPolicyOptions.map((option) => option.id)).toEqual([
			'stop',
			'continue',
			'dead_letter',
		])
		expect(wrapper.vm.selectedErrorPolicy.id).toBe('stop')
	})

	it('saves the picked policy on the node on Done', async () => {
		const wrapper = mountDialog()

		wrapper.vm.draft.onError = 'continue'
		wrapper.vm.done()

		const saved = store.flow.nodes.find((node) => node.id === 'call')
		expect(saved.onError).toBe('continue')
		expect(saved.config).not.toHaveProperty('onError')
		expect(store.editingNodeId).toBeNull()
	})

	it('leaves the node without the key when the policy stays at stop', () => {
		const wrapper = mountDialog()

		wrapper.vm.done()

		expect(
			store.flow.nodes.find((node) => node.id === 'call'),
		).not.toHaveProperty('onError')
	})
})
