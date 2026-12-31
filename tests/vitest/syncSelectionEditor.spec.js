// @vitest-environment jsdom

/*!
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * The synchronization editor shows the selection fields a synchronization
 * declares and saves what is typed there as `conditions`, next to the
 * builder's own conditions (Ruben, 10 Dec 2026, decision 6; REQ-CMKT-002).
 * Mounts the real modal and the real selection fields.
 *
 * @spec openspec/changes/archive/2026-12-12-connectors-course-marketplace/specs/course-marketplace-connectors/spec.md#requirement-an-administrator-imports-a-selection-not-the-whole-catalogue-req-cmkt-002
 */

import { flushPromises, mount } from '@vue/test-utils'
import { readFileSync } from 'node:fs'
import { join } from 'node:path'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import SynchronizationEditorModal from '@/modals/v2/SynchronizationEditorModal.vue'
import SyncSelectionFields from '@/views/Synchronization/SyncSelectionFields.vue'
const { get, post } = vi.hoisted(() => ({ get: vi.fn(), post: vi.fn() }))
vi.mock('@nextcloud/axios', () => ({ default: { get, post } }))
vi.mock('@nextcloud/dialogs', () => ({ showSuccess: vi.fn(), showError: vi.fn() }))
vi.mock('@conduction/nextcloud-vue', async () => {
	const { defineComponent, h } = await import('vue')
	const stub = (name) =>
		defineComponent({
			name,
			render() {
				return h('div', this.$slots.default?.())
			},
		})
	return {
		CnDialog: (await import('@nextcloud/vue')).CnDialog,
		CnTab: stub('CnTab'),
		CnTabs: stub('CnTabs'),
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
				return h('div', { class: name }, [
					this.$slots.icon?.(),
					this.$slots.default?.(),
				])
			},
		})
	const named = {
		NcButton: stub('NcButton', ['variant', 'disabled', 'title', 'ariaLabel']),
		CnDialog: stub('CnDialog', ['name', 'size', 'open']),
		NcNoteCard: stub('NcNoteCard', ['type']),
		NcSelect: stub('NcSelect', [
			'inputId',
			'inputLabel',
			'ariaLabelCombobox',
			'modelValue',
			'options',
			'clearable',
			'disabled',
		]),
		NcTextArea: stub('NcTextArea', ['label', 'modelValue']),
		NcTextField: stub('NcTextField', [
			'label',
			'modelValue',
			'disabled',
			'helperText',
		]),
	}
	return new Proxy(named, {
		get: (target, key) =>
			key in target
				? target[key]
				: typeof key === 'string' && /^Nc/.test(key)
					? stub(key)
					: undefined,
		has: (target, key) =>
			key in target || (typeof key === 'string' && /^Nc/.test(key)),
	})
})

const root = join(__dirname, '..', '..')
const mocks = {
	t: (app, text, vars) =>
		text.replace(/\{(\w+)\}/g, (m, k) => (vars && k in vars ? vars[k] : m)),
	n: (app, one) => one,
}

/**
 * Mount the editor over one synchronization.
 *
 * @param {object} item the synchronization being edited
 * @param {Function} confirm the save binding
 * @return {object} the wrapper
 */
function mountEditor(item, confirm = vi.fn().mockResolvedValue(undefined)) {
	return mount(SynchronizationEditorModal, {
		props: { show: true, item, confirm, close: vi.fn() },
		global: {
			mocks,
			stubs: {
				SyncConfigWidget: true,
				SyncMappingPicker: true,
				SyncReferenceList: true,
				RuleConditionGroup: true,
			},
		},
	})
}

const fragment = JSON.parse(
	readFileSync(
		join(root, 'lib/Settings/register.d/course-marketplace-connectors.json'),
		'utf8',
	),
)
const go1Course = fragment.components.objects.find(
	(o) =>
		o['@self'].schema === 'synchronization'
		&& o['@self'].slug === 'course-marketplace-go1-course',
)
const selections = JSON.parse(
	readFileSync(
		join(root, 'tests/fixtures/course-marketplace/selections.json'),
		'utf8',
	),
)
const dutchAvg = selections.cases.find((c) => c.name === 'Dutch courses on AVG')

/**
 * The text field of one selection kind.
 *
 * @param {object} wrapper the mounted editor
 * @param {string} kind collection, language or text
 * @return {object} the NcTextField
 */
function selectionField(wrapper, kind) {
	return wrapper
		.findComponent(SyncSelectionFields)
		.findAllComponents({ name: 'NcTextField' })
		.find(
			(candidate) =>
				candidate.attributes('data-testid') === 'sync-selection-' + kind,
		)
}

describe('the selection on the synchronization editor', () => {
	beforeEach(() => {
		get.mockReset()
		post.mockReset()
		get.mockResolvedValue({ data: { enabled: false } })
		post.mockResolvedValue({ data: { valid: true } })
	})

	it('shows collection, language and text filter for a course marketplace synchronization', async () => {
		const wrapper = mountEditor({ ...go1Course, id: 's1' })
		await flushPromises()

		const fields = wrapper.findComponent(SyncSelectionFields)
		expect(fields.exists()).toBe(true)
		expect(fields.props('fields').map((f) => f.kind)).toEqual([
			'collection',
			'language',
			'text',
		])
		expect(
			['collection', 'language', 'text'].map((kind) =>
				selectionField(wrapper, kind).props('label'),
			),
		).toEqual(['Collections', 'Languages', 'Text filter'])
	})

	it('shows no selection for a synchronization that declares none', async () => {
		const wrapper = mountEditor({
			id: 's2',
			name: 'Plain',
			sourceType: 'api',
			sourceConfig: {},
			conditions: [],
		})
		await flushPromises()

		expect(wrapper.findComponent(SyncSelectionFields).exists()).toBe(false)
	})

	it('saves Dutch courses on AVG as exactly the conditions the engine is tested with', async () => {
		const confirm = vi.fn().mockResolvedValue(undefined)
		const wrapper = mountEditor({ ...go1Course, id: 's1' }, confirm)
		await flushPromises()

		await selectionField(wrapper, 'language').vm.$emit('update:modelValue', 'nl')
		await selectionField(wrapper, 'text').vm.$emit('update:modelValue', 'AVG')
		await wrapper.vm.onSave()

		expect(confirm).toHaveBeenCalledTimes(1)
		const saved = confirm.mock.calls[0][0]
		expect(saved.conditions).toEqual(dutchAvg.conditions.go1)
		expect(saved).not.toHaveProperty('selection')
	})

	it("reads a stored selection into the fields and keeps the builder's own condition", async () => {
		const own = { '==': [{ var: 'type' }, 'course'] }
		const confirm = vi.fn().mockResolvedValue(undefined)
		const wrapper = mountEditor(
			{
				...go1Course,
				id: 's1',
				conditions: [own, ...dutchAvg.conditions.go1],
			},
			confirm,
		)
		await flushPromises()

		expect(selectionField(wrapper, 'language').props('modelValue')).toBe('nl')
		expect(selectionField(wrapper, 'text').props('modelValue')).toBe('AVG')
		expect(selectionField(wrapper, 'collection').props('modelValue')).toBe('')

		await selectionField(wrapper, 'text').vm.$emit('update:modelValue', '')
		await wrapper.vm.onSave()

		const saved = confirm.mock.calls[0][0].conditions
		expect(saved).toHaveLength(2)
		expect(JSON.stringify(saved[0])).toContain('"type"')
		expect(saved[1]).toEqual(dutchAvg.conditions.go1[0])
	})
})
