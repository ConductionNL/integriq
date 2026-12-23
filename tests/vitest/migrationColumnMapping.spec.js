// @vitest-environment jsdom

/*!
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * The migration page: pick a source, write a column mapping, save it after
 * the check, and run the read-only test (migration-source-adapters task 2).
 *
 * The four migration-source routes had no caller in src/. These tests mount
 * the real editor dialog (the Migrations index's form-dialog slot) and the
 * real test-run panel (its below-header slot) and assert the requests they
 * send. The stored payload is
 * compared with tests/fixtures/migration/column-mapping-stored-payload.json,
 * which ColumnMappingStoredPayloadTest validates against the register's
 * column_mapping schema, so what the page writes is what the register takes.
 *
 * @spec openspec/specs/migration-sources/spec.md#requirement-a-file-is-read-through-a-stored-column-mapping-req-msa-002
 */

import { flushPromises, mount } from '@vue/test-utils'
import { readFileSync } from 'node:fs'
import { join } from 'node:path'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import MigrationTestRunPanel from '@/components/MigrationTestRunPanel.vue'
import ColumnMappingEditorModal from '@/modals/Migration/ColumnMappingEditorModal.vue'
import {
	columnsFrom,
	draftFromPreset,
	draftFromStored,
	previewRequest,
	storedPayload,
	validateRequest,
} from '@/views/Migration/columnMappingDraft.js'

const { get, post, put } = vi.hoisted(() => ({
	get: vi.fn(),
	post: vi.fn(),
	put: vi.fn(),
}))
vi.mock('@nextcloud/axios', () => ({ default: { get, post, put } }))
vi.mock('@nextcloud/router', () => ({ generateUrl: (url) => url }))
vi.mock('@nextcloud/dialogs', () => ({ showSuccess: vi.fn() }))

vi.mock('@conduction/nextcloud-vue', async () => ({
	CnDialog: (await import('@nextcloud/vue')).CnDialog,
}))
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
					this.$slots.default?.(),
				)
			},
		})
	const dialog = defineComponent({
		name: 'CnDialog',
		props: ['name', 'size', 'noClose'],
		render() {
			return h('div', { class: 'CnDialog' }, [
				this.$slots.default?.(),
				this.$slots.actions?.(),
			])
		},
	})
	return {
		CnDialog: dialog,
		NcButton: stub('NcButton', ['variant', 'disabled']),
		NcNoteCard: stub('NcNoteCard', ['type']),
		NcSelect: stub('NcSelect', ['modelValue', 'options', 'inputLabel']),
		NcTextField: stub('NcTextField', ['modelValue', 'label']),
	}
})

const FIXTURE = JSON.parse(
	readFileSync(
		join(__dirname, '../fixtures/migration/column-mapping-stored-payload.json'),
		'utf8',
	),
)

const CASE_SCHEMA = {
	id: 12,
	slug: 'case',
	title: 'Case',
	properties: { reference: {}, requesterName: {}, city: {} },
	required: ['reference'],
}

const STORED = {
	id: 'cm-1',
	name: 'Zaken uit het oude systeem',
	kind: 'case',
	targetSchema: 'case',
	columns: { zaaknummer: 'reference', naam: 'requesterName', plaats: 'city' },
	identifierColumn: 'zaaknummer',
	version: 2,
}

/**
 * Answer the page's four GETs.
 *
 * @param {string} url the requested url
 * @return {Promise<object>} the response
 */
function answerGet(url) {
	if (url.endsWith('/column-mapping/presets')) {
		return Promise.resolve({ data: { results: [] } })
	}
	if (url.endsWith('/api/migration-sources')) {
		return Promise.resolve({
			data: {
				results: [
					{
						id: 'file',
						label: 'Delivered file',
						kinds: [
							{
								kind: 'row',
								label: 'One row',
								stableIdentifier: false,
							},
						],
					},
					{ id: 'redmine', label: 'Redmine', kinds: [] },
				],
			},
		})
	}
	if (url.endsWith('/objects/integriq/column_mapping')) {
		return Promise.resolve({ data: { results: [STORED] } })
	}
	return Promise.resolve({ data: { results: [CASE_SCHEMA] } })
}

/**
 * Mount the editor dialog on the stored mapping, as the index's Edit opens it.
 *
 * @param {Function} confirm the slot's save binding
 * @return {Promise<object>} the wrapper
 */
async function mountEditor(confirm) {
	const wrapper = mount(ColumnMappingEditorModal, {
		props: { show: true, item: STORED, confirm, close: vi.fn() },
	})
	await flushPromises()
	return wrapper
}

describe('the column mapping draft', () => {
	it('writes the stored object the register schema accepts, one version up', () => {
		expect(storedPayload(draftFromStored(STORED))).toEqual(FIXTURE)
	})

	it('starts a new mapping at version 1 and leaves blank values out', () => {
		const draft = draftFromPreset({
			id: 'parnassys-leerlingen',
			mapping: { name: 'Leerlingen', columns: { leerlingnummer: 'number' } },
		})
		expect(storedPayload(draft)).toEqual({
			name: 'Leerlingen',
			columns: { leerlingnummer: 'number' },
			version: 1,
		})
	})

	it('skips a row with no column or no field, and keeps the first row for a column', () => {
		expect(
			columnsFrom([
				{ column: 'naam', target: 'name' },
				{ column: '', target: 'city' },
				{ column: 'plaats', target: '' },
				{ column: 'naam', target: 'other' },
			]),
		).toEqual({ naam: 'name' })
	})

	it('sends the schema fields and required fields with the check', () => {
		const body = validateRequest(draftFromStored(STORED), CASE_SCHEMA)
		expect(body.schemaFields).toEqual(['reference', 'requesterName', 'city'])
		expect(body.requiredFields).toEqual(['reference'])
		expect(body.mapping.columns).toEqual(STORED.columns)
	})

	it('reads a delivered file through the draft mapping in a test run', () => {
		expect(
			previewRequest('file', draftFromStored(STORED), {
				path: 'Migratie/zaken.csv',
			}),
		).toEqual({
			source: 'file',
			config: {
				path: 'Migratie/zaken.csv',
				mapping: {
					name: STORED.name,
					kind: 'case',
					columns: STORED.columns,
					identifierColumn: 'zaaknummer',
					version: 2,
				},
			},
		})
		expect(previewRequest('redmine', null, { source: 'redmine-prod' })).toEqual({
			source: 'redmine',
			config: { source: 'redmine-prod' },
		})
	})
})

describe('the column mapping editor on the Migrations index', () => {
	beforeEach(() => {
		get.mockReset()
		post.mockReset()
		put.mockReset()
		get.mockImplementation(answerGet)
	})

	it('opens a saved mapping with every column filled, for a second delivery', async () => {
		const wrapper = await mountEditor(vi.fn())

		// Picking the saved mapping fills every column: nothing is mapped again.
		expect(wrapper.findAll('[data-testid="migration-column-row"]')).toHaveLength(
			3,
		)
		expect(wrapper.vm.selectedSchema?.id).toBe('case')
	})

	it('refuses a save the check refuses, naming the field, and stores nothing', async () => {
		post.mockRejectedValueOnce({
			response: {
				status: 400,
				data: {
					valid: false,
					errors: [
						"Column 'plaats' maps onto 'town', which the schema does not have.",
					],
				},
			},
		})
		const confirm = vi.fn()
		const wrapper = await mountEditor(confirm)
		wrapper.vm.draft.rows[2].target = 'town'

		await wrapper.find('[data-testid="migration-mapping-save"]').trigger('click')
		await flushPromises()

		expect(post).toHaveBeenCalledTimes(1)
		expect(post.mock.calls[0][0]).toBe(
			'/apps/integriq/api/migration-sources/column-mapping/validate',
		)
		expect(post.mock.calls[0][1].schemaFields).toEqual([
			'reference',
			'requesterName',
			'city',
		])
		expect(confirm).not.toHaveBeenCalled()
		expect(
			wrapper.find('[data-testid="migration-mapping-refused"]').text(),
		).toContain("'town'")
	})

	it('stores a checked mapping as the next version of the saved one', async () => {
		post.mockResolvedValueOnce({ data: { valid: true } })
		const confirm = vi.fn().mockResolvedValue(undefined)
		const wrapper = await mountEditor(confirm)

		await wrapper.find('[data-testid="migration-mapping-save"]').trigger('click')
		await flushPromises()

		expect(confirm).toHaveBeenCalledWith({ ...FIXTURE, id: 'cm-1' })
	})
})

describe('the column mapping editor, typed in by hand', () => {
	beforeEach(() => {
		get.mockReset()
		post.mockReset()
		put.mockReset()
		get.mockImplementation(answerGet)
	})

	/**
	 * Emit a value from the stub with this label.
	 *
	 * @param {object} wrapper The editor.
	 * @param {string} name NcTextField or NcSelect.
	 * @param {string} label The label or input label.
	 * @param {unknown} value The value.
	 * @param {number} nth Which of several with that label.
	 */
	async function enter(wrapper, name, label, value, nth = 0) {
		wrapper
			.findAllComponents({ name })
			.filter((c) => (c.props('label') || c.props('inputLabel')) === label)
			[nth].vm.$emit('update:modelValue', value)
		await flushPromises()
	}

	it('keeps every value typed in the form', async () => {
		const wrapper = await mountEditor(vi.fn())

		await enter(wrapper, 'NcTextField', 'Name', 'Tweede levering')
		await enter(wrapper, 'NcTextField', 'Record kind', 'zaak')
		await enter(wrapper, 'NcTextField', 'Identifier column', 'nummer')
		await enter(wrapper, 'NcTextField', 'Column in the file', 'woonplaats', 2)
		await enter(wrapper, 'NcTextField', 'Field it fills', 'town', 2)

		expect(wrapper.vm.draft).toMatchObject({
			name: 'Tweede levering',
			kind: 'zaak',
			identifierColumn: 'nummer',
		})
		expect(wrapper.vm.draft.rows[2]).toEqual({
			column: 'woonplaats',
			target: 'town',
		})
	})

	it('starts a new mapping from a preset, keeping the picked target schema', async () => {
		const preset = {
			id: 'redmine-issues',
			sourceSystem: 'Redmine',
			mapping: { name: 'Redmine issues', columns: { subject: 'title' } },
		}
		get.mockImplementation((url) =>
			url.endsWith('/column-mapping/presets')
				? Promise.resolve({ data: { results: [preset, { id: 'bare' }] } })
				: answerGet(url),
		)
		const wrapper = mount(ColumnMappingEditorModal, {
			props: { show: true, confirm: vi.fn(), close: vi.fn() },
		})
		await flushPromises()
		expect(wrapper.vm.presetOptions.map((option) => option.label)).toEqual([
			'Redmine',
			'bare',
		])
		wrapper.vm.draft.targetSchema = 'case'

		await enter(wrapper, 'NcSelect', 'Start from a preset', null)
		expect(wrapper.vm.draft.name).toBe('')

		await enter(
			wrapper,
			'NcSelect',
			'Start from a preset',
			wrapper.vm.presetOptions[0],
		)
		expect(wrapper.vm.draft).toMatchObject({
			name: 'Redmine issues',
			id: null,
			version: 0,
			targetSchema: 'case',
		})
		expect(wrapper.vm.draft.rows[0]).toEqual({
			column: 'subject',
			target: 'title',
		})
	})

	it('offers no preset when editing a saved mapping', async () => {
		get.mockImplementation((url) =>
			url.endsWith('/column-mapping/presets')
				? Promise.resolve({ data: { results: [{ id: 'bare' }] } })
				: answerGet(url),
		)
		const wrapper = await mountEditor(vi.fn())
		expect(wrapper.find('[data-testid="migration-preset"]').exists()).toBe(false)
	})

	it('adds and removes rows, and never leaves the table without one', async () => {
		const wrapper = await mountEditor(vi.fn())
		const rows = () => wrapper.findAll('[data-testid="migration-column-row"]')
		const removeButtons = () =>
			rows().map((row) => row.findComponent({ name: 'NcButton' }))

		await wrapper
			.findAllComponents({ name: 'NcButton' })
			.find((b) => b.props('variant') === 'secondary')
			.trigger('click')
		expect(rows()).toHaveLength(4)

		for (let i = 0; i < 4; i++) {
			await removeButtons()[0].trigger('click')
		}
		expect(rows()).toHaveLength(1)
		expect(wrapper.vm.draft.rows).toEqual([{ column: '', target: '' }])
	})

	it('closes on Cancel, but not while saving', async () => {
		const close = vi.fn()
		const wrapper = mount(ColumnMappingEditorModal, {
			props: { show: true, item: STORED, confirm: vi.fn(), close },
		})
		await flushPromises()
		const cancel = wrapper
			.findAllComponents({ name: 'NcButton' })
			.find((b) => b.text() === 'Cancel')

		wrapper.vm.saving = true
		await cancel.trigger('click')
		expect(close).not.toHaveBeenCalled()
		wrapper.vm.saving = false
		await cancel.trigger('click')
		expect(close).toHaveBeenCalledTimes(1)
	})

	it('opens a new mapping empty, and with no presets or schemas when they cannot be read', async () => {
		get.mockRejectedValue(new Error('down'))
		const wrapper = mount(ColumnMappingEditorModal, {
			props: { show: true, confirm: vi.fn(), close: vi.fn() },
		})
		await flushPromises()

		expect(wrapper.vm.dialogTitle).toBe('New column mapping')
		expect(wrapper.vm.presets).toEqual([])
		expect(wrapper.vm.schemas).toEqual([])
		expect(wrapper.vm.loadingSchemas).toBe(false)
	})
})

describe('the migration test run panel', () => {
	beforeEach(() => {
		get.mockReset()
		post.mockReset()
		get.mockImplementation(answerGet)
	})

	it('offers the migration sources and runs the read-only test through a saved mapping', async () => {
		post.mockResolvedValueOnce({
			data: {
				source: 'file',
				complete: false,
				wrote: false,
				kinds: [
					{ kind: 'row', label: 'One row', count: 2, complete: false },
				],
			},
		})
		const wrapper = mount(MigrationTestRunPanel)
		await flushPromises()
		expect(wrapper.vm.sourceOptions.map((option) => option.id)).toEqual([
			'file',
			'redmine',
		])
		wrapper.vm.selectedSource = wrapper.vm.sourceOptions[0]
		wrapper.vm.selectedStored = wrapper.vm.storedOptions[0]
		wrapper.vm.filePath = 'Migratie/zaken.csv'
		await flushPromises()

		await wrapper.find('[data-testid="migration-preview"]').trigger('click')
		await flushPromises()

		expect(post.mock.calls[0][0]).toBe(
			'/apps/integriq/api/migration-sources/preview',
		)
		expect(post.mock.calls[0][1].config.path).toBe('Migratie/zaken.csv')
		expect(post.mock.calls[0][1].config.mapping.columns).toEqual(STORED.columns)
		const result = wrapper
			.find('[data-testid="migration-preview-result"]')
			.text()
		expect(result).toContain('2')
		expect(result).toContain('incomplete')
	})

	it('runs a non-file source through the source typed in the form, and says why a run failed', async () => {
		post.mockRejectedValueOnce({
			response: { data: { error: 'No Redmine key.' } },
		})
		const wrapper = mount(MigrationTestRunPanel)
		await flushPromises()
		const pick = (name, label, value) =>
			wrapper
				.findAllComponents({ name })
				.find((c) => (c.props('label') || c.props('inputLabel')) === label)
				.vm.$emit('update:modelValue', value)

		pick('NcSelect', 'Migrate from', wrapper.vm.sourceOptions[1])
		await flushPromises()
		expect(wrapper.find('[data-testid="migration-file-path"]').exists()).toBe(
			false,
		)
		pick(
			'NcTextField',
			'Source to read (leave empty for the default)',
			'redmine-prod',
		)
		await flushPromises()
		await wrapper.find('[data-testid="migration-preview"]').trigger('click')
		await flushPromises()

		expect(post.mock.calls[0][1]).toMatchObject({
			source: 'redmine',
			config: { source: 'redmine-prod' },
		})
		expect(wrapper.text()).toContain('No Redmine key.')
		expect(wrapper.vm.previewing).toBe(false)

		post.mockRejectedValueOnce(new Error('down'))
		await wrapper.vm.runPreview()
		expect(wrapper.vm.previewError).toBe('The test run failed.')
	})

	it('picks the file and the saved mapping through the form', async () => {
		const wrapper = mount(MigrationTestRunPanel)
		await flushPromises()
		const pick = (name, label, value) =>
			wrapper
				.findAllComponents({ name })
				.find((c) => (c.props('label') || c.props('inputLabel')) === label)
				.vm.$emit('update:modelValue', value)

		pick('NcSelect', 'Migrate from', wrapper.vm.sourceOptions[0])
		await flushPromises()
		pick('NcSelect', 'Saved mapping', wrapper.vm.storedOptions[0])
		pick('NcTextField', 'Path of the delivered file in your Files', 'a.csv')
		await flushPromises()

		expect(wrapper.vm.selectedStored).toEqual(wrapper.vm.storedOptions[0])
		expect(wrapper.vm.filePath).toBe('a.csv')
	})

	it('offers no sources or saved mappings when they cannot be read', async () => {
		get.mockRejectedValue(new Error('down'))
		const wrapper = mount(MigrationTestRunPanel)
		await flushPromises()

		expect(wrapper.vm.sourceOptions).toEqual([])
		expect(wrapper.vm.storedOptions).toEqual([])
	})
})
