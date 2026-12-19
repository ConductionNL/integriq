// @vitest-environment jsdom
/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * The accounting-source part of the source page (board integriq/IqAccountingSource):
 * on a source whose auth is `eboekhouden-session` the page shows the pull state
 * AccountingSourcePullLog keeps on the source (cursor, last pull, credential
 * reference) and the latest pulls, read from the source itself. Any other
 * source does not show them.
 *
 * Spec coverage: openspec/changes/accounting-source-eboekhouden/tasks.md (task 3.3)
 */

import { objectRowsOf } from '@conduction/nextcloud-vue/src/utils/objectRows.js'
import { evaluateVisibleWhenLocal } from '@conduction/nextcloud-vue/src/utils/visibleWhen.js'
import { readFileSync } from 'node:fs'
import { join } from 'node:path'
import { describe, expect, it } from 'vitest'

const root = join(__dirname, '..', '..')
const read = (relative) => JSON.parse(readFileSync(join(root, relative), 'utf8'))

const manifest = read('src/manifest.json')
const page = manifest.pages.find((p) => p.id === 'SourceDetail')
const widget = (id) => page.config.widgets.find((w) => w.id === id)
const nl = read('l10n/nl.json').translations
const en = read('l10n/en.json').translations

// A source as AccountingSourcePullLog::withPull leaves it after two pulls.
const pulled = {
	id: 'src-1',
	auth: 'eboekhouden-session',
	configuration: {
		authentication: { credentialId: 'cred-7' },
		pullState: {
			cursor: 120,
			lastPullAt: '2026-12-19T18:00:00+00:00',
			history: [
				{
					at: '2026-12-19T18:00:00+00:00',
					app: 'shillinq',
					cursor: 100,
					nextCursor: 120,
					mutations: 20,
					findings: 1,
					outcome: 'ok',
				},
				{
					at: '2026-12-19T17:00:00+00:00',
					app: 'shillinq',
					cursor: 100,
					outcome: 'refused',
					code: 'source-disabled',
				},
			],
		},
	},
}

describe('accounting source on the source page', () => {
	const ids = ['src-accounting-pull', 'src-accounting-pulls']

	it('places both widgets on the grid', () => {
		const placed = page.config.layout.map((cell) => cell.widgetId)
		for (const id of ids) {
			expect(widget(id)).toBeDefined()
			expect(placed).toContain(id)
		}
	})

	it('shows them only on an e-Boekhouden source', () => {
		for (const id of ids) {
			const rule = widget(id).visibleWhen
			expect(evaluateVisibleWhenLocal(rule, pulled)).toBe(true)
			expect(evaluateVisibleWhenLocal(rule, { auth: 'none' })).toBe(false)
			expect(evaluateVisibleWhenLocal(rule, {})).toBe(false)
		}
	})

	it('reads the pull state AccountingSourcePullLog writes, never a token', () => {
		const content = widget('src-accounting-pull').content
		expect(content.editable).toBe(false)
		expect(content.include).toEqual([
			'configuration.pullState.cursor',
			'configuration.pullState.lastPullAt',
			'configuration.authentication.credentialId',
		])
		expect(JSON.stringify(widget('src-accounting-pull'))).not.toMatch(
			/apiToken|"token"/,
		)
	})

	it('lists the latest pulls from the source itself, newest first', () => {
		const content = widget('src-accounting-pulls').content
		const rows = objectRowsOf(pulled, content.objectRows)
		expect(rows.map((row) => row.outcome)).toEqual(['ok', 'refused'])
		expect(
			objectRowsOf({ auth: 'eboekhouden-session' }, content.objectRows),
		).toEqual([])
		const tokens = content.columns.map((col) => col.value.match(/^\{(\w+)/)[1])
		expect(tokens).toEqual([
			'at',
			'app',
			'outcome',
			'code',
			'cursor',
			'mutations',
			'findings',
		])
	})

	it('links to shillinq for a re-pull instead of acting here', () => {
		expect(widget('src-accounting-pulls').content.footerLink.href).toBe(
			'/index.php/apps/shillinq/import/accounting-source-reconciliation',
		)
	})

	it('has every string it shows in English and Dutch', () => {
		const strings = [
			widget('src-accounting-pull').title,
			widget('src-accounting-pulls').title,
		]
		for (const override of Object.values(
			widget('src-accounting-pull').content.overrides,
		)) {
			strings.push(override.label, override.emptyValue)
		}
		const list = widget('src-accounting-pulls').content
		strings.push(
			list.emptyText,
			list.footerLink.label,
			...list.columns.map((col) => col.label),
		)
		for (const text of strings) {
			expect(en[text], text).toBe(text)
			expect(nl[text], text).toBeTruthy()
			expect(nl[text], text).not.toBe(text === 'App' ? '' : text)
		}
	})
})
