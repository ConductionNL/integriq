// SPDX-License-Identifier: EUPL-1.2
// SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>

/**
 * The labels of the issue-tracker sync screen's three key-value maps and of
 * the issue states a case status can map to, and the calls to its admin API.
 *
 * @spec openspec/changes/archive/2026-12-20-issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-the-sync-has-an-admin-screen-drawn-first-req-its-009
 */
import axios from '@nextcloud/axios'
import { translate as t } from '@nextcloud/l10n'
import { generateUrl } from '@nextcloud/router'

const SETTINGS_URL = '/apps/integriq/api/issue-tracker/settings'

/**
 * Labels to case types.
 *
 * @return {object} The section.
 * @spec openspec/changes/archive/2026-12-20-issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-an-administrator-configures-which-issues-sync-to-which-cases-req-its-001
 */
function labelSection() {
	return {
		id: 'labels',
		title: t('integriq', 'Labels and case types'),
		help: t(
			'integriq',
			'The first label of an issue with a rule sets the case type.',
		),
		keyLabel: t('integriq', 'Label'),
		valueLabel: t('integriq', 'Case type'),
		addLabel: t('integriq', 'Add label'),
	}
}

/**
 * Case statuses to issue states.
 *
 * @return {object} The section.
 * @spec openspec/changes/archive/2026-12-20-issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-case-changes-write-back-to-the-issue-req-its-005
 */
function statusSection() {
	return {
		id: 'statuses',
		title: t('integriq', 'Status to GitHub'),
		help: t(
			'integriq',
			'A case status without a rule leaves the issue as it is.',
		),
		keyLabel: t('integriq', 'Case status'),
		valueLabel: t('integriq', 'Issue in GitHub'),
		addLabel: t('integriq', 'Add status'),
	}
}

/**
 * GitHub logins to Nextcloud users.
 *
 * @return {object} The section.
 * @spec openspec/changes/archive/2026-12-20-issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-github-events-update-the-case-req-its-003
 */
function userSection() {
	return {
		id: 'users',
		title: t('integriq', 'Users'),
		help: t(
			'integriq',
			'A GitHub login or e-mail address and the Nextcloud user it belongs to.',
		),
		keyLabel: t('integriq', 'GitHub login or e-mail'),
		valueLabel: t('integriq', 'User'),
		addLabel: t('integriq', 'Add user'),
	}
}

/**
 * The three key-value maps the screen edits, in board order.
 *
 * @return {Array<object>} The sections.
 * @spec openspec/changes/archive/2026-12-20-issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-an-administrator-configures-which-issues-sync-to-which-cases-req-its-001
 */
export function mapSections() {
	return [labelSection(), statusSection(), userSection()]
}

/**
 * The issue states a case status can map to, with their labels.
 *
 * @return {Array<{id: string, label: string}>} The options.
 * @spec openspec/changes/archive/2026-12-20-issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-case-changes-write-back-to-the-issue-req-its-005
 */
export function stateOptions() {
	return [
		{ id: 'open', label: t('integriq', 'Open') },
		{ id: 'closed:completed', label: t('integriq', 'Closed, completed') },
		{ id: 'closed:not_planned', label: t('integriq', 'Closed, not planned') },
	]
}

/**
 * Read the stored configuration and the journal.
 *
 * @return {Promise<object>} `{configuration, journal}`.
 * @spec openspec/changes/archive/2026-12-20-issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-the-sync-has-an-admin-screen-drawn-first-req-its-009
 */
export async function fetchIssueSync() {
	const { data } = await axios.get(generateUrl(SETTINGS_URL))
	return { configuration: {}, journal: {}, ...data }
}

/**
 * Store a configuration.
 *
 * @param {object} configuration The configuration.
 * @return {Promise<object>} The configuration as stored.
 * @spec openspec/changes/archive/2026-12-20-issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-an-administrator-configures-which-issues-sync-to-which-cases-req-its-001
 */
export async function storeIssueSync(configuration) {
	const { data } = await axios.put(generateUrl(SETTINGS_URL), { configuration })
	return data?.configuration
}

/**
 * The message of a failed call, or the fallback.
 *
 * @param {object} exception The failure.
 * @param {string} fallback The text when the server sent none.
 * @return {string} The message.
 * @spec openspec/changes/archive/2026-12-20-issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-the-sync-has-an-admin-screen-drawn-first-req-its-009
 */
export function failureText(exception, fallback) {
	return exception?.response?.data?.message || fallback
}
