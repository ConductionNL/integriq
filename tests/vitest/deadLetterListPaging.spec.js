// @vitest-environment jsdom
import { describe, expect, it, vi } from 'vitest'
vi.mock('@nextcloud/dialogs', () => ({ showError: vi.fn() }))
vi.mock('@nextcloud/axios', () => ({ default: { get: vi.fn() } }))
vi.mock('@nextcloud/router', () => ({ generateUrl: (path) => path }))

import deadLetterList from '../../src/mixins/deadLetterList.js'

describe('deadLetterList paging', () => {
	const { hasNext, hasPrevious } = deadLetterList.computed

	it('offers the next page while rows remain beyond this page', () => {
		expect(hasNext.call({ offset: 0, rows: new Array(50), total: 63210 })).toBe(true)
		expect(hasNext.call({ offset: 63200, rows: new Array(10), total: 63210 })).toBe(false)
	})

	it('offers the previous page only past the first', () => {
		expect(hasPrevious.call({ offset: 0 })).toBe(false)
		expect(hasPrevious.call({ offset: 50 })).toBe(true)
	})

	it('starts at the first page with a page size of 50', () => {
		const data = deadLetterList.data()
		expect(data.offset).toBe(0)
		expect(data.pageSize).toBe(50)
	})
})
