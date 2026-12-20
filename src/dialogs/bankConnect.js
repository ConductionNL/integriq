// SPDX-License-Identifier: EUPL-1.2
// Copyright (C) 2026 Conduction B.V.

/**
 * Helpers for "Connect a bank account" (psd2-ais-bank-feed-connector).
 *
 * @spec openspec/specs/psd2-ais-bank-feed-connector/spec.md#requirement-redirect-based-sca-consent-flow-req-002
 */

const RETURN_PARAMS = ['connectionId', 'consent', 'ref']
const PENDING_KEY = 'integriq.bankConnect.pending'

/**
 * The address the bank sends the browser back to: this page, without the
 * parameters an earlier return left on it.
 *
 * @param {string} href the current page address
 * @return {string} the return address
 * @spec openspec/specs/psd2-ais-bank-feed-connector/spec.md#scenario-connect-returns-a-bank-sca-redirect-url
 */
export function returnUrl(href) {
	const url = new URL(href)
	RETURN_PARAMS.forEach((name) => url.searchParams.delete(name))
	url.hash = ''
	return url.toString()
}

/**
 * The connection a bank return names, or null when this page was not
 * reached from the bank.
 *
 * @param {string} search the page's query string
 * @return {string|null} the connection id
 * @spec openspec/specs/psd2-ais-bank-feed-connector/spec.md#scenario-callback-finalises-consent-and-stores-only-the-reference
 */
export function consentReturn(search) {
	const params = new URLSearchParams(search)
	const connectionId = params.get('connectionId')
	if (params.get('consent') !== 'granted' || !connectionId) {
		return null
	}
	return connectionId
}

/**
 * The PSD2 sources as select options; a source is addressed by its uuid.
 *
 * @param {object} data an OpenRegister list response
 * @return {Array<{id: string, label: string}>} the options
 * @spec openspec/specs/psd2-ais-bank-feed-connector/spec.md#requirement-aggregator-provider-abstraction-with-log-and-generic-rest-bindings-req-001
 */
export function psd2SourceOptions(data) {
	const list = Array.isArray(data?.results) ? data.results : []
	return list
		.filter((item) => item?.type === 'psd2' && item?.isEnabled !== false)
		.map((item) => ({
			id: String(item['@self']?.id || item.uuid || item.id),
			label: item.name || item.title || String(item['@self']?.id || item.id),
		}))
}

/**
 * The message an API error carries, or the fallback.
 *
 * @param {object} error an axios error
 * @param {string} fallback text when the answer carries none
 * @return {string} the message
 * @spec openspec/specs/psd2-ais-bank-feed-connector/spec.md#requirement-redirect-based-sca-consent-flow-req-002
 */
export function errorText(error, fallback) {
	const data = error?.response?.data
	if (data?.message) {
		return data.message
	}
	if (
		typeof data?.error === 'string'
		&& data.error !== ''
		&& data.error !== 'missing_parameters'
	) {
		return data.error
	}
	return fallback
}

/**
 * Remember that this browser went to the bank, so the page it comes back to
 * knows a `ref` parameter is the bank's answer.
 *
 * @param {Storage} storage session storage
 * @param {string} connectionId the pending connection
 * @return {void}
 * @spec openspec/specs/psd2-ais-bank-feed-connector/spec.md#scenario-connect-returns-a-bank-sca-redirect-url
 */
export function markPending(storage, connectionId) {
	try {
		storage.setItem(PENDING_KEY, connectionId)
	} catch {
		// Without storage the return still works through the callback address.
	}
}

/**
 * Where to send the browser when the bank returned it here with a consent
 * reference: integriq's callback, which checks the reference against the
 * pending connection and comes back with `connectionId`. Null when this
 * browser started no connection, or the address carries no reference.
 *
 * @param {string} search the page's query string
 * @param {Storage} storage session storage
 * @param {string} callbackUrl the callback route
 * @return {string|null} the address to go to
 * @spec openspec/specs/psd2-ais-bank-feed-connector/spec.md#scenario-callback-finalises-consent-and-stores-only-the-reference
 */
export function bankReturnTarget(search, storage, callbackUrl) {
	const ref = new URLSearchParams(search).get('ref')
	if (!ref) {
		return null
	}
	let pending
	try {
		pending = storage.getItem(PENDING_KEY)
		storage.removeItem(PENDING_KEY)
	} catch {
		pending = null
	}
	if (!pending) {
		return null
	}
	return callbackUrl + '?ref=' + encodeURIComponent(ref)
}
