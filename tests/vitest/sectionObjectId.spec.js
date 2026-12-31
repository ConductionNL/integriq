/*!
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * The id of the object a detail-page section sits on, from either shape of
 * the injected section context.
 *
 * @spec openspec/changes/archive/2026-11-26-access-consumer-credentials/specs/consumer-management/spec.md#requirement-a-new-key-is-shown-exactly-once-req-cred-002
 */

import { describe, expect, it } from 'vitest'
import { sectionObjectId } from '../../src/sectionObjectId.js'

describe('sectionObjectId', () => {
	it('reads objectId from a ref-shaped context first', () => {
		expect(
			sectionObjectId({ value: { objectId: 'a', object: { id: 'b' } } }),
		).toBe('a')
	})

	it('reads a plain context the same way', () => {
		expect(sectionObjectId({ objectId: 'a' })).toBe('a')
	})

	it('falls back to @self.id, then uuid, then id of the object', () => {
		expect(
			sectionObjectId({
				object: { '@self': { id: 's' }, uuid: 'u', id: 'i' },
			}),
		).toBe('s')
		expect(sectionObjectId({ object: { uuid: 'u', id: 'i' } })).toBe('u')
		expect(sectionObjectId({ object: { id: 7 } })).toBe('7')
	})

	it('answers an empty string while nothing is loaded', () => {
		expect(sectionObjectId(undefined)).toBe('')
		expect(sectionObjectId({ value: null })).toBe('')
		expect(sectionObjectId({})).toBe('')
	})
})
