/**
 * SPDX-FileCopyrightText: 2026 Conduction / Integriq Contributors
 * SPDX-License-Identifier: EUPL-1.2
 *
 * The job form's JSON argument fields: the stored value is shown serialised,
 * edited text is parsed back, malformed JSON is refused without clobbering
 * the stored value, and a half-typed string survives while editing.
 */

import { describe, expect, it, vi } from 'vitest'
import jsonFieldDrafts from '../../src/mixins/jsonFieldDrafts.js'

vi.mock('@nextcloud/l10n', () => ({
	translate: (app, text, vars) => text.replace('{message}', vars?.message ?? ''),
}))

/**
 * A component instance carrying the mixin, a stored value and a recording updateField.
 *
 * @param {object} formData The stored form values.
 * @return {object} The instance.
 */
function form(formData) {
	const vm = { ...jsonFieldDrafts.data(), formData: { ...formData } }
	vm.updateField = vi.fn((key, value) => {
		vm.formData[key] = value
	})
	for (const [name, method] of Object.entries(jsonFieldDrafts.methods)) {
		vm[name] = method.bind(vm)
	}
	return vm
}

const field = { key: 'arguments' }

describe('JSON argument round trip', () => {
	// @spec openspec/specs/endpoint-job-editor-ui/spec.md#scenario-json-argument-round-trips
	it('serialises, parses, refuses malformed JSON without clobbering, and keeps a half-typed draft', () => {
		const vm = form({ arguments: { synchronizationId: '12', retries: 3 } })

		// Serialised for the textarea.
		expect(JSON.parse(vm.jsonStringFor(field))).toEqual({
			synchronizationId: '12',
			retries: 3,
		})

		// A valid edit is parsed and stored.
		vm.onJsonInput(field, '{"synchronizationId": "13"}')
		expect(vm.formData.arguments).toEqual({ synchronizationId: '13' })
		expect(vm.jsonErrors.arguments).toBe('')

		// A half-typed, malformed edit is refused: the stored value stays, the
		// error names it, and the draft is what the textarea keeps showing.
		vm.onJsonInput(field, '{"synchronizationId": "1')
		expect(vm.formData.arguments).toEqual({ synchronizationId: '13' })
		expect(vm.updateField).toHaveBeenCalledTimes(1)
		expect(vm.jsonErrors.arguments).toMatch(/^Invalid JSON: /)
		expect(vm.jsonStringFor(field)).toBe('{"synchronizationId": "1')

		// Clearing the text stores null.
		vm.onJsonInput(field, '   ')
		expect(vm.formData.arguments).toBeNull()
	})
})
