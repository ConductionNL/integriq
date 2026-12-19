// SPDX-License-Identifier: EUPL-1.2
// SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>

/**
 * Pure helpers for the issue-tracker sync screen: the stored configuration
 * (GET /api/issue-tracker/settings) to form rows and back, and the journal's
 * run lines to table rows.
 *
 * @spec openspec/changes/issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-the-sync-has-an-admin-screen-drawn-first-req-its-009
 */

/** The issue states a case status can map to, as `state` or `state:reason`. */
export const STATE_OPTIONS = ['open', 'closed:completed', 'closed:not_planned']

/**
 * An object map as editable rows.
 *
 * @param {object|undefined} map Key to value.
 * @return {Array<{key: string, value: string}>} The rows.
 * @spec openspec/changes/issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-an-administrator-configures-which-issues-sync-to-which-cases-req-its-001
 */
export function toRows(map) {
	if (map === null || typeof map !== 'object' || Array.isArray(map)) {
		return []
	}
	return Object.entries(map).map(([key, value]) => ({
		key,
		value: String(value ?? ''),
	}))
}

/**
 * Rows back to an object map; a row without a key or value is dropped.
 *
 * @param {Array<{key: string, value: string}>} rows The rows.
 * @return {object} Key to value.
 * @spec openspec/changes/issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-an-administrator-configures-which-issues-sync-to-which-cases-req-its-001
 */
export function fromRows(rows) {
	const map = {}
	for (const row of rows) {
		const key = String(row.key ?? '').trim()
		const value = String(row.value ?? '').trim()
		if (key !== '' && value !== '') {
			map[key] = value
		}
	}
	return map
}

/**
 * The status map as rows whose value is `state` or `state:reason`.
 *
 * @param {object|undefined} statusMap Status to `{state, state_reason}`.
 * @return {Array<{key: string, value: string}>} The rows.
 * @spec openspec/changes/issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-case-changes-write-back-to-the-issue-req-its-005
 */
export function statusRows(statusMap) {
	if (
		statusMap === null
		|| typeof statusMap !== 'object'
		|| Array.isArray(statusMap)
	) {
		return []
	}
	return Object.entries(statusMap).map(([status, target]) => {
		const reason = target?.state_reason ? `:${target.state_reason}` : ''
		return { key: status, value: `${target?.state ?? 'open'}${reason}` }
	})
}

/**
 * Status rows back to the stored status map.
 *
 * @param {Array<{key: string, value: string}>} rows The rows.
 * @return {object} Status to `{state, state_reason?}`.
 * @spec openspec/changes/issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-case-changes-write-back-to-the-issue-req-its-005
 */
export function fromStatusRows(rows) {
	const map = {}
	for (const [status, value] of Object.entries(fromRows(rows))) {
		const [state, reason] = value.split(':')
		map[status] = reason ? { state, state_reason: reason } : { state }
	}
	return map
}

/**
 * Repositories from a text field, one `owner/name` per line.
 *
 * @param {string} text The text.
 * @return {string[]} The repositories.
 * @spec openspec/changes/issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-an-administrator-configures-which-issues-sync-to-which-cases-req-its-001
 */
export function repositoriesFrom(text) {
	return String(text ?? '')
		.split(/[\n,]/)
		.map((line) => line.trim())
		.filter((line) => /^[\w.-]+\/[\w.-]+$/.test(line))
}

/**
 * The journal's last run as one row per repository, with the counts the
 * screen shows.
 *
 * @param {object|null} lastRun The journal's `lastRun`.
 * @return {Array<object>} Rows of repository, result, fetched, created, updated, skipped and planned.
 * @spec openspec/changes/issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-the-sync-has-an-admin-screen-drawn-first-req-its-009
 */
export function runRows(lastRun) {
	const repositories = lastRun?.repositories ?? {}
	return Object.entries(repositories).map(([repository, line]) => {
		const outcomes = line?.outcomes ?? {}
		return {
			repository,
			result: line?.result ?? '',
			reason: line?.reason ?? '',
			fetched: line?.fetched ?? 0,
			created: outcomes.created ?? 0,
			updated: outcomes.updated ?? 0,
			skipped: outcomes.skipped ?? 0,
			planned: outcomes.planned ?? 0,
		}
	})
}

/**
 * The configuration to store, from the form.
 *
 * @param {object} form The form state.
 * @return {object} The configuration for PUT /api/issue-tracker/settings.
 * @spec openspec/changes/issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-an-administrator-configures-which-issues-sync-to-which-cases-req-its-001
 */
export function configurationFrom(form) {
	const configuration = {
		...form.kept,
		repositories: repositoriesFrom(form.repositories),
		labelCaseTypes: fromRows(form.labels),
		userMap: fromRows(form.users),
		statusMap: fromStatusRows(form.statuses),
		dryRun: form.dryRun === true,
		backfillClosed: form.backfillClosed === true,
	}
	const optional = {
		defaultCaseType: form.defaultCaseType,
		credentialId: form.credentialId,
	}
	for (const [key, value] of Object.entries(optional)) {
		if (String(value ?? '').trim() === '') {
			delete configuration[key]
		} else {
			configuration[key] = String(value).trim()
		}
	}
	return configuration
}

/**
 * The form state from the stored configuration. Keys the screen does not
 * edit (adapter, register, schema, propertyDefinitions) are kept as they are.
 *
 * @param {object} configuration The stored configuration.
 * @return {object} The form state.
 * @spec openspec/changes/issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-an-administrator-configures-which-issues-sync-to-which-cases-req-its-001
 */
export function formFrom(configuration) {
	const stored = configuration ?? {}
	const { adapter, register, schema, propertyDefinitions } = stored
	const kept = Object.fromEntries(
		Object.entries({ adapter, register, schema, propertyDefinitions }).filter(
			([, value]) => value !== undefined,
		),
	)
	return {
		kept,
		repositories: (Array.isArray(stored.repositories)
			? stored.repositories
			: []
		).join('\n'),
		labels: toRows(stored.labelCaseTypes),
		users: toRows(stored.userMap),
		statuses: statusRows(stored.statusMap ?? {}),
		defaultCaseType: stored.defaultCaseType ?? '',
		credentialId: stored.credentialId ?? '',
		dryRun: stored.dryRun === true,
		backfillClosed: stored.backfillClosed === true,
	}
}
