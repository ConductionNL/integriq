// SPDX-License-Identifier: EUPL-1.2
// Copyright (C) 2026 Conduction B.V.
//
// What "Route again" says about one message's outcome, for the row action's
// toast and the bulk dialog's per-message list.
//
// @spec openspec/changes/messaging-intake-routing-rules/specs/intake-channels/spec.md#requirement-a-held-message-is-routed-again-on-request-with-its-files-req-ire-003

import { translate as t } from '@nextcloud/l10n'

/** The statuses a message can be routed again from. */
export const ROUTABLE_STATUSES = ['held', 'failed']

/**
 * Whether a message can be routed again.
 *
 * @param {object|null} message The `intake_message`.
 * @return {boolean} True for a held or failed message.
 * @spec openspec/changes/messaging-intake-routing-rules/specs/intake-channels/spec.md#requirement-a-held-message-is-routed-again-on-request-with-its-files-req-ire-003
 */
export function isRoutable(message) {
	return ROUTABLE_STATUSES.includes(message?.status)
}

/**
 * The sentence for a routed message, naming the target when it has one.
 *
 * @param {object} outcome `{ruleName, targetRef}` of a routed message.
 * @return {string} What to say.
 */
function routedText(outcome) {
	const rule = outcome.ruleName || ''
	if (outcome.targetRef) {
		return t('integriq', 'Routed by "{rule}" to {target}', {
			rule,
			target: outcome.targetRef,
		})
	}
	return t('integriq', 'Routed by "{rule}"', { rule })
}

/**
 * The sentence for a message that stays where it was.
 *
 * @param {object|undefined} outcome `{status, reason}` of the message.
 * @return {string} What to say.
 */
function stillText(outcome) {
	return t('integriq', 'Still {status}: {reason}', {
		status: outcome?.status || 'held',
		reason: outcome?.reason || t('integriq', 'No reason given'),
	})
}

/**
 * One outcome as a sentence.
 *
 * @param {object} outcome `{status, ruleName, targetRef, reason}` or `{error}`.
 * @return {{routed: boolean, text: string}} Whether it was routed, and what to say.
 * @spec openspec/changes/messaging-intake-routing-rules/specs/intake-channels/spec.md#requirement-a-held-message-is-routed-again-on-request-with-its-files-req-ire-003
 */
export function describeOutcome(outcome) {
	if (outcome && typeof outcome.error === 'string' && outcome.error !== '') {
		return { routed: false, text: outcome.error }
	}

	if (outcome?.status === 'routed') {
		return { routed: true, text: routedText(outcome) }
	}

	return { routed: false, text: stillText(outcome) }
}
