/*!
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * The product id a body section of the API product detail page works on: the
 * prop when set, else the section context's object id or the loaded object's.
 *
 * @spec openspec/specs/api-product-gateway/spec.md#requirement-api-products-management-ui-req-apg-002
 */

import { describe, expect, it } from 'vitest'
import productSection, {
	sectionObjectId,
	sectionValue,
} from '@/mixins/productSection.js'

function resolved(productId, cnSectionContext) {
	return productSection.computed.resolvedId.call({ productId, cnSectionContext })
}

describe('sectionValue', () => {
	it('unwraps a ref, takes a plain object and tolerates nothing', () => {
		expect(sectionValue({ value: { objectId: 'a' } })).toEqual({ objectId: 'a' })
		expect(sectionValue({ objectId: 'b' })).toEqual({ objectId: 'b' })
		expect(sectionValue({ value: null })).toEqual({})
		expect(sectionValue(null)).toEqual({})
	})
})

describe('sectionObjectId', () => {
	it('prefers objectId, then @self.id, uuid and id', () => {
		expect(
			sectionObjectId({ value: { objectId: 'o', object: { id: 'x' } } }),
		).toBe('o')
		expect(
			sectionObjectId({
				value: { object: { '@self': { id: 's' }, uuid: 'u' } },
			}),
		).toBe('s')
		expect(sectionObjectId({ value: { object: { uuid: 'u', id: 'i' } } })).toBe(
			'u',
		)
		expect(sectionObjectId({ value: { object: { id: 7 } } })).toBe('7')
	})

	it('is empty without an id', () => {
		expect(sectionObjectId({ value: { objectId: null, object: null } })).toBe('')
		expect(sectionObjectId(undefined)).toBe('')
	})
})

describe('resolvedId', () => {
	it('takes the prop before the context', () => {
		expect(resolved('p2', { value: { objectId: 'p1' } })).toBe('p2')
		expect(resolved('', { value: { objectId: 'p1' } })).toBe('p1')
	})
})
