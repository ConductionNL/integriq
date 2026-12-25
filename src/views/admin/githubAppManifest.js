/*!
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * The one-click GitHub App creation (change github-app-manifest-flow): the
 * calls behind Create GitHub App and the manual fallback, the form post to
 * GitHub, and the banner for the result GitHub's redirects bring back.
 *
 * @spec openspec/changes/github-app-manifest-flow/specs/github-app-connection/spec.md#requirement-an-administrator-creates-the-github-app-with-one-click-req-gha-005
 */

import axios from '@nextcloud/axios'
import { translate as t } from '@nextcloud/l10n'
import { generateUrl } from '@nextcloud/router'

/**
 * The connection's public facts and the default App name.
 *
 * @return {Promise<{connection: object, defaultName: string}>} The facts.
 * @spec openspec/changes/github-app-manifest-flow/specs/github-app-connection/spec.md#requirement-an-administrator-creates-the-github-app-with-one-click-req-gha-005
 */
export async function loadConnection() {
	const { data } = await axios.get(
		generateUrl('/apps/integriq/api/github-app/connection'),
	)
	return data
}

/**
 * Post the owner, App name and request token to integriq as a top-level form.
 * integriq answers with a page that posts its manifest on to GitHub's "Create
 * GitHub App" page: Nextcloud pages may only post to themselves, so the hop to
 * github.com is made from integriq's own page with its own policy.
 *
 * @param {{ownerType: string, organization: string, name: string, requesttoken: string}} fields The form fields.
 * @param {Document} doc The document to build the form in.
 * @return {HTMLFormElement} The form that was submitted.
 * @spec openspec/changes/github-app-manifest-flow/specs/github-app-connection/spec.md#requirement-an-administrator-creates-the-github-app-with-one-click-req-gha-005
 */
export function startCreation(fields, doc = document) {
	const form = doc.createElement('form')
	form.method = 'post'
	form.action = generateUrl('/apps/integriq/api/github-app/manifest')
	for (const entry of Object.entries(fields)) {
		form.appendChild(hiddenField(doc, entry))
	}
	doc.body.appendChild(form)
	form.submit()
	return form
}

/**
 * One hidden form field.
 *
 * @param {Document} doc The document to build the field in.
 * @param {[string, string]} entry The field's name and value.
 * @return {HTMLInputElement} The field.
 * @spec openspec/changes/github-app-manifest-flow/specs/github-app-connection/spec.md#requirement-an-administrator-creates-the-github-app-with-one-click-req-gha-005
 */
function hiddenField(doc, [name, value]) {
	const field = doc.createElement('input')
	field.type = 'hidden'
	field.name = name
	field.value = value
	return field
}

/**
 * An empty manual-fallback form.
 *
 * @return {{appId: string, installationId: string, webhookSecret: string, privateKeyPem: string}} The fields.
 * @spec openspec/changes/github-app-manifest-flow/specs/github-app-connection/spec.md#requirement-an-existing-app-is-connected-by-hand-req-gha-007
 */
export function emptyManualApp() {
	return { appId: '', installationId: '', webhookSecret: '', privateKeyPem: '' }
}

/**
 * The warning shown when GitHub cannot reach this instance's webhook.
 *
 * @return {{type: string, text: string}} The banner.
 * @spec openspec/changes/github-app-manifest-flow/specs/github-app-connection/spec.md#requirement-an-administrator-creates-the-github-app-with-one-click-req-gha-005
 */
export function webhookBanner() {
	return {
		type: 'warning',
		text: t(
			'integriq',
			'Webhooks need a public URL. The App is created without a webhook and without events; polling still works. Add them in the App settings on GitHub once this instance is public.',
		),
	}
}

/**
 * Store an App the administrator already has.
 *
 * @param {{appId: string, installationId: string, privateKeyPem: string, webhookSecret: string}} app The App.
 * @return {Promise<{credentialId: string, test: object}>} The new connection id and its test.
 * @spec openspec/changes/github-app-manifest-flow/specs/github-app-connection/spec.md#requirement-an-existing-app-is-connected-by-hand-req-gha-007
 */
export async function saveManual(app) {
	const { data } = await axios.post(
		generateUrl('/apps/integriq/api/github-app/connections/manual'),
		app,
	)
	return data
}

/**
 * The banners for the results GitHub's setup redirect can bring back.
 *
 * @spec openspec/changes/github-app-manifest-flow/specs/github-app-connection/spec.md#requirement-the-manifest-callbacks-are-integriq-routes-guarded-by-a-one-hour-nonce-req-gha-006
 */
const RESULT_BANNERS = {
	installed: () => ({
		type: 'success',
		text: t('integriq', 'The GitHub App is created and installed.'),
	}),
	'installed-test-failed': () => ({
		type: 'warning',
		text: t(
			'integriq',
			'The GitHub App is installed, but the connection test failed. Run the test below to see which step.',
		),
	}),
}

/**
 * The banner for the result GitHub's redirect brought back in the query.
 *
 * @param {string} search The location's query string.
 * @return {{type: string, text: string}|null} The banner, or nothing.
 * @spec openspec/changes/github-app-manifest-flow/specs/github-app-connection/spec.md#requirement-the-manifest-callbacks-are-integriq-routes-guarded-by-a-one-hour-nonce-req-gha-006
 */
export function resultBanner(search) {
	const query = new URLSearchParams(search)
	const error = query.get('githubAppError')
	if (error && !query.get('githubAppOrganization')) {
		return { type: 'error', text: error }
	}
	const result = query.get('githubApp')
	return Object.hasOwn(RESULT_BANNERS, result) ? RESULT_BANNERS[result]() : null
}

/**
 * A refused organisation the start sent back: the typed name and why, shown under the Organisation field.
 *
 * @param {string} search The location's query string.
 * @return {{organization: string, error: string}|null} The refusal, or nothing.
 * @spec openspec/changes/github-app-manifest-flow/specs/github-app-connection/spec.md#requirement-an-organisation-owner-is-checked-before-the-browser-leaves-req-gha-009
 */
export function refusedOwner(search) {
	const query = new URLSearchParams(search)
	const organization = query.get('githubAppOrganization')
	const error = query.get('githubAppError')
	return organization && error ? { organization, error } : null
}
