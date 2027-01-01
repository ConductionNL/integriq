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
import { showSuccess } from '@nextcloud/dialogs'
import { translatePlural as n, translate as t } from '@nextcloud/l10n'
import { NcButton, NcSelect } from '@nextcloud/vue'
import productRecord, { listEndpoints } from '../../mixins/productRecord.js'
import productSection from '../../mixins/productSection.js'

let uidCounter = 0

export default {
	name: 'ApiProductEndpointsWidget',

	components: { NcButton, NcSelect },

	mixins: [productSection, productRecord],

	data() {
		return {
			uid: ++uidCounter,
			endpoints: [],
			loadingEndpoints: false,
			selectedEndpoints: [],
		}
	},

	computed: {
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
		resolvedId: { immediate: true, handler: 'loadEndpointsFor' },
	},

	methods: {
		/**
		 * Resolve an attached endpoint reference to its name or path, else the raw id.
		 *
		 * @param {string|number} id Endpoint id or uuid as stored on the product.
		 * @return {string|number}
		 * @spec openspec/specs/api-product-gateway/spec.md#requirement-api-products-management-ui-req-apg-002
		 */
		endpointLabel(id) {
			const match = this.endpoints.find(
				(e) => String(e.id || e.uuid) === String(id),
			)
			return match ? match.name || match.endpoint || id : id
		},

		/**
		 * Load the endpoint list once the product id is known.
		 *
		 * @param {string} id The resolved product id.
		 * @return {void}
		 * @spec openspec/specs/api-product-gateway/spec.md#requirement-api-products-management-ui-req-apg-002
		 */
		loadEndpointsFor(id) {
			if (id) this.loadEndpoints()
		},

		/**
		 * Load the endpoints the picker offers.
		 *
		 * @return {Promise<void>}
		 * @spec openspec/specs/api-product-gateway/spec.md#requirement-api-products-management-ui-req-apg-002
		 */
		async loadEndpoints() {
			this.loadingEndpoints = true
			this.endpoints = await listEndpoints()
			this.loadingEndpoints = false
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
			if (await this.saveProductField('endpoints', merged)) {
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
			await this.saveProductField(
				'endpoints',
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
