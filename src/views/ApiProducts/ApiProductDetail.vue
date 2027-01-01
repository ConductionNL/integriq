<!-- SPDX-License-Identifier: EUPL-1.2 -->
<!-- SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl> -->

<!--
  ApiProductDetail — a single api_product's detail (manifest `type: custom`,
  `component: ApiProductDetail`, route `/products/:id`): endpoint picker,
  named-tier editor, gateway analytics panel, and pending subscriptions with
  approve/reject actions. A generic OR CRUD detail page can't express any of
  these, so this mirrors ApprovalDetail's shape (plain axios calls, no store,
  no inline NcModal — everything happens on the page body).

  Backend contract: the product itself is a plain OR object
  (GET/PATCH /api/objects/integriq/api_product/{id}); Endpoints are
  listed from /api/objects/integriq/endpoint (mirrors
  AddEndpointRuleModal's endpoint-picker pattern); subscriptions are listed
  from /api/objects/integriq/api_product_subscription filtered by
  product; approve/reject/analytics are the bespoke, two-layer-authorized
  ProductSubscriptionsController routes.

  @spec openspec/specs/api-product-gateway/spec.md#requirement-api-products-management-ui-req-apg-002
  @spec openspec/specs/api-product-gateway/spec.md#requirement-gateway-analytics-per-api-product-req-apg-007
-->
<template>
	<div class="apiProductDetail">
		<NcButton variant="tertiary" class="apiProductDetail__back" @click="goBack">
			{{ t('integriq', 'Back to API Products') }}
		</NcButton>

		<NcLoadingIcon v-if="loading" :size="32" class="apiProductDetail__loading" />

		<div v-else-if="product" class="apiProductDetail__body">
			<div class="apiProductDetail__meta">
				<h2>{{ product.name }}</h2>
				<span
					class="apiProductDetail__badge"
					:class="`apiProductDetail__badge--${product.status}`">
					{{ product.status }}
				</span>
			</div>
			<p
				v-if="product.status === 'deprecated'"
				class="apiProductDetail__sunsetNotice">
				{{
					t('integriq', 'Deprecated, sunset {date}', {
						date: product.sunsetDate || '—',
					})
				}}
			</p>

			<!-- Endpoint picker: a registered widget the declared detail page mounts too -->
			<ApiProductEndpointsWidget
				class="apiProductDetail__section"
				:productId="String(productId || '')" />

			<!-- Tier editor: a registered widget the declared detail page mounts too -->
			<ApiProductTiersWidget
				class="apiProductDetail__section"
				:productId="String(productId || '')" />

			<!-- Event channels: a registered widget the declared detail page mounts too -->
			<ApiProductChannelsWidget
				class="apiProductDetail__section"
				:productId="String(productId || '')" />

			<!-- Analytics panel: a registered widget the declared detail page mounts too -->
			<ApiProductAnalyticsWidget
				class="apiProductDetail__section"
				:productId="String(productId || '')" />

			<!-- API design rules (gateway-api-design-rules-check) -->
			<ApiDesignFindingsPanel
				class="apiProductDetail__section"
				:productId="String(productId)" />

			<!-- Subscriptions: a registered widget the declared detail page mounts too -->
			<ApiProductSubscriptionsWidget
				class="apiProductDetail__section"
				:productId="String(productId || '')" />

			<ProductChangeNotices
				:productId="productId"
				class="apiProductDetail__section" />
		</div>

		<NcEmptyContent
			v-else
			:name="t('integriq', 'API product not found')"
			:description="t('integriq', 'It may have been removed.')">
			<template #icon>
				<AlertCircleOutline :size="48" />
			</template>
		</NcEmptyContent>
	</div>
</template>

<script>
import axios from '@nextcloud/axios'
import { translate as t } from '@nextcloud/l10n'
import { generateUrl } from '@nextcloud/router'
import { NcButton, NcEmptyContent, NcLoadingIcon } from '@nextcloud/vue'
import AlertCircleOutline from 'vue-material-design-icons/AlertCircleOutline.vue'
import ApiDesignFindingsPanel from '../../components/ApiDesignFindingsPanel.vue'
import ApiProductAnalyticsWidget from './ApiProductAnalyticsWidget.vue'
import ApiProductChannelsWidget from './ApiProductChannelsWidget.vue'
import ApiProductEndpointsWidget from './ApiProductEndpointsWidget.vue'
import ApiProductSubscriptionsWidget from './ApiProductSubscriptionsWidget.vue'
import ApiProductTiersWidget from './ApiProductTiersWidget.vue'
import ProductChangeNotices from './ProductChangeNotices.vue'

let uidCounter = 0

export default {
	name: 'ApiProductDetail',

	components: {
		ApiDesignFindingsPanel,
		ApiProductAnalyticsWidget,
		ApiProductChannelsWidget,
		ApiProductEndpointsWidget,
		ApiProductSubscriptionsWidget,
		ApiProductTiersWidget,
		NcButton,
		NcEmptyContent,
		NcLoadingIcon,
		AlertCircleOutline,
		ProductChangeNotices,
	},

	data() {
		return {
			uid: ++uidCounter,
			product: null,
			loading: false,
		}
	},

	computed: {
		/** @spec openspec/specs/api-product-gateway/spec.md#requirement-api-products-management-ui-req-apg-002 */
		productId() {
			return this.$route?.params?.id
		},
	},

	/**
	 * Loads the product and its four panels. Each load is independent so one
	 * failing panel (analytics is admin-only, for instance) leaves the rest of
	 * the page usable rather than blanking the whole detail view.
	 *
	 * @return {void}
	 * @spec openspec/specs/api-product-gateway/spec.md#requirement-api-products-management-ui-req-apg-002
	 */
	mounted() {
		this.load()
	},

	methods: {
		t,
		/** @spec openspec/specs/api-product-gateway/spec.md#requirement-api-products-management-ui-req-apg-002 */
		goBack() {
			this.$router.push('/products')
		},

		/** @spec openspec/specs/api-product-gateway/spec.md#requirement-api-product-groups-endpoints-into-a-named-versioned-bundle-req-apg-001 */
		async load() {
			this.loading = true
			try {
				const res = await axios.get(
					generateUrl(
						`/apps/openregister/api/objects/integriq/api_product/${this.productId}`,
					),
				)
				this.product = res.data
			} catch (err) {
				this.product = null
			} finally {
				this.loading = false
			}
		},
	},
}
</script>

<style scoped>
.apiProductDetail {
	padding: 20px;
	max-width: 900px;
}

.apiProductDetail__back {
	margin-bottom: 16px;
}

.apiProductDetail__meta {
	display: flex;
	gap: 12px;
	align-items: center;
	margin-bottom: 8px;
}

.apiProductDetail__badge {
	padding: 2px 10px;
	border-radius: var(--border-radius-pill);
	background: var(--color-background-dark);
	font-weight: 600;
}

.apiProductDetail__badge--deprecated {
	background: var(--color-warning, #e9a13b);
	color: var(--color-primary-text);
}

.apiProductDetail__badge--active {
	background: var(--color-success, #46ba61);
	color: var(--color-primary-text);
}

.apiProductDetail__sunsetNotice {
	color: var(--color-warning, #e9a13b);
	margin-bottom: 16px;
}

.apiProductDetail__section {
	margin-bottom: 28px;
}

.apiProductDetail__list {
	list-style: none;
	padding: 0;
	margin: 0 0 12px;
}

.apiProductDetail__list li {
	display: flex;
	align-items: center;
	gap: 8px;
	padding: 4px 0;
}

.apiProductDetail__empty {
	color: var(--color-text-maxcontrast);
}

.apiProductDetail__table {
	width: 100%;
	border-collapse: collapse;
	margin-bottom: 12px;
}

.apiProductDetail__table th,
.apiProductDetail__table td {
	text-align: start;
	padding: 6px 8px;
	border-bottom: 1px solid var(--color-border);
}

.apiProductDetail__tierForm {
	display: flex;
	flex-wrap: wrap;
	gap: 8px 16px;
	align-items: center;
}

.apiProductDetail__tierForm input[type='text'],
.apiProductDetail__tierForm input[type='number'] {
	padding: 6px 8px;
	background: var(--color-main-background);
	color: var(--color-main-text);
	border: 1px solid var(--color-border);
	border-radius: var(--border-radius);
}

.apiProductDetail__table {
	border-collapse: collapse;
	width: 100%;
}

.apiProductDetail__table th,
.apiProductDetail__table td {
	padding: 4px 12px 4px 0;
	text-align: start;
	border-bottom: 1px solid var(--color-border);
}

.apiProductDetail__table thead th {
	color: var(--color-text-maxcontrast);
}

.apiProductDetail__table tbody th {
	font-weight: normal;
}

.apiProductDetail__loading {
	margin: 32px auto;
}

.apiProductDetail__error {
	color: var(--color-error-text);
}

.apiProductDetail__hint {
	color: var(--color-text-maxcontrast);
}
</style>
