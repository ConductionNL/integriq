// SPDX-License-Identifier: EUPL-1.2
// Copyright (C) 2026 Conduction B.V.

/**
 * Reads and decisions for an API product's subscriptions, kept apart from
 * ApiProductSubscriptionsWidget so the widget only holds its state and toasts.
 *
 * @spec openspec/specs/api-product-gateway/spec.md#requirement-subscription-approval-gate-reuses-the-hitl-approvalservice-req-apg-004
 */

import axios from '@nextcloud/axios'
import { generateUrl } from '@nextcloud/router'

/**
 * The rows of a list response: `results` of a paged response, or a plain array.
 *
 * @param {object|Array|null} data The response body.
 * @return {Array<object>} The rows, or an empty list for any other shape.
 * @spec openspec/specs/api-product-gateway/spec.md#requirement-subscription-approval-gate-reuses-the-hitl-approvalservice-req-apg-004
 */
export function rowsOf(data) {
	if (Array.isArray(data?.results)) return data.results
	return Array.isArray(data) ? data : []
}

/**
 * The subscriptions of one product; a failed read gives an empty list.
 *
 * @param {string} productId The product's id.
 * @return {Promise<Array<object>>}
 * @spec openspec/specs/api-product-gateway/spec.md#requirement-subscription-approval-gate-reuses-the-hitl-approvalservice-req-apg-004
 */
export async function listSubscriptions(productId) {
	try {
		const res = await axios.get(
			generateUrl(
				'/apps/openregister/api/objects/integriq/api_product_subscription',
			),
			// `product` is a property filter; `_limit` is a control parameter and needs the underscore.
			{ params: { product: productId, _limit: 100 } },
		)
		return rowsOf(res.data)
	} catch {
		return []
	}
}

/**
 * Approve or reject one subscription through the approval gate. A rejection
 * carries its comment; an approval posts no body.
 *
 * @param {{id: (string|number|undefined), uuid: (string|undefined)}} sub The subscription row.
 * @param {{verb: ('approve'|'reject'), comment: (string|undefined)}} action What to do.
 * @return {Promise<void>} Rejects with the request's error.
 * @spec openspec/specs/api-product-gateway/spec.md#requirement-subscription-approval-gate-reuses-the-hitl-approvalservice-req-apg-004
 */
export async function decideSubscription(sub, action) {
	const url = generateUrl(
		`/apps/integriq/api/products/subscriptions/${sub.id || sub.uuid}/${action.verb}`,
	)
	if (action.comment === undefined) {
		await axios.post(url)
		return
	}
	await axios.post(url, { comment: action.comment })
}

/**
 * The `: <detail>` suffix of a failure toast: the server's error, else the
 * transport message, else nothing.
 *
 * @param {object|Error} err The caught error.
 * @return {string}
 * @spec openspec/specs/api-product-gateway/spec.md#requirement-subscription-approval-gate-reuses-the-hitl-approvalservice-req-apg-004
 */
export function failureSuffix(err) {
	const detail = err?.response?.data?.error || err?.message || ''
	return detail ? `: ${detail}` : ''
}
