// SPDX-License-Identifier: EUPL-1.2
// Copyright (C) 2026 Conduction B.V.

import axios from '@nextcloud/axios'
import { showError, showSuccess } from '@nextcloud/dialogs'
import { translate as t } from '@nextcloud/l10n'
import { generateUrl } from '@nextcloud/router'
import { rowId } from './rowId.js'

/**
 * Register, keep or refresh the webhook a source declares: one POST, no dialog.
 *
 * The server runs the same lifecycle as the `integriq.source-webhook-ensure`
 * flow step, so a press and the daily run never disagree.
 *
 * @param {object} source The source row.
 * @return {Promise<object|null>} The outcome, or null when nothing ran.
 * @spec openspec/changes/source-webhook-registration/specs/source-webhooks/spec.md#requirement-a-source-registers-its-webhook-at-the-provider-from-configuration-req-swh-001
 */
export async function registerSourceWebhook(source) {
	const id = rowId(source)
	if (!id) {
		showError(
			t(
				'integriq',
				'This source has no id, so its webhook cannot be registered.',
			),
		)
		return null
	}

	try {
		const { data } = await axios.post(
			generateUrl(
				`/apps/integriq/api/sources/${encodeURIComponent(id)}/webhook`,
			),
		)
		showSuccess(outcomeText(data?.outcome))
		return data
	} catch (error) {
		const data = error?.response?.data
		showError(outcomeText(data?.outcome, data?.error || error?.message || ''))
		return null
	}
}

/**
 * The notice for an outcome.
 *
 * @param {string|undefined} outcome The outcome the server answered.
 * @param {string} reason Why it failed, when it did.
 * @return {string} The notice text.
 */
export function outcomeText(outcome, reason = '') {
	switch (outcome) {
		case 'registered':
			return t('integriq', 'The webhook is registered at the provider.')
		case 'kept':
			return t(
				'integriq',
				'The webhook was already registered and is unchanged.',
			)
		case 'refreshed':
			return t(
				'integriq',
				'The webhook was inactive at the provider and is active again.',
			)
		case 'removed':
		case 'absent':
			return t(
				'integriq',
				'The source or its flow is switched off, so no webhook is registered.',
			)
		case 'not-configured':
			return t('integriq', 'This source declares no webhook.')
		case 'no-secret':
			return t(
				'integriq',
				'The webhook secret could not be read from its credential.',
			)
		case 'no-hook-url':
			return t(
				'integriq',
				'The flow of this webhook has no webhook trigger to register.',
			)
		default:
			return t('integriq', 'The webhook was not registered: {reason}', {
				reason,
			})
	}
}
