/*!
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * The GitHub App connection section (change github-app-connection, task 3.2):
 * the call to the connection test and the pure helpers that turn its answer
 * into the rows and lines the section shows.
 *
 * @spec openspec/changes/archive/2026-12-20-github-app-connection/specs/github-app-connection/spec.md#requirement-the-connection-test-proves-the-app-and-its-installation-req-gha-002
 */

import axios from '@nextcloud/axios'
import { translate as t } from '@nextcloud/l10n'
import { generateUrl } from '@nextcloud/router'

const TEST_URL = '/apps/integriq/api/github-app/connections/test'

/**
 * Run the connection test for a connection id.
 *
 * @param {string} credentialId The broker credential id of the connection.
 * @return {Promise<object>} The test answer: `ok` with the App, or `step` and `message`.
 * @spec openspec/changes/archive/2026-12-20-github-app-connection/specs/github-app-connection/spec.md#requirement-the-connection-test-proves-the-app-and-its-installation-req-gha-002
 */
export async function testConnection(credentialId) {
	const { data } = await axios.post(generateUrl(TEST_URL), { credentialId })
	return data
}

/**
 * A GitHub access level in words.
 *
 * @param {string|null} level `read`, `write`, `admin` or nothing.
 * @return {string} The level for the screen.
 * @spec openspec/changes/archive/2026-12-20-github-app-connection/specs/github-app-connection/spec.md#requirement-the-connection-shows-what-the-app-may-do-and-warns-about-what-a-consumer-lacks-req-gha-003
 */
export function levelText(level) {
	const levels = {
		read: t('integriq', 'Read'),
		write: t('integriq', 'Read and write'),
		admin: t('integriq', 'Admin'),
	}
	return levels[level] || t('integriq', 'No access')
}

/**
 * The granted permissions as rows, sorted by name.
 *
 * @param {object} permissions The permissions GitHub granted, name => level.
 * @return {Array<{name: string, level: string}>} The rows.
 * @spec openspec/changes/archive/2026-12-20-github-app-connection/specs/github-app-connection/spec.md#requirement-the-connection-shows-what-the-app-may-do-and-warns-about-what-a-consumer-lacks-req-gha-003
 */
export function permissionRows(permissions) {
	return Object.keys(permissions || {})
		.sort()
		.map((name) => ({ name, level: levelText(permissions[name]) }))
}

/**
 * The name of a consumer on the screen.
 *
 * @param {string} consumer The consumer key.
 * @return {string} Its name.
 * @spec openspec/changes/archive/2026-12-20-github-app-connection/specs/github-app-connection/spec.md#requirement-the-connection-shows-what-the-app-may-do-and-warns-about-what-a-consumer-lacks-req-gha-003
 */
export function consumerName(consumer) {
	const names = { 'issue-tracker-sync': t('integriq', 'Issue sync') }
	return names[consumer] || consumer
}

/**
 * One warning line per consumer that lacks something.
 *
 * @param {object} warnings The test's warnings, consumer => {permissions, events}.
 * @return {Array<{consumer: string, text: string}>} The lines.
 * @spec openspec/changes/archive/2026-12-20-github-app-connection/specs/github-app-connection/spec.md#requirement-the-connection-shows-what-the-app-may-do-and-warns-about-what-a-consumer-lacks-req-gha-003
 */
export function warningLines(warnings) {
	return Object.entries(warnings || {}).map(([consumer, lack]) => {
		const missing = Object.entries(lack.permissions || {}).map(
			([name, need]) => `${name}: ${levelText(need.needed)}`,
		)
		const parts = []
		if (missing.length > 0) {
			parts.push(
				t('integriq', 'permissions {list}', { list: missing.join(', ') }),
			)
		}
		if ((lack.events || []).length > 0) {
			parts.push(
				t('integriq', 'events {list}', { list: lack.events.join(', ') }),
			)
		}
		return {
			consumer,
			text: t('integriq', '{consumer} needs {needs}.', {
				consumer: consumerName(consumer),
				needs: parts.join('; '),
			}),
		}
	})
}

/**
 * What to check when the credential could not be read.
 *
 * @return {string} The hint.
 * @spec openspec/changes/archive/2026-12-20-github-app-connection/specs/github-app-connection/spec.md#requirement-the-connection-test-proves-the-app-and-its-installation-req-gha-002
 */
function credentialHint() {
	return t(
		'integriq',
		'Check that the credential exists, is inject-only, is allowed for integriq and holds the App id, installation id and private key.',
	)
}

/**
 * What to check per failed step, for the steps with a hint of their own.
 *
 * @return {object} step => hint.
 * @spec openspec/changes/archive/2026-12-20-github-app-connection/specs/github-app-connection/spec.md#requirement-the-connection-test-proves-the-app-and-its-installation-req-gha-002
 */
function stepHints() {
	return {
		credential: credentialHint(),
		app: t(
			'integriq',
			'Check that the App id belongs to the App whose private key you stored.',
		),
		installation: t(
			'integriq',
			'Check the installation id and that the App is still installed.',
		),
	}
}

/**
 * What to check when a step failed.
 *
 * @param {string} step The failed step.
 * @return {string} The hint.
 * @spec openspec/changes/archive/2026-12-20-github-app-connection/specs/github-app-connection/spec.md#requirement-the-connection-test-proves-the-app-and-its-installation-req-gha-002
 */
export function stepHint(step) {
	return (
		stepHints()[step]
		|| t(
			'integriq',
			'Check that the installation is not suspended and that GitHub is reachable from this server.',
		)
	)
}

/**
 * GitHub's install page of a connected App, when it is installed nowhere yet:
 * no installation id stored, a test that failed at the installation, or a
 * working test that sees no repository. Empty otherwise, and for a slug that
 * is no GitHub slug.
 *
 * @param {{slug?: string, installationId?: string}} connection The stored facts.
 * @param {object|null} result The last connection test answer.
 * @return {string} The install page, or ''.
 * @spec openspec/changes/github-app-wiring/specs/github-app-connection/spec.md#requirement-the-connection-shows-where-the-app-is-installed-and-how-to-install-it
 */
export function installUrl(connection, result) {
	const slug = String(connection?.slug || result?.app?.slug || '')
	if (!/^[a-z0-9-]{1,100}$/.test(slug) || !installedNowhere(connection, result)) {
		return ''
	}
	return 'https://github.com/apps/' + slug + '/installations/new'
}

/**
 * Whether the facts and the last test say the App is installed nowhere.
 *
 * @param {{installationId?: string}} connection The stored facts.
 * @param {object|null} result The last connection test answer.
 * @return {boolean} True when there is nothing installed to see.
 * @spec openspec/changes/github-app-wiring/specs/github-app-connection/spec.md#requirement-the-connection-shows-where-the-app-is-installed-and-how-to-install-it
 */
function installedNowhere(connection, result) {
	if (result?.ok) {
		return Number(result.repositoryCount) === 0
	}
	if (result && result.step === 'installation') {
		return true
	}
	return String(connection?.installationId || '') === ''
}

const CONNECTION_URL = '/apps/integriq/api/github-app/connection'

/**
 * Disconnect the GitHub App from integriq.
 *
 * @return {Promise<object>} The answer: `credentialRemoved`, `brokerMessage` and `appSettingsUrl`.
 * @spec openspec/changes/github-app-manifest-flow/specs/github-app-connection/spec.md#requirement-an-administrator-disconnects-the-github-app-req-gha-010
 */
export async function disconnectConnection() {
	const { data } = await axios.delete(generateUrl(CONNECTION_URL))
	return data
}

/**
 * The warning when the vault kept the App credential, or null.
 *
 * @param {object} answer The disconnect answer.
 * @return {{type: string, text: string}|null} The note.
 * @spec openspec/changes/github-app-manifest-flow/specs/github-app-connection/spec.md#requirement-an-administrator-disconnects-the-github-app-req-gha-010
 */
function vaultNote(answer) {
	if (!answer || answer.credentialRemoved !== false) {
		return null
	}
	const text = t(
		'integriq',
		'integriq could not remove the App credential from the vault: {message} Remove it in the OpenRegister credentials.',
		{ message: answer.brokerMessage || '' },
	)
	return { type: 'warning', text }
}

/**
 * The notes the section shows after a disconnect.
 *
 * @param {object} answer The disconnect answer.
 * @return {Array<{type: string, text: string}>} The notes, most important first.
 * @spec openspec/changes/github-app-manifest-flow/specs/github-app-connection/spec.md#requirement-an-administrator-disconnects-the-github-app-req-gha-010
 */
export function disconnectNotes(answer) {
	const done = t('integriq', 'The App is disconnected from integriq.')
	const onGitHub = t(
		'integriq',
		'The App still exists on GitHub. Delete it or uninstall it there too.',
	)
	return [
		{ type: 'success', text: done },
		vaultNote(answer),
		{ type: 'info', text: onGitHub },
	].filter(Boolean)
}
