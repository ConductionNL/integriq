/*!
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * The approval pages show translated labels for the stored status, onReject,
 * onTimeout and resumeResult values, never the raw enum.
 *
 * @spec openspec/changes/archive/2026-11-29-approvals-verification-pack/tasks.md
 */

import { describe, expect, it } from 'vitest'
import { approvalStatus } from '../../src/formatters.js'
import {
	APPROVAL_STATUSES,
	approvalLabel,
	approvalStatusOptions,
} from '@/views/Approvals/approvalLabels.js'

describe('approvalLabels', () => {
	it('labels every value of the approval_request enums', () => {
		const values = [
			...APPROVAL_STATUSES,
			'error',
			'skip',
			'success',
			'superseded',
		]
		for (const value of values) {
			expect(approvalLabel(value)).not.toBe(value)
			expect(approvalLabel(value)).not.toBe('')
		}
		expect(approvalLabel('dead_letter')).toBe('Dead letter')
		expect(approvalLabel('superseded')).toBe('Superseded')
	})

	it('shows an unknown value as stored and an empty one as empty', () => {
		expect(approvalLabel('on_hold')).toBe('on_hold')
		expect(approvalLabel('')).toBe('')
		expect(approvalLabel(null)).toBe('')
		expect(approvalLabel(undefined)).toBe('')
	})

	it('offers the five statuses as {id, label} options in filter order', () => {
		expect(approvalStatusOptions().map((option) => option.id)).toEqual([
			'pending',
			'approved',
			'rejected',
			'expired',
			'dead_letter',
		])
	})

	it('the approvalStatus cell formatter gives the same label, and nothing for an empty value', () => {
		expect(approvalStatus('dead_letter')).toBe('Dead letter')
		expect(approvalStatus(null)).toBe('')
	})
})
