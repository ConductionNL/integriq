/*!
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * The Sync runs list names each run's synchronization instead of showing its
 * uuid: the column is a lookup of the synchronization schema's name.
 *
 * @spec openspec/changes/sync-runs-synchronization-name/specs/synchronization-runs-list/spec.md
 */

import { describe, expect, it } from 'vitest'
import manifest from '../../src/manifest.json'

const page = manifest.pages.find(
	(candidate) => candidate.id === 'SynchronizationRuns',
)
const column = page.config.columns.find(
	(candidate) => candidate.key === 'synchronizationId',
)

describe('the Sync runs list synchronization column', () => {
	it('looks the synchronization up by id and shows its name', () => {
		expect(column.widget).toBe('fkResolve')
		expect(column.widgetProps).toEqual({
			register: 'integriq',
			schema: 'synchronization',
			labelField: 'name',
		})
	})

	it('looks up the same schema the list page of synchronizations reads', () => {
		const synchronizations = manifest.pages.filter(
			(candidate) =>
				candidate.config && candidate.config.schema === 'synchronization',
		)
		expect(synchronizations.length).toBeGreaterThan(0)
		expect(
			synchronizations.every(
				(entry) => entry.config.register === column.widgetProps.register,
			),
		).toBe(true)
	})

	it('keeps the column sortable and in first place', () => {
		expect(column.sortable).toBe(true)
		expect(page.config.columns[0].key).toBe('synchronizationId')
	})
})
