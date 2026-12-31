/*!
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Translated labels for the stored values of an approval_request: its status,
 * what happens on reject or timeout, and how a resumed run ended. The pages
 * showed the raw enum values (`pending`, `dead_letter`), which the
 * approval-workflow spec's Dutch-and-English requirement does not allow.
 * A value without a label (a status added later) is shown as stored.
 *
 * @spec openspec/changes/archive/2026-11-29-approvals-verification-pack/tasks.md
 */

import { translate as t } from '@nextcloud/l10n'

/**
 * The approval_request status values, in the order the filter offers them.
 */
export const APPROVAL_STATUSES = [
	'pending',
	'approved',
	'rejected',
	'expired',
	'dead_letter',
]

/**
 * Build the label table. A function, so every label is translated when it is
 * read and not once at import time, before the catalogue is registered.
 *
 * @return {Record<string, string>} Stored value to its label.
 * @spec openspec/changes/archive/2026-11-29-approvals-verification-pack/tasks.md
 */
function labels() {
	return {
		// status
		pending: t('integriq', 'Pending'),
		approved: t('integriq', 'Approved'),
		rejected: t('integriq', 'Rejected'),
		expired: t('integriq', 'Expired'),
		dead_letter: t('integriq', 'Dead letter'),
		// onReject / onTimeout
		error: t('integriq', 'Error'),
		skip: t('integriq', 'Skip'),
		// resumeResult
		success: t('integriq', 'Success'),
		superseded: t('integriq', 'Superseded'),
	}
}

/**
 * The label for a stored approval value.
 *
 * @param {string|null|undefined} value A status, onReject/onTimeout or resumeResult value.
 * @return {string} Its translated label, the value itself when unknown, or '' when empty.
 * @spec openspec/changes/archive/2026-11-29-approvals-verification-pack/tasks.md
 */
export function approvalLabel(value) {
	if (value === null || value === undefined || value === '') {
		return ''
	}
	return labels()[value] ?? String(value)
}

/**
 * The status filter's options, as `{id, label}` pairs for NcSelect.
 *
 * @return {Array<{id: string, label: string}>} One option per status.
 * @spec openspec/changes/archive/2026-11-29-approvals-verification-pack/tasks.md
 */
export function approvalStatusOptions() {
	return APPROVAL_STATUSES.map((id) => ({ id, label: approvalLabel(id) }))
}
