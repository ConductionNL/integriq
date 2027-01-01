<!--
  SPDX-FileCopyrightText: 2026 Conduction B.V.
  SPDX-License-Identifier: EUPL-1.2

  The analytics of one API product: request count, error rate and p50/p95/p99
  latency from GET /api/products/{id}/analytics, split per consumer and per
  endpoint. A registered widget, so the declared product detail page mounts it;
  it reads the product id from the page's section context.

  @spec openspec/specs/api-product-gateway/spec.md#requirement-gateway-analytics-per-api-product-req-apg-007
-->
<template>
	<section class="apiProductAnalytics" data-testid="api-product-analytics">
		<h3>{{ t('integriq', 'Analytics') }}</h3>
		<NcLoadingIcon v-if="loadingAnalytics" :size="24" />
		<dl
			v-else-if="analytics"
			class="apiProductAnalytics__fields"
			data-testid="analytics-summary">
			<dt>{{ t('integriq', 'Requests') }}</dt>
			<dd>{{ analytics.requestCount }}</dd>
			<dt>{{ t('integriq', 'Error rate') }}</dt>
			<dd>{{ formatPercent(analytics.errorRate) }}</dd>
			<dt>{{ t('integriq', 'p50 latency') }}</dt>
			<dd>
				{{ formatMs(analytics.latency && analytics.latency.p50) }}
			</dd>
			<dt>{{ t('integriq', 'p95 latency') }}</dt>
			<dd>
				{{ formatMs(analytics.latency && analytics.latency.p95) }}
			</dd>
			<dt>{{ t('integriq', 'p99 latency') }}</dt>
			<dd>
				{{ formatMs(analytics.latency && analytics.latency.p99) }}
			</dd>
		</dl>
		<!-- @spec openspec/changes/archive/2026-11-24-gateway-usage-per-consumer-and-endpoint/specs/api-product-gateway/spec.md#requirement-product-usage-is-split-per-consumer-and-per-endpoint-req-apgu-001 -->
		<template v-if="analytics && !loadingAnalytics">
			<div
				v-for="split in analyticsSplits"
				:key="split.key"
				class="apiProductAnalytics__usage"
				:data-testid="`analytics-${split.key}`">
				<h4>{{ split.title }}</h4>
				<p
					v-if="split.entries.length === 0"
					class="apiProductAnalytics__empty">
					{{ t('integriq', 'No traffic in this period.') }}
				</p>
				<table v-else class="apiProductAnalytics__table">
					<thead>
						<tr>
							<th scope="col">
								{{ split.column }}
							</th>
							<th scope="col">
								{{ t('integriq', 'Requests') }}
							</th>
							<th scope="col">
								{{ t('integriq', 'Error rate') }}
							</th>
							<th scope="col">
								{{ t('integriq', 'p50 latency') }}
							</th>
							<th scope="col">
								{{ t('integriq', 'p95 latency') }}
							</th>
							<th scope="col">
								{{ t('integriq', 'p99 latency') }}
							</th>
						</tr>
					</thead>
					<tbody>
						<tr
							v-for="(entry, index) in split.entries"
							:key="`${split.key}-${index}`">
							<th scope="row">
								{{ entryLabel(entry, split.key) }}
							</th>
							<td>{{ entry.requestCount }}</td>
							<td>{{ formatPercent(entry.errorRate) }}</td>
							<td>
								{{ formatMs(entry.latency && entry.latency.p50) }}
							</td>
							<td>
								{{ formatMs(entry.latency && entry.latency.p95) }}
							</td>
							<td>
								{{ formatMs(entry.latency && entry.latency.p99) }}
							</td>
						</tr>
					</tbody>
				</table>
			</div>
		</template>
	</section>
</template>

<script>
import axios from '@nextcloud/axios'
import { translate as t } from '@nextcloud/l10n'
import { generateUrl } from '@nextcloud/router'
import { NcLoadingIcon } from '@nextcloud/vue'
import { usageLabel, usageSplits } from './productUsage.js'

export default {
	name: 'ApiProductAnalyticsWidget',

	components: { NcLoadingIcon },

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
			analytics: null,
			loadingAnalytics: false,
		}
	},

	computed: {
		/**
		 * The product id from the prop, else from the section context.
		 *
		 * @return {string}
		 * @spec openspec/specs/api-product-gateway/spec.md#requirement-gateway-analytics-per-api-product-req-apg-007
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
		 * The per-consumer and per-endpoint usage tables.
		 *
		 * @return {Array<object>}
		 * @spec openspec/changes/archive/2026-11-24-gateway-usage-per-consumer-and-endpoint/specs/api-product-gateway/spec.md#requirement-product-usage-is-split-per-consumer-and-per-endpoint-req-apgu-001
		 */
		analyticsSplits() {
			return usageSplits(this.analytics, t)
		},
	},

	watch: {
		resolvedId: {
			immediate: true,
			handler(id) {
				if (id) this.loadAnalytics()
			},
		},
	},

	methods: {
		t,

		/**
		 * The row label of one usage entry.
		 *
		 * @param {object} entry A `byConsumer` or `byEndpoint` entry.
		 * @param {string} key `consumer` or `endpoint`.
		 * @return {string} The entry's name, id, or "Anonymous".
		 */
		entryLabel(entry, key) {
			return usageLabel(entry, key, t)
		},

		/**
		 * Render a ratio in the 0-1 range as a percentage.
		 *
		 * @param {number|undefined} value The ratio.
		 * @return {string} Percentage with two decimals, or an em dash.
		 */
		formatPercent(value) {
			if (typeof value !== 'number') return '—'
			return `${(value * 100).toFixed(2)}%`
		},

		/**
		 * Render a latency percentile as whole milliseconds.
		 *
		 * @param {number|undefined} value Latency in milliseconds.
		 * @return {string} Rounded value with `ms`, or an em dash.
		 */
		formatMs(value) {
			if (typeof value !== 'number') return '—'
			return `${Math.round(value)} ms`
		},

		/**
		 * Load the product's analytics; a failure (analytics is admin-only) hides the numbers.
		 *
		 * @return {Promise<void>}
		 * @spec openspec/specs/api-product-gateway/spec.md#requirement-gateway-analytics-per-api-product-req-apg-007
		 */
		async loadAnalytics() {
			this.loadingAnalytics = true
			try {
				const res = await axios.get(
					generateUrl(
						`/apps/integriq/api/products/${encodeURIComponent(this.resolvedId)}/analytics`,
					),
				)
				this.analytics = res.data
			} catch {
				this.analytics = null
			} finally {
				this.loadingAnalytics = false
			}
		},
	},
}
</script>

<style scoped>
.apiProductAnalytics__usage {
	margin-top: 16px;
	overflow-x: auto;
}

.apiProductAnalytics__table {
	border-collapse: collapse;
	width: 100%;
}

.apiProductAnalytics__table th,
.apiProductAnalytics__table td {
	padding: 4px 12px 4px 0;
	text-align: start;
	border-bottom: 1px solid var(--color-border);
}

.apiProductAnalytics__table thead th {
	color: var(--color-text-maxcontrast);
}

.apiProductAnalytics__table tbody th {
	font-weight: normal;
}

.apiProductAnalytics__fields {
	display: grid;
	grid-template-columns: max-content 1fr;
	gap: 6px 16px;
}

.apiProductAnalytics__fields dt {
	font-weight: bold;
	color: var(--color-text-maxcontrast);
}

.apiProductAnalytics__empty {
	color: var(--color-text-maxcontrast);
}
</style>
