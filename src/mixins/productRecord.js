// SPDX-License-Identifier: EUPL-1.2
// Copyright (C) 2026 Conduction B.V.

import axios from '@nextcloud/axios'
import { showError } from '@nextcloud/dialogs'
import { translate as t } from '@nextcloud/l10n'
import { generateUrl } from '@nextcloud/router'
import { rowsOf } from '../views/ApiProducts/productSubscriptions.js'

/**
 * The OpenRegister object URL of one API product.
 *
 * @param {string} id The product's id.
 * @return {string}
 * @spec openspec/specs/api-product-gateway/spec.md#requirement-api-product-groups-endpoints-into-a-named-versioned-bundle-req-apg-001
 */
export function productUrl(id) {
	return generateUrl(
		`/apps/openregister/api/objects/integriq/api_product/${encodeURIComponent(id)}`,
	)
}

/**
 * The toast text for a product update that failed: the server's message, else
 * the transport message, after a fixed lead.
 *
 * @param {object|Error} err The caught error.
 * @return {string}
 * @spec openspec/specs/api-product-gateway/spec.md#requirement-api-product-groups-endpoints-into-a-named-versioned-bundle-req-apg-001
 */
export function updateFailureMessage(err) {
	const detail = err?.response?.data?.message || err?.message || ''
	return (
		t('integriq', 'Failed to update API product') + (detail ? `: ${detail}` : '')
	)
}

/**
 * The endpoints an API product can bundle; a failed read gives an empty list.
 *
 * @return {Promise<Array<object>>}
 * @spec openspec/specs/api-product-gateway/spec.md#requirement-api-products-management-ui-req-apg-002
 */
export async function listEndpoints() {
	try {
		const res = await axios.get(
			generateUrl('/apps/openregister/api/objects/integriq/endpoint'),
			// `_limit`, not `limit`: an unprefixed parameter is a property filter.
			{ params: { _limit: 500 } },
		)
		return rowsOf(res.data)
	} catch {
		return []
	}
}

/**
 * Shared record handling of the API product detail page's editing sections:
 * the loaded `product`, a `saving` flag, `loadProduct()` and
 * `saveProductField(field, value)`, which PATCHes one field and reloads. It
 * loads the product whenever `resolvedId` is set or changes.
 * Use it together with the productSection mixin, which supplies `resolvedId`.
 *
 * @spec openspec/specs/api-product-gateway/spec.md#requirement-api-product-groups-endpoints-into-a-named-versioned-bundle-req-apg-001
 */
export default {
	data() {
		return {
			product: null,
			saving: false,
		}
	},

	watch: {
		resolvedId: {
			immediate: true,
			handler: 'loadProductFor',
		},
	},

	methods: {
		/**
		 * Load the product once its id is known, and again when it changes.
		 *
		 * @param {string} id The resolved product id.
		 * @return {void}
		 * @spec openspec/specs/api-product-gateway/spec.md#requirement-api-product-groups-endpoints-into-a-named-versioned-bundle-req-apg-001
		 */
		loadProductFor(id) {
			if (id) this.loadProduct()
		},

		/**
		 * Load the product; a failure leaves it empty.
		 *
		 * @return {Promise<void>}
		 * @spec openspec/specs/api-product-gateway/spec.md#requirement-api-product-groups-endpoints-into-a-named-versioned-bundle-req-apg-001
		 */
		async loadProduct() {
			try {
				const res = await axios.get(productUrl(this.resolvedId))
				this.product = res.data
			} catch {
				this.product = null
			}
		},

		/**
		 * PATCH one field of the product and reload it; a failure shows a toast.
		 *
		 * @param {string} field The property, for example `endpoints` or `tiers`.
		 * @param {Array|object|string} value Its new value.
		 * @return {Promise<boolean>} Whether the save succeeded.
		 * @spec openspec/specs/api-product-gateway/spec.md#requirement-api-product-groups-endpoints-into-a-named-versioned-bundle-req-apg-001
		 */
		async saveProductField(field, value) {
			this.saving = true
			try {
				await axios.patch(productUrl(this.resolvedId), { [field]: value })
				await this.loadProduct()
				return true
			} catch (err) {
				showError(updateFailureMessage(err))
				return false
			} finally {
				this.saving = false
			}
		},
	},
}
