/*!
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * The source page's Devices and Sessions lists: what a connected workspace
 * manager reports, each row naming the Nextcloud user it maps to or saying
 * that no user matched.
 *
 * Spec coverage: openspec/specs/endpoint-workspace-connectors/spec.md#scenario-a-citrix-session-without-a-matching-user-says-so
 */

import { readFileSync } from 'node:fs'
import { join } from 'node:path'
import { describe, expect, it } from 'vitest'

const root = join(__dirname, '..', '..')
const read = (relative) => JSON.parse(readFileSync(join(root, relative), 'utf8'))

/**
 * Every widget definition anywhere in the manifest that has the given id.
 *
 * @param {object} node The manifest or a part of it.
 * @param {string} id The widget id.
 * @param {Array<object>} found Collects the matches.
 * @return {Array<object>} The widgets.
 */
function widgetsWithId(node, id, found = []) {
	if (Array.isArray(node)) {
		node.forEach((child) => widgetsWithId(child, id, found))
	} else if (node !== null && typeof node === 'object') {
		if (node.id === id && node.content !== undefined) {
			found.push(node)
		}
		Object.values(node).forEach((child) => widgetsWithId(child, id, found))
	}
	return found
}

const manifest = read('src/manifest.json')
const nl = read('l10n/nl.json').translations

describe('workspace entries on the source page', () => {
	it.each([
		['src-workspace-devices', ['intune', 'jamf-pro']],
		['src-workspace-sessions', ['azure-virtual-desktop', 'citrix-daas']],
	])('%s reads the workspace entries and shows only for its adapters', (id, adapters) => {
		const widgets = widgetsWithId(manifest, id)

		expect(widgets).toHaveLength(1)
		expect(widgets[0].visibleWhen).toEqual({
			field: 'configuration.workspaceAdapter',
			op: 'in',
			value: adapters,
		})
		expect(widgets[0].content.endpointSource).toEqual({
			url: '/apps/integriq/api/sources/@objectId/workspace-entries',
			responsePath: 'entries',
		})
	})

	it.each(['src-workspace-devices', 'src-workspace-sessions'])(
		'%s names the mapped user, and says so when no user matched',
		(id) => {
			const { pill } = widgetsWithId(manifest, id)[0].content

			expect(pill.label).toBe('{user.displayName}')
			expect(pill.cases).toEqual([
				{
					when: { field: 'userFound', op: 'eq', value: false },
					label: 'No user found',
					variant: 'warning',
				},
			])
		},
	)

	it('translates the no-user label for Dutch readers', () => {
		expect(nl['No user found']).toBe('Geen gebruiker gevonden')
	})
})
