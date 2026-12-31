// SPDX-License-Identifier: EUPL-1.2
// SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>

/**
 * Pure helpers for the issue-tracker sync screen: the stored configuration
 * (GET /api/issue-tracker/settings) to form rows and back, and the journal's
 * run lines to table rows.
 *
 * @spec openspec/changes/archive/2026-12-20-issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-the-sync-has-an-admin-screen-drawn-first-req-its-009
 */

/** A run line with nothing in it, and no outcomes. */
const RUN_LINE = { result: '', reason: '', fetched: 0, outcomes: {} }
const NO_OUTCOMES = { created: 0, updated: 0, skipped: 0, planned: 0 }

/** A configuration with nothing stored yet. */
const NOTHING_STORED = {
	repositories: [],
	statusMap: {},
	defaultCaseType: '',
	credentialId: '',
}

/**
 * An object map as editable rows.
 *
 * @param {object|undefined} map Key to value.
 * @return {Array<{key: string, value: string}>} The rows.
 * @spec openspec/changes/archive/2026-12-20-issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-an-administrator-configures-which-issues-sync-to-which-cases-req-its-001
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
 * @spec openspec/changes/archive/2026-12-20-issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-an-administrator-configures-which-issues-sync-to-which-cases-req-its-001
 */
export function fromRows(rows) {
	const pairs = rows.map((row) => [trimmed(row.key), trimmed(row.value)])
	return Object.fromEntries(pairs.filter(([key, value]) => key && value))
}

/**
 * A value as trimmed text; nothing becomes the empty string.
 *
 * @param {string|number|null|undefined} value The value.
 * @return {string} The text.
 * @spec openspec/changes/archive/2026-12-20-issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-an-administrator-configures-which-issues-sync-to-which-cases-req-its-001
 */
export function trimmed(value) {
	return String(value ?? '').trim()
}

/**
 * The status map as rows whose value is `state` or `state:reason`.
 *
 * @param {object|undefined} statusMap Status to `{state, state_reason}`.
 * @return {Array<{key: string, value: string}>} The rows.
 * @spec openspec/changes/archive/2026-12-20-issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-case-changes-write-back-to-the-issue-req-its-005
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
 * @spec openspec/changes/archive/2026-12-20-issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-case-changes-write-back-to-the-issue-req-its-005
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
 * @spec openspec/changes/archive/2026-12-20-issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-an-administrator-configures-which-issues-sync-to-which-cases-req-its-001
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
 * @spec openspec/changes/archive/2026-12-20-issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-the-sync-has-an-admin-screen-drawn-first-req-its-009
 */
export function runRows(lastRun) {
	const repositories = lastRun?.repositories ?? {}
	return Object.entries(repositories).map(([repository, line]) =>
		runRow(repository, { ...RUN_LINE, ...line }),
	)
}

/**
 * One repository's line of the last run with its outcome counts.
 *
 * @param {string} repository The repository.
 * @param {object} line The journal line, with its defaults filled in.
 * @return {object} The row.
 * @spec openspec/changes/archive/2026-12-20-issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-the-sync-has-an-admin-screen-drawn-first-req-its-009
 */
function runRow(repository, line) {
	const { result, fetched } = line
	const reason = line.reason ?? ''
	return { repository, result, reason, fetched, ...NO_OUTCOMES, ...line.outcomes }
}

/**
 * The configuration to store, from the form.
 *
 * @param {object} form The form state.
 * @return {object} The configuration for PUT /api/issue-tracker/settings.
 * @spec openspec/changes/archive/2026-12-20-issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-an-administrator-configures-which-issues-sync-to-which-cases-req-its-001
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
	return withOptional(configuration, form)
}

/**
 * The default case type and the credential, only when they are filled in.
 *
 * @param {object} configuration The configuration so far.
 * @param {object} form The form state.
 * @return {object} The configuration.
 * @spec openspec/changes/archive/2026-12-20-issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-an-administrator-configures-which-issues-sync-to-which-cases-req-its-001
 */
function withOptional(configuration, form) {
	const result = { ...configuration }
	for (const key of ['defaultCaseType', 'credentialId']) {
		delete result[key]
		if (trimmed(form[key]) !== '') {
			result[key] = trimmed(form[key])
		}
	}
	return result
}

/**
 * The form state from the stored configuration. Keys the screen does not
 * edit (adapter, register, schema, propertyDefinitions) are kept as they are.
 *
 * @param {object} configuration The stored configuration.
 * @return {object} The form state.
 * @spec openspec/changes/archive/2026-12-20-issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-an-administrator-configures-which-issues-sync-to-which-cases-req-its-001
 */
export function formFrom(configuration) {
	const stored = { ...NOTHING_STORED, ...configuration }
	return {
		kept: keptOf(stored),
		repositories: [].concat(stored.repositories).join('\n'),
		labels: toRows(stored.labelCaseTypes),
		users: toRows(stored.userMap),
		statuses: statusRows(stored.statusMap),
		defaultCaseType: stored.defaultCaseType,
		credentialId: stored.credentialId,
		dryRun: stored.dryRun === true,
		backfillClosed: stored.backfillClosed === true,
	}
}

/**
 * The stored keys the screen does not edit, kept as they are.
 *
 * @param {object} stored The stored configuration.
 * @return {object} adapter, register, schema and propertyDefinitions, where set.
 * @spec openspec/changes/archive/2026-12-20-issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-an-administrator-configures-which-issues-sync-to-which-cases-req-its-001
 */
function keptOf(stored) {
	const keys = ['adapter', 'register', 'schema', 'propertyDefinitions']
	return Object.fromEntries(
		keys
			.filter((key) => stored[key] !== undefined)
			.map((key) => [key, stored[key]]),
	)
}
