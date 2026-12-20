// @vitest-environment jsdom
/**
 * SPDX-FileCopyrightText: 2026 Conduction / Integriq Contributors
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Schedule-after on the job form: a picked moment persists as RFC 3339 with
 * an offset, reopening shows the same local minute, and clearing persists
 * null, not an empty string.
 */

import { describe, expect, it, vi } from 'vitest'

// Only the form's own date handler is under test; the UI libraries are stubbed.
vi.mock('@nextcloud/vue', () => ({
	NcCheckboxRadioSwitch: {},
	NcDateTimePickerNative: {},
	NcSelect: {},
	NcTextField: {},
}))
vi.mock('@conduction/nextcloud-vue', () => ({ CnFieldHelper: {} }))
vi.mock('../../src/modals/v2/JobScheduleFields.vue', () => ({ default: {} }))

import JobFormFields from '../../src/modals/v2/JobFormFields.vue'
import { dateValueFromStored } from '../../src/modals/v2/jobDraft.js'

const field = { key: 'scheduleAfter', widget: 'datetime' }

/**
 * Run the form's date handler against a recording updateField.
 *
 * @param {Date|null} date What the picker emits.
 * @return {Array} The [key, value] the handler wrote.
 */
function input(date) {
	const updateField = vi.fn()
	JobFormFields.methods.onDateFieldInput.call({ updateField }, field, date)
	expect(updateField).toHaveBeenCalledTimes(1)
	return updateField.mock.calls[0]
}

describe('schedule-after round trip on the job form', () => {
	// @spec openspec/specs/endpoint-job-editor-ui/spec.md#scenario-schedule-after-round-trips-as-rfc-3339-with-an-offset
	it('persists RFC 3339 with an offset, reopens at the same local time, and clears to null', () => {
		const picked = new Date(2026, 9, 15, 14, 30, 0)
		const [key, stored] = input(picked)
		expect(key).toBe('scheduleAfter')
		expect(stored).toMatch(
			/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}[+-]\d{2}:\d{2}$/,
		)

		const reopened = dateValueFromStored(stored)
		expect([
			reopened.getFullYear(),
			reopened.getMonth(),
			reopened.getDate(),
			reopened.getHours(),
			reopened.getMinutes(),
		]).toEqual([2026, 9, 15, 14, 30])

		expect(input(null)[1]).toBeNull()
		expect(input(new Date('nonsense'))[1]).toBeNull()
	})
})
