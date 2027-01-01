<!--
  SPDX-FileCopyrightText: 2026 Conduction B.V.
  SPDX-License-Identifier: EUPL-1.2

  The subscriptions of one API product, with Approve and Reject on the ones
  waiting for approval. Approve and reject go through the product
  subscription routes, which run the HITL approval gate and check the
  caller's rights. A registered widget, so the declared product detail page
  mounts it; it reads the product id from the page's section context.

  @spec openspec/specs/api-product-gateway/spec.md#requirement-subscription-approval-gate-reuses-the-hitl-approvalservice-req-apg-004
-->
<template>
	<section class="apiProductSubscriptions" data-testid="api-product-subscriptions">
		<h3>{{ t('integriq', 'Subscriptions') }}</h3>
		<ul class="apiProductSubscriptions__list">
			<li v-for="sub in subscriptions" :key="sub.id || sub.uuid">
				{{ sub.consumer }} — {{ sub.tier }} — {{ sub.status }}
				<template v-if="sub.status === 'pending_approval'">
					<NcButton
						variant="primary"
						:disabled="busy"
						@click="approveSubscription(sub)">
						{{ t('integriq', 'Approve') }}
					</NcButton>
					<NcButton
						variant="error"
						:disabled="busy"
						@click="rejectSubscription(sub)">
						{{ t('integriq', 'Reject') }}
					</NcButton>
				</template>
			</li>
			<li
				v-if="subscriptions.length === 0"
				class="apiProductSubscriptions__empty">
				{{ t('integriq', 'No subscriptions yet.') }}
			</li>
		</ul>
	</section>
</template>

<script>
import axios from '@nextcloud/axios'
import { showError, showSuccess } from '@nextcloud/dialogs'
import { translate as t } from '@nextcloud/l10n'
import { generateUrl } from '@nextcloud/router'
import { NcButton } from '@nextcloud/vue'

export default {
	name: 'ApiProductSubscriptionsWidget',

	components: { NcButton },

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
			subscriptions: [],
			busy: false,
		}
	},

	computed: {
		/**
		 * The product id from the prop, else from the section context.
		 *
		 * @return {string}
		 * @spec openspec/specs/api-product-gateway/spec.md#requirement-subscription-approval-gate-reuses-the-hitl-approvalservice-req-apg-004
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
	},

	watch: {
		resolvedId: {
			immediate: true,
			handler(id) {
				if (id) this.loadSubscriptions()
			},
		},
	},

	methods: {
		t,

		/**
		 * Load this product's subscriptions; a failure leaves the list empty.
		 *
		 * @return {Promise<void>}
		 * @spec openspec/specs/api-product-gateway/spec.md#requirement-subscription-approval-gate-reuses-the-hitl-approvalservice-req-apg-004
		 */
		async loadSubscriptions() {
			try {
				const res = await axios.get(
					generateUrl(
						'/apps/openregister/api/objects/integriq/api_product_subscription',
					),
					// `product` is a property filter; `_limit` is a control
					// parameter and needs the underscore.
					{ params: { product: this.resolvedId, _limit: 100 } },
				)
				const data = res.data
				this.subscriptions = Array.isArray(data?.results)
					? data.results
					: Array.isArray(data)
						? data
						: []
			} catch {
				this.subscriptions = []
			}
		},

		/**
		 * Approve a pending subscription through the approval gate and reload the list.
		 *
		 * @param {{id: (string|number|undefined), uuid: (string|undefined)}} sub The subscription row.
		 * @return {Promise<void>}
		 * @spec openspec/specs/api-product-gateway/spec.md#requirement-subscription-approval-gate-reuses-the-hitl-approvalservice-req-apg-004
		 */
		async approveSubscription(sub) {
			this.busy = true
			try {
				await axios.post(
					generateUrl(
						`/apps/integriq/api/products/subscriptions/${sub.id || sub.uuid}/approve`,
					),
				)
				showSuccess(t('integriq', 'Subscription approved'))
				await this.loadSubscriptions()
			} catch (err) {
				const detail = err?.response?.data?.error || err?.message || ''
				showError(
					t('integriq', 'Approve failed') + (detail ? `: ${detail}` : ''),
				)
			} finally {
				this.busy = false
			}
		},

		/**
		 * Reject a pending subscription through the approval gate, with a fixed comment, and reload the list.
		 *
		 * @param {{id: (string|number|undefined), uuid: (string|undefined)}} sub The subscription row.
		 * @return {Promise<void>}
		 * @spec openspec/specs/api-product-gateway/spec.md#requirement-subscription-approval-gate-reuses-the-hitl-approvalservice-req-apg-004
		 */
		async rejectSubscription(sub) {
			this.busy = true
			try {
				await axios.post(
					generateUrl(
						`/apps/integriq/api/products/subscriptions/${sub.id || sub.uuid}/reject`,
					),
					{ comment: t('integriq', 'Rejected from API Products UI') },
				)
				showSuccess(t('integriq', 'Subscription rejected'))
				await this.loadSubscriptions()
			} catch (err) {
				const detail = err?.response?.data?.error || err?.message || ''
				showError(
					t('integriq', 'Reject failed') + (detail ? `: ${detail}` : ''),
				)
			} finally {
				this.busy = false
			}
		},
	},
}
</script>

<style scoped>
.apiProductSubscriptions__list {
	list-style: none;
	padding: 0;
	margin: 0 0 12px;
}

.apiProductSubscriptions__list li {
	display: flex;
	align-items: center;
	gap: 8px;
	padding: 4px 0;
}

.apiProductSubscriptions__empty {
	color: var(--color-text-maxcontrast);
}
</style>
