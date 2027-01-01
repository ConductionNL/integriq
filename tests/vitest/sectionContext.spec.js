import { describe, expect, it } from 'vitest'
import { sectionContextValue } from '../../src/utils/sectionContext.js'

describe('sectionContextValue', () => {
	it('unwraps the ref a section injects', () => {
		expect(sectionContextValue({ value: { objectId: 'a' } })).toEqual({ objectId: 'a' })
	})

	it('takes a plain object as it is', () => {
		expect(sectionContextValue({ objectId: 'b' })).toEqual({ objectId: 'b' })
	})

	it('answers an empty object when nothing is injected', () => {
		expect(sectionContextValue(null)).toEqual({})
		expect(sectionContextValue({ value: null })).toEqual({})
	})
})
