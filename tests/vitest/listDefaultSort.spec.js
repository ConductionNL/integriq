import { describe, expect, it } from 'vitest'
import manifest from '../../src/manifest.json'

const page = (id) => manifest.pages.find((candidate) => candidate.id === id)

describe('list pages declare their default sort as CnIndexPage reads it', () => {
	it.each(['SynchronizationRuns', 'AppConnections'])('%s sorts by an array of field and order', (id) => {
		const sort = page(id).config.defaultSort
		expect(Array.isArray(sort)).toBe(true)
		expect(sort[0]).toEqual(expect.objectContaining({ field: expect.any(String) }))
		expect(['asc', 'desc']).toContain(sort[0].order)
	})

	it('sorts the sync runs newest first', () => {
		expect(page('SynchronizationRuns').config.defaultSort[0]).toEqual({ field: 'startedAt', order: 'desc' })
	})

	it('names the synchronization on each sync run row', () => {
		const keys = page('SynchronizationRuns').config.columns.map((column) => column.key)
		expect(keys).toContain('synchronizationId')
	})
})
