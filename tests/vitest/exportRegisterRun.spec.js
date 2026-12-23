// @vitest-environment jsdom
/*!
 * SPDX-FileCopyrightText: 2026 Conduction / Integriq Contributors
 * SPDX-License-Identifier: EUPL-1.2
 *
 * The Export configuration dialog can also export what writes into one
 * register (#2174 row plt-export): choosing that scope lists OpenRegister's
 * registers, and Export downloads GET /api/registers/{id}/export.
 *
 * @spec openspec/specs/configuration-export-import/spec.md#scenario-exporting-what-writes-into-one-register-from-the-ui
 */

import { beforeEach, describe, expect, it, vi } from 'vitest'

const calls = []
const server = { registers: null, export: null }

vi.mock('@nextcloud/axios', () => ({
	default: {
		get: (url, config) => {
			calls.push(['get', url, config?.params || null])
			const answer = url.includes('/api/registers/')
				? server.export
				: server.registers
			return answer instanceof Error
				? Promise.reject(answer)
				: Promise.resolve({ data: answer })
		},
		post: (url) => {
			calls.push(['post', url])
			return Promise.resolve({ data: {} })
		},
	},
}))
vi.mock('@nextcloud/router', () => ({ generateUrl: (url) => url }))
vi.mock('@nextcloud/dialogs', () => ({
	showError: (text) => calls.push(['error', text]),
	showSuccess: (text) => calls.push(['success', text]),
}))
vi.mock('../../src/dialogs/downloadJson.js', () => ({
	downloadJson: (name, data) => calls.push(['download', name, data]),
}))
vi.mock('@conduction/nextcloud-vue', () => ({ CnDialog: {} }))
vi.mock('@nextcloud/vue', () => ({
	NcButton: {},
	NcCheckboxRadioSwitch: {},
	NcSelect: {},
	NcNoteCard: {},
}))

globalThis.t = (app, text) => text

const dialog = (await import('@/dialogs/ExportConfigurationDialog.vue')).default

/**
 * A plain context carrying the dialog's data, computed and methods.
 *
 * @return {object} The context.
 */
function context() {
	const ctx = { ...dialog.data() }
	for (const [name, fn] of Object.entries(dialog.methods)) {
		ctx[name] = fn.bind(ctx)
	}
	Object.defineProperty(ctx, 'chosen', {
		get: () => dialog.computed.chosen.call(ctx),
	})
	ctx.close = () => calls.push(['close'])
	return ctx
}

beforeEach(() => {
	calls.length = 0
	server.registers = {
		results: [
			{ id: 3, uuid: 'u-3', slug: 'zaken', title: 'Zaken' },
			{ id: 4, uuid: 'u-4', title: 'Zonder slug' },
		],
	}
	server.export = {
		components: { endpoints: [], synchronizations: [{ slug: 'zaak-sync' }] },
	}
})

describe('export what writes into one register', () => {
	it('lists registers the first time the register scope is chosen', async () => {
		const ctx = context()
		expect(ctx.scope).toBe('configuration')
		ctx.onScope('register')
		await vi.waitFor(() => expect(ctx.loadingRegisters).toBe(false))
		expect(ctx.registerOptions).toEqual([
			{ id: 'zaken', label: 'Zaken' },
			{ id: 'u-4', label: 'Zonder slug' },
		])
		ctx.onScope('configuration')
		ctx.onScope('register')
		expect(calls.filter((c) => c[0] === 'get')).toHaveLength(1)
	})

	it('downloads the register export and closes', async () => {
		const ctx = context()
		ctx.scope = 'register'
		expect(ctx.chosen).toBe(null)
		await ctx.runExport()
		expect(calls).toEqual([])
		ctx.onSelectRegister({ id: 'zaken', label: 'Zaken' })
		expect(ctx.chosen).toEqual({ id: 'zaken', label: 'Zaken' })
		await ctx.runExport()
		expect(calls).toEqual([
			['get', '/apps/integriq/api/registers/zaken/export', null],
			['download', 'register-zaken.json', server.export],
			['success', 'Register exported'],
			['close'],
		])
		expect(ctx.exporting).toBe(false)
	})

	it('keeps the dialog open with the reason when the export is refused', async () => {
		const ctx = context()
		ctx.scope = 'register'
		ctx.selectedRegister = { id: 'zaken', label: 'Zaken' }
		const refused = new Error('Request failed')
		refused.response = { data: { error: 'not allowed' } }
		server.export = refused
		await ctx.runExport()
		expect(ctx.errorMessage).toBe('Export failed: not allowed')
		expect(calls.map((c) => c[0])).toEqual(['get'])
	})

	it('still exports a configuration group in the default scope', async () => {
		const ctx = context()
		ctx.selected = { id: 'cfg-1', label: 'Zaken' }
		expect(ctx.chosen).toEqual({ id: 'cfg-1', label: 'Zaken' })
		await ctx.runExport()
		expect(calls[0]).toEqual([
			'post',
			'/apps/integriq/api/configurations/cfg-1/export',
		])
	})
})
