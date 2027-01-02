/*!
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * The Dead letters page is manifest config: an index with one tab per queue,
 * each reading its own admin-only endpoint, with Replay and Discard as row
 * actions on the queue's own verb routes. It is no longer a custom page.
 *
 * @spec openspec/specs/dead-letter-replay/spec.md
 */

import { buildManifest } from '@conduction/nextcloud-vue/src/utils/buildManifest.js'
import { readFileSync } from 'node:fs'
import { join } from 'node:path'
import { describe, expect, it } from 'vitest'

const root = join(__dirname, '..', '..')

const read = (relative) => JSON.parse(readFileSync(join(root, relative), 'utf8'))

const merged = buildManifest(read('src/manifest.json'), [], read('src/menu-layout.json'))

const page = merged.pages.find((entry) => entry.id === 'DeadLetters')
const routes = readFileSync(join(root, 'appinfo', 'routes.php'), 'utf8')
const tab = (id) => page.config.quickFilters.find((entry) => entry.id === id)
const action = (id) => page.config.actions.find((entry) => entry.id === id)

describe('dead letters manifest page', () => {
	it('is an index page on /dead-letters and no longer a custom page', () => {
		expect(page.route).toBe('/dead-letters')
		expect(page.type).toBe('index')
		expect(page.component).toBeUndefined()
	})

	it('has one tab per queue, each reading its own admin-only endpoint', () => {
		expect(page.config.quickFilters.map((entry) => entry.id)).toEqual(['events', 'sync'])
		expect(tab('events').default).toBe(true)
		expect(tab('events').entitySource).toBe('endpoint')
		expect(tab('events').sourceConfig.url).toBe('/apps/integriq/api/events/dead-letter')
		expect(tab('sync').entitySource).toBe('endpoint')
		expect(tab('sync').sourceConfig.url).toBe('/apps/integriq/api/sync-dead-letter')
		for (const entry of page.config.quickFilters) {
			expect(entry.sourceConfig.rowsPath).toBe('results')
			expect(entry.sourceConfig.refusedText).toBeTruthy()
			expect(entry.columns.length).toBeGreaterThan(0)
		}
	})

	it('keeps Replay and Discard on each queue, as confirmed POSTs to the queue verb routes', () => {
		const expected = {
			'replay-event': '/api/events/dead-letter/{id}/replay',
			'discard-event': '/api/events/dead-letter/{id}/discard',
			'replay-sync': '/api/sync-dead-letter/{id}/replay',
			'discard-sync': '/api/sync-dead-letter/{id}/discard',
		}
		for (const [id, route] of Object.entries(expected)) {
			const entry = action(id)
			expect(entry.type).toBe('api-call')
			expect(entry.method).toBe('POST')
			expect(entry.confirm).toBe(true)
			expect(entry.url).toBe('/apps/integriq' + route.replace('{id}', '@objectId'))
			expect(routes).toContain(`'url' => '${route}', 'verb' => 'POST'`)
		}
	})

	it('shows each queue its own actions only', () => {
		expect(action('replay-event').visibleWhen.field).toBe('subscription')
		expect(action('discard-event').visibleWhen.field).toBe('subscription')
		expect(action('replay-sync').visibleWhen.field).toBe('synchronization')
		expect(action('discard-sync').visibleWhen.field).toBe('synchronization')
	})
})
