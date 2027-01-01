<!--
  SPDX-FileCopyrightText: 2026 Conduction B.V.
  SPDX-License-Identifier: EUPL-1.2

  The endpoints an API product bundles: the attached ones with Remove, and a
  picker that adds existing endpoints. Each change PATCHes the product's
  `endpoints` array in OpenRegister, whose object rights decide who may edit.
  A registered widget, so the declared product detail page mounts it; it
  reads the product id from the page's section context.

  @spec openspec/specs/api-product-gateway/spec.md#requirement-api-products-management-ui-req-apg-002
-->
<template>
	<section class="apiProductEndpoints" data-testid="api-product-endpoints">
		<h3>{{ t('integriq', 'Endpoints') }}</h3>
		<ul class="apiProductEndpoints__list">
			<li v-for="id in productEndpoints" :key="id">
				{{ endpointLabel(id) }}
				<NcButton
					variant="tertiary"
					:aria-label="t('integriq', 'Remove endpoint')"
					@click="removeEndpoint(id)">
					{{ t('integriq', 'Remove') }}
				</NcButton>
			</li>
			<li
				v-if="productEndpoints.length === 0"
				class="apiProductEndpoints__empty">
				{{ t('integriq', 'No endpoints attached yet.') }}
			</li>
		</ul>
		<label :for="'apiProductEndpoints-select-' + uid">
			{{ t('integriq', 'Add endpoints') }}
		</label>
		<NcSelect
			:id="'apiProductEndpoints-select-' + uid"
			v-model="selectedEndpoints"
			:inputId="'apiProductEndpoints-select-input-' + uid"
			:inputLabel="t('integriq', 'Add endpoints')"
			:aria-label-combobox="t('integriq', 'Add endpoints')"
			:options="availableEndpointOptions"
			:loading="loadingEndpoints"
			:multiple="true"
			:clearable="true"
			:placeholder="t('integriq', 'Pick one or more endpoints')" />
		<NcButton
			variant="primary"
			:disabled="selectedEndpoints.length === 0 || saving"
			@click="addSelectedEndpoints">
			{{ t('integriq', 'Add') }}
		</NcButton>
	</section>
</template>

<script>
import axios from '@nextcloud/axios'
import { showError, showSuccess } from '@nextcloud/dialogs'
import { translatePlural as n, translate as t } from '@nextcloud/l10n'
import { generateUrl } from '@nextcloud/router'
import { NcButton, NcSelect } from '@nextcloud/vue'

let uidCounter = 0

export default {
	name: 'ApiProductEndpointsWidget',

	components: { NcButton, NcSelect },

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

	data() {
		return {
			uid: ++uidCounter,
			product: null,
			endpoints: [],
			loadingEndpoints: false,
			selectedEndpoints: [],
			saving: false,
		}
	},

	computed: {
		/**
		 * The product id from the prop, else from the section context.
		 *
		 * @return {string}
		 * @spec openspec/specs/api-product-gateway/spec.md#requirement-api-products-management-ui-req-apg-002
		 */
		resolvedId() {
			if (this.productId) return String(this.productId)
			const ctx = this.cnSectionContext
			const value = ctx && ctx.value !== undefined ? ctx.value : ctx
			const product = (value && value.object) || {}
			return String(
				(value && value.objectId)
					|| product['@self']?.id
					|| product.uuid
					|| product.id
					|| '',
			)
		},

		/**
		 * The ids of the endpoints attached to the product.
		 *
		 * @return {Array<string|number>}
		 * @spec openspec/specs/api-product-gateway/spec.md#requirement-api-product-groups-endpoints-into-a-named-versioned-bundle-req-apg-001
		 */
		productEndpoints() {
			return Array.isArray(this.product?.endpoints)
				? this.product.endpoints
				: []
		},

		/**
		 * The endpoints that can still be added: every loaded endpoint not attached yet.
		 *
		 * @return {Array<{id: string, label: string}>}
		 * @spec openspec/specs/api-product-gateway/spec.md#requirement-api-products-management-ui-req-apg-002
		 */
		availableEndpointOptions() {
			const attached = new Set(this.productEndpoints.map(String))
			return this.endpoints
				.filter((e) => !attached.has(String(e.id || e.uuid)))
				.map((e) => ({
					id: String(e.id || e.uuid),
					label: e.name || e.endpoint || e.id,
				}))
		},
	},

	watch: {
		resolvedId: {
			immediate: true,
			handler(id) {
				if (id) {
					this.loadProduct()
					this.loadEndpoints()
				}
			},
		},
	},

	methods: {
		t,

		/**
		 * Resolve an attached endpoint reference to its name or path, else the raw id.
		 *
		 * @param {string|number} id Endpoint id or uuid as stored on the product.
		 * @return {string|number}
		 */
		endpointLabel(id) {
			const match = this.endpoints.find(
				(e) => String(e.id || e.uuid) === String(id),
			)
			return match ? match.name || match.endpoint || id : id
		},

		/**
		 * Load the product, for its attached endpoints.
		 *
		 * @return {Promise<void>}
		 */
		async loadProduct() {
			try {
				const res = await axios.get(
					generateUrl(
						`/apps/openregister/api/objects/integriq/api_product/${encodeURIComponent(this.resolvedId)}`,
					),
				)
				this.product = res.data
			} catch {
				this.product = null
			}
		},

		/**
		 * Load the endpoints the picker offers.
		 *
		 * @return {Promise<void>}
		 */
		async loadEndpoints() {
			this.loadingEndpoints = true
			try {
				const res = await axios.get(
					generateUrl('/apps/openregister/api/objects/integriq/endpoint'),
					// `_limit`, not `limit`: an unprefixed parameter is a property filter.
					{ params: { _limit: 500 } },
				)
				const data = res.data
				this.endpoints = Array.isArray(data?.results)
					? data.results
					: Array.isArray(data)
						? data
						: []
			} catch {
				this.endpoints = []
			} finally {
				this.loadingEndpoints = false
			}
		},

		/**
		 * PATCH the product's endpoints and reload it; a failure shows a toast.
		 *
		 * @param {Array<string|number>} ids The new list of endpoint ids.
		 * @return {Promise<boolean>} Whether the save succeeded.
		 * @spec openspec/specs/api-product-gateway/spec.md#requirement-api-product-groups-endpoints-into-a-named-versioned-bundle-req-apg-001
		 */
		async saveEndpoints(ids) {
			this.saving = true
			try {
				await axios.patch(
					generateUrl(
						`/apps/openregister/api/objects/integriq/api_product/${encodeURIComponent(this.resolvedId)}`,
					),
					{ endpoints: ids },
				)
				await this.loadProduct()
				return true
			} catch (err) {
				const detail = err?.response?.data?.message || err?.message || ''
				showError(
					t('integriq', 'Failed to update API product')
						+ (detail ? `: ${detail}` : ''),
				)
				return false
			} finally {
				this.saving = false
			}
		},

		/**
		 * Attach the picked endpoints to the product.
		 *
		 * @return {Promise<void>}
		 * @spec openspec/specs/api-product-gateway/spec.md#requirement-api-products-management-ui-req-apg-002
		 */
		async addSelectedEndpoints() {
			const merged = Array.from(
				new Set([
					...this.productEndpoints,
					...this.selectedEndpoints.map((e) => e.id),
				]),
			)
			const added = this.selectedEndpoints.length
			if (await this.saveEndpoints(merged)) {
				this.selectedEndpoints = []
				showSuccess(
					n('integriq', '%n endpoint added', '%n endpoints added', added),
				)
			}
		},

		/**
		 * Detach one endpoint from the product.
		 *
		 * @param {string|number} id Endpoint id or uuid; compared as a string.
		 * @return {Promise<void>}
		 * @spec openspec/specs/api-product-gateway/spec.md#requirement-api-products-management-ui-req-apg-002
		 */
		async removeEndpoint(id) {
			await this.saveEndpoints(
				this.productEndpoints.filter((e) => String(e) !== String(id)),
			)
		},
	},
}
</script>

<style scoped>
.apiProductEndpoints__list {
	list-style: none;
	padding: 0;
	margin: 0 0 12px;
}

.apiProductEndpoints__list li {
	display: flex;
	align-items: center;
	gap: 8px;
	padding: 4px 0;
}

.apiProductEndpoints__empty {
	color: var(--color-text-maxcontrast);
}
</style>
