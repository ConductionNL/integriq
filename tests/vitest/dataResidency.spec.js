// @vitest-environment jsdom

/*!
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Data residency on the screen (connections-declare-data-residency, tasks 2
 * to 4). The residency dialog stores a country with its evidence through the
 * admin route and says what the source carries now; the outbound destinations
 * page lists the endpoint's rows with their zone, gives the verdict, says
 * which calls it does not cover, and keeps EU only mode off when the backend
 * refuses, naming the destinations that block it. The country list mirrors
 * the PHP list the backend validates against.
 *
 * @spec openspec/specs/data-residency/spec.md#requirement-one-page-lists-every-outbound-destination-with-its-location-req-res-002
 */

import { enableAutoUnmount, flushPromises, mount } from '@vue/test-utils'
import { readFileSync } from 'node:fs'
import { resolve } from 'node:path'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import SourceResidencyDialog from '@/dialogs/SourceResidencyDialog.vue'
import { setDestinationResidencyHandler } from '@/handlers/actionHandlers.js'
import {
	EVENT_OPEN_SOURCE_RESIDENCY,
	modalBus,
} from '@/handlers/modalBus.js'
import {
	COUNTRY_CODES,
	countryOptions,
} from '@/views/EgressDestinations/residency.js'

const { get, put } = vi.hoisted(() => ({ get: vi.fn(), put: vi.fn() }))
vi.mock('@nextcloud/axios', () => ({ default: { get, put } }))
vi.mock('@nextcloud/router', () => ({ generateUrl: (url) => url }))
vi.mock('@nextcloud/dialogs', () => ({
	showError: vi.fn(),
	showSuccess: vi.fn(),
	showWarning: vi.fn(),
	showInfo: vi.fn(),
}))

vi.mock('@nextcloud/vue', async () => {
	const { defineComponent, h } = await import('vue')
	const stub = (name, props = []) =>
		defineComponent({
			name,
			props,
			emits: ['click', 'update:modelValue', 'update:open'],
			render() {
				return h(
					'div',
					{
						class: name,
						onClick: () => this.$emit('click'),
					},
					[this.$slots.default?.(), this.$slots.actions?.()],
				)
			},
		})
	return {
		NcButton: stub('NcButton', ['variant', 'disabled']),
		NcCheckboxRadioSwitch: stub('NcCheckboxRadioSwitch', [
			'modelValue',
			'type',
			'disabled',
		]),
		CnDialog: stub('CnDialog', ['open', 'name', 'size']),
		NcNoteCard: stub('NcNoteCard', ['type']),
		NcSelect: stub('NcSelect', [
			'modelValue',
			'options',
			'inputLabel',
			'clearable',
		]),
		NcTextField: stub('NcTextField', ['modelValue', 'label', 'helperText']),
	}
})

vi.mock('@conduction/nextcloud-vue', async () => {
	const { defineComponent, h } = await import('vue')
	return {
		CnDialog: (await import('@nextcloud/vue')).CnDialog,
		CnDataTable: defineComponent({
			name: 'CnDataTable',
			props: ['columns', 'rows', 'loading', 'rowKey', 'emptyText'],
			render() {
				return h(
					'table',
					{},
					(this.rows || []).map((row) =>
						h('tr', { 'data-host': row.host }, [
							...this.columns.map((col) =>
								h(
									'td',
									{ 'data-col': col.key },
									this.$slots['column-' + col.key]?.({
										row,
										value: row[col.key],
									}) ?? String(row[col.key] ?? ''),
								),
							),
							h('td', {}, this.$slots['row-actions']?.({ row })),
						]),
					),
				)
			},
		}),
	}
})

enableAutoUnmount(afterEach)

const LIST = {
	destinations: [
		{
			host: 'zaken.example.nl',
			name: 'Zaken',
			sourceId: 'src-1',
			country: 'NL',
			basis: 'set-by-admin',
			evidence: 'DPA 2025',
			zone: 'eu',
		},
		{
			host: 'api.example.no',
			name: 'Kart',
			sourceId: 'src-2',
			country: 'NO',
			basis: 'declared-by-app',
			evidence: '',
			zone: 'eea',
		},
		{
			host: 'stray.example.com',
			name: '',
			sourceId: null,
			country: null,
			basis: '',
			evidence: '',
			zone: 'unknown',
		},
	],
	verdict: 'not-proven',
	counts: { eu: 1, eea: 1, outside: 0, unknown: 1 },
	euOnly: false,
}


describe('residency text', () => {
	it('offers exactly the codes the backend accepts', () => {
		const php = readFileSync(
			resolve(__dirname, '../../lib/Service/Residency/ResidencyZones.php'),
			'utf8',
		)
		const block = php.match(/ISO_3166_1 = \[([\s\S]*?)\];/)[1]
		expect(COUNTRY_CODES).toEqual(block.match(/[A-Z]{2}/g))
		const options = countryOptions('en')
		expect(options).toHaveLength(COUNTRY_CODES.length)
		expect(options.find((option) => option.id === 'NL').label).toBe(
			'Netherlands (NL)',
		)
	})
})

describe('SourceResidencyDialog', () => {
	beforeEach(() => {
		put.mockReset()
	})

	async function opened(source) {
		const wrapper = mount(SourceResidencyDialog, {
			props: { open: false, source },
		})
		await wrapper.setProps({ open: true })
		return wrapper
	}

	it('starts from the current residency and saves country and evidence', async () => {
		put.mockResolvedValue({
			data: { residency: { country: 'DE', basis: 'set-by-admin' } },
		})
		const wrapper = await opened({
			id: 'src-2',
			name: 'Kart',
			residency: { country: 'NO', basis: 'declared-by-app', evidence: 'Site' },
		})
		expect(wrapper.vm.country.id).toBe('NO')
		expect(wrapper.vm.evidence).toBe('Site')
		expect(
			wrapper.find('[data-testid="source-residency-current"]').text(),
		).toContain('declared by the app')

		wrapper.vm.country = wrapper.vm.options.find((option) => option.id === 'DE')
		wrapper.vm.evidence = '  DPA 2026  '
		await wrapper.vm.save()

		expect(put).toHaveBeenCalledWith(
			'/apps/integriq/api/sources/src-2/residency',
			{ country: 'DE', evidence: 'DPA 2026' },
		)
		expect(wrapper.emitted('saved')[0][0].residency).toEqual({
			country: 'DE',
			basis: 'set-by-admin',
		})
		expect(wrapper.emitted('close')).toHaveLength(1)
	})

	it('saves nothing without evidence', async () => {
		const wrapper = await opened({ id: 'src-1', name: 'Zaken' })
		wrapper.vm.country = wrapper.vm.options.find((option) => option.id === 'NL')
		expect(wrapper.vm.canSave).toBe(false)
		await wrapper.vm.save()
		expect(put).not.toHaveBeenCalled()
	})

	it('shows the refusal and stays open', async () => {
		put.mockRejectedValue({
			response: {
				status: 403,
				data: { error: 'Only an administrator can manage data residency.' },
			},
		})
		const wrapper = await opened({
			id: 'src-1',
			name: 'Zaken',
			residency: { country: 'NL', basis: 'set-by-admin', evidence: 'DPA' },
		})
		await wrapper.vm.save()
		await flushPromises()
		expect(wrapper.find('[data-testid="source-residency-error"]').text()).toBe(
			'Only an administrator can manage data residency.',
		)
		expect(wrapper.emitted('close')).toBeUndefined()
	})
})

describe('the outbound destinations page', () => {
	const manifest = JSON.parse(
		readFileSync(resolve(__dirname, '../../src/manifest.json'), 'utf8'),
	)
	const page = manifest.pages.find((entry) => entry.id === 'EgressDestinations')

	it('is a declared endpoint index, not a custom page', () => {
		expect(page.type).toBe('index')
		expect(page.component).toBeUndefined()
		expect(page.config.entitySource).toBe('endpoint')
		expect(page.config.sourceConfig).toMatchObject({
			url: '/apps/integriq/api/egress/destinations',
			rowsPath: 'destinations',
		})
	})

	it('shows the verdict and the count per zone above the rows', () => {
		expect(page.config.summary.map((entry) => entry.path)).toEqual([
			'verdict',
			'counts.eu',
			'counts.eea',
			'counts.outside',
			'counts.unknown',
		])
	})

	it('saves the EU only switch through the same endpoint as before', () => {
		expect(page.config.flagSwitch).toMatchObject({
			path: 'euOnly',
			url: '/apps/integriq/api/egress/eu-only',
		})
	})

	it('keeps the columns of the old table', () => {
		expect(page.config.columns.map((column) => column.key)).toEqual([
			'name',
			'host',
			'country',
			'zone',
			'basis',
			'evidence',
		])
	})

	it('offers Set residency only for a row that has a source', () => {
		const [action] = page.config.actions
		expect(action.handler).toBe('setDestinationResidencyHandler')
		expect(action.visibleWhen).toEqual({ field: 'sourceId', op: 'notEmpty' })
	})

	it('opens the residency dialog with the source behind the destination', () => {
		const opened = vi.fn()
		modalBus.on(EVENT_OPEN_SOURCE_RESIDENCY, opened)
		setDestinationResidencyHandler({ item: LIST.destinations[1] })
		modalBus.off(EVENT_OPEN_SOURCE_RESIDENCY, opened)
		expect(opened).toHaveBeenCalledWith({
			source: {
				id: 'src-2',
				name: 'Kart',
				residency: { country: 'NO', basis: 'declared-by-app', evidence: '' },
			},
		})
	})

	it('opens it without a residency for a source whose country is not known', () => {
		const opened = vi.fn()
		modalBus.on(EVENT_OPEN_SOURCE_RESIDENCY, opened)
		setDestinationResidencyHandler({
			item: { sourceId: 's9', name: 'New', country: '' },
		})
		modalBus.off(EVENT_OPEN_SOURCE_RESIDENCY, opened)
		expect(opened).toHaveBeenCalledWith({
			source: { id: 's9', name: 'New', residency: null },
		})
	})
})
