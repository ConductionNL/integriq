// @vitest-environment jsdom

/*!
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * The Nextcloud Forms kind is a source-only type: it is never an option of
 * the target selector, whether or not the Forms app is enabled, and it is
 * offered as a source only while Forms is enabled or the record already uses
 * it.
 *
 * @spec openspec/specs/nextcloud-forms-connector/spec.md#requirement-nextcloud-form-as-a-synchronization-source-req-002
 */

import { describe, expect, it } from 'vitest'
import syncKindOptions from '@/mixins/syncKindOptions.js'

/**
 * A context with the mixin's computed getters resolved against it.
 *
 * @param {object} state The draft and the enabled-apps flags.
 * @return {object} The context.
 */
function selectors(state) {
	const ctx = { ...state }
	for (const [name, getter] of Object.entries(syncKindOptions.computed)) {
		Object.defineProperty(ctx, name, {
			get: () => getter.call(ctx),
		})
	}
	return ctx
}

const ids = (options) => options.map((option) => option.id)

describe('the nextcloud-form kind in the synchronization editor', () => {
	it.each([true, false])(
		'is never offered as a target type (Forms enabled: %s)',
		(formsEnabled) => {
			const ctx = selectors({ draft: {}, tablesEnabled: true, formsEnabled })

			expect(ids(ctx.typeOptions)).not.toContain('nextcloud-form')
		},
	)

	it('is offered as a source only while the Forms app is enabled', () => {
		const enabled = selectors({ draft: {}, tablesEnabled: false, formsEnabled: true })
		const absent = selectors({ draft: {}, tablesEnabled: false, formsEnabled: false })

		expect(ids(enabled.sourceTypeOptions)).toContain('nextcloud-form')
		expect(ids(absent.sourceTypeOptions)).not.toContain('nextcloud-form')
	})

	it('stays a source for a record that already uses it, so it never loses its type', () => {
		const ctx = selectors({
			draft: { sourceType: 'nextcloud-form' },
			tablesEnabled: false,
			formsEnabled: false,
		})

		expect(ids(ctx.sourceTypeOptions)).toContain('nextcloud-form')
		expect(ids(ctx.typeOptions)).not.toContain('nextcloud-form')
	})
})
