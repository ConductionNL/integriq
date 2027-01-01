// SPDX-License-Identifier: EUPL-1.2
// Copyright (C) 2026 Conduction B.V.

import { translate as t } from '@nextcloud/l10n'

/**
 * The value of a detail page's section context: the injected ref's `value`,
 * or the plain object when a test or a host provides one directly.
 *
 * @param {object|null} ctx The injected `cnSectionContext`.
 * @return {object} The context value, or an empty object.
 * @spec openspec/specs/api-product-gateway/spec.md#requirement-api-products-management-ui-req-apg-002
 */
export function sectionValue(ctx) {
	if (!ctx) return {}
	const value = ctx.value !== undefined ? ctx.value : ctx
	return value || {}
}

/**
 * The id of the object a detail page section is about: the context's
 * `objectId`, else the loaded object's `@self.id`, `uuid` or `id`.
 *
 * @param {object|null} ctx The injected `cnSectionContext`.
 * @return {string} The id, or an empty string when there is none.
 * @spec openspec/specs/api-product-gateway/spec.md#requirement-api-products-management-ui-req-apg-002
 */
export function sectionObjectId(ctx) {
	const value = sectionValue(ctx)
	const object = value.object || {}
	const candidates = [value.objectId, object['@self']?.id, object.uuid, object.id]
	return String(candidates.find(Boolean) || '')
}

/**
 * Shared wiring of the API product detail page's body sections: the
 * `productId` prop, the injected section context, `resolvedId` (the prop when
 * set, else the context's object id) and `t` for the template. A component
 * using it reloads by watching `resolvedId`.
 *
 * @spec openspec/specs/api-product-gateway/spec.md#requirement-api-products-management-ui-req-apg-002
 */
export default {
	inject: {
		cnSectionContext: {
			from: 'cnSectionContext',
			default: () => ({ value: { objectId: null, object: null } }),
		},
	},

	props: {
		/**
		 * The API product's id. When empty, the id comes from the detail page's section context.
		 */
		productId: {
			type: String,
			default: '',
		},
	},

	computed: {
		/**
		 * The product id from the prop, else from the section context.
		 *
		 * @return {string}
		 * @spec openspec/specs/api-product-gateway/spec.md#requirement-api-products-management-ui-req-apg-002
		 */
		resolvedId() {
			return this.productId
				? String(this.productId)
				: sectionObjectId(this.cnSectionContext)
		},
	},

	methods: {
		t,
	},
}
