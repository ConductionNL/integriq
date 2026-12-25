/*!
 * SPDX-FileCopyrightText: 2026 Conduction / Integriq Contributors
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Tests for the source loading of the sourceConfigurationDraft mixin
 * (fetchSources): which sources the picker offers and how each is labelled.
 */

import { describe, expect, it, vi } from 'vitest'

const http = { calls: [], answer: null }

vi.mock('@nextcloud/axios', () => ({
	default: {
		get: (url, config) => {
			http.calls.push([url, config])
			return http.answer()
		},
	},
}))

vi.mock('@nextcloud/router', () => ({
	generateUrl: (url) => url,
}))

import mixin from '../../src/mixins/sourceConfigurationDraft.js'

/**
 * A component context that accepts sources named in `accepted`.
 *
 * @param {string[]} accepted the source names the component offers
 * @return {object} the context
 */
function context(accepted) {
	return {
		sourceOptions: ['stale'],
		sourcesLoading: false,
		acceptsSource: (item) => accepted.includes(item.name),
	}
}

describe('sourceConfigurationDraft fetchSources', () => {
	it('lists the accepted sources with their id and label, fetching up to 500', async () => {
		http.calls = []
		http.answer = () =>
			Promise.resolve({
				data: {
					results: [
						{ name: 'Zaaksysteem', '@self': { id: 'a1' }, id: 'x' },
						{ name: 'Telefonie', id: 'b2' },
						{ name: 'Other', id: 'c3' },
						{ title: 'Titled', uuid: 'd4' },
					],
				},
			})
		const ctx = context(['Zaaksysteem', 'Telefonie', undefined])

		await mixin.methods.fetchSources.call(ctx)

		expect(http.calls).toEqual([
			[
				'/apps/openregister/api/objects/integriq/source',
				{ params: { _limit: 500 } },
			],
		])
		expect(ctx.sourceOptions).toEqual([
			{ id: 'a1', label: 'Zaaksysteem' },
			{ id: 'b2', label: 'Telefonie' },
			{ id: 'd4', label: 'Titled' },
		])
		expect(ctx.sourcesLoading).toBe(false)
	})

	it('answers an empty list for a response without results or a failed fetch', async () => {
		http.answer = () => Promise.resolve({ data: {} })
		const empty = context([])
		await mixin.methods.fetchSources.call(empty)
		expect(empty.sourceOptions).toEqual([])

		http.answer = () => Promise.reject(new Error('down'))
		const failed = context([])
		await mixin.methods.fetchSources.call(failed)
		expect(failed.sourceOptions).toEqual([])
		expect(failed.sourcesLoading).toBe(false)
	})
})
