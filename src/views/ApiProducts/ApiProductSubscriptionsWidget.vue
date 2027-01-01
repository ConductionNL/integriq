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
import { showError, showSuccess } from '@nextcloud/dialogs'
import { NcButton } from '@nextcloud/vue'
import productSection from '../../mixins/productSection.js'
import {
	decideSubscription,
	failureSuffix,
	listSubscriptions,
} from './productSubscriptions.js'

export default {
	name: 'ApiProductSubscriptionsWidget',

	components: { NcButton },

	mixins: [productSection],

	data() {
		return {
			subscriptions: [],
			busy: false,
		}
	},

	watch: {
		resolvedId: {
			immediate: true,
			/**
			 * Load for the product once its id is known, and again when it changes.
			 *
			 * @param {string} id The resolved product id.
			 * @return {void}
			 * @spec openspec/specs/api-product-gateway/spec.md#requirement-subscription-approval-gate-reuses-the-hitl-approvalservice-req-apg-004
			 */
			handler(id) {
				if (id) this.loadSubscriptions()
			},
		},
	},

	methods: {
		/**
		 * Load this product's subscriptions; a failure leaves the list empty.
		 *
		 * @return {Promise<void>}
		 * @spec openspec/specs/api-product-gateway/spec.md#requirement-subscription-approval-gate-reuses-the-hitl-approvalservice-req-apg-004
		 */
		async loadSubscriptions() {
			this.subscriptions = await listSubscriptions(this.resolvedId)
		},

		/**
		 * Approve a pending subscription through the approval gate and reload the list.
		 *
		 * @param {{id: (string|number|undefined), uuid: (string|undefined)}} sub The subscription row.
		 * @return {Promise<void>}
		 * @spec openspec/specs/api-product-gateway/spec.md#requirement-subscription-approval-gate-reuses-the-hitl-approvalservice-req-apg-004
		 */
		approveSubscription(sub) {
			return this.decide(sub, {
				verb: 'approve',
				done: this.t('integriq', 'Subscription approved'),
				failed: this.t('integriq', 'Approve failed'),
			})
		},

		/**
		 * Reject a pending subscription through the approval gate, with a fixed comment, and reload the list.
		 *
		 * @param {{id: (string|number|undefined), uuid: (string|undefined)}} sub The subscription row.
		 * @return {Promise<void>}
		 * @spec openspec/specs/api-product-gateway/spec.md#requirement-subscription-approval-gate-reuses-the-hitl-approvalservice-req-apg-004
		 */
		rejectSubscription(sub) {
			return this.decide(sub, {
				verb: 'reject',
				comment: this.t('integriq', 'Rejected from API Products UI'),
				done: this.t('integriq', 'Subscription rejected'),
				failed: this.t('integriq', 'Reject failed'),
			})
		},

		/**
		 * Run one decision, toast its outcome and reload the list when it worked.
		 *
		 * @param {object} sub The subscription row.
		 * @param {{verb: string, comment: (string|undefined), done: string, failed: string}} action The decision and its messages.
		 * @return {Promise<void>}
		 * @spec openspec/specs/api-product-gateway/spec.md#requirement-subscription-approval-gate-reuses-the-hitl-approvalservice-req-apg-004
		 */
		async decide(sub, action) {
			this.busy = true
			try {
				await decideSubscription(sub, action)
				showSuccess(action.done)
				await this.loadSubscriptions()
			} catch (err) {
				showError(action.failed + failureSuffix(err))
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
