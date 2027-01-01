<!--
  SPDX-FileCopyrightText: 2026 Conduction B.V.
  SPDX-License-Identifier: EUPL-1.2

  The subscription tiers of one API product: each tier's rate limit, whether
  it needs approval and by which group, with Remove, and a form that adds a
  tier. Each change PATCHes the product's `tiers` object in OpenRegister,
  whose object rights decide who may edit. A registered widget, so the
  declared product detail page mounts it; it reads the product id from the
  page's section context.

  @spec openspec/specs/api-product-gateway/spec.md#requirement-api-products-management-ui-req-apg-002
-->
<template>
	<section class="apiProductTiers" data-testid="api-product-tiers">
		<h3>{{ t('integriq', 'Tiers') }}</h3>
		<table class="apiProductTiers__table">
			<thead>
				<tr>
					<th scope="col">{{ t('integriq', 'Name') }}</th>
					<th scope="col">
						{{ t('integriq', 'Requests / window') }}
					</th>
					<th scope="col">
						{{ t('integriq', 'Window (s)') }}
					</th>
					<th scope="col">
						{{ t('integriq', 'Requires approval') }}
					</th>
					<th scope="col">
						{{ t('integriq', 'Approver group') }}
					</th>
					<th />
				</tr>
			</thead>
			<tbody>
				<tr v-for="(tier, name) in productTiers" :key="name">
					<td>{{ name }}</td>
					<td>
						{{
							(tier.rateLimit && tier.rateLimit.requestsPerWindow)
							|| '—'
						}}
					</td>
					<td>
						{{ (tier.rateLimit && tier.rateLimit.windowSeconds) || '—' }}
					</td>
					<td>
						{{
							tier.requiresApproval
								? t('integriq', 'Yes')
								: t('integriq', 'No')
						}}
					</td>
					<td>{{ tier.approverGroup || '—' }}</td>
					<td>
						<NcButton
							variant="tertiary"
							:aria-label="t('integriq', 'Remove tier')"
							@click="removeTier(name)">
							{{ t('integriq', 'Remove') }}
						</NcButton>
					</td>
				</tr>
			</tbody>
		</table>

		<form class="apiProductTiers__tierForm" @submit.prevent="addTier">
			<label :for="'apiProductTiers-name-' + uid">{{
				t('integriq', 'Tier name')
			}}</label>
			<input
				:id="'apiProductTiers-name-' + uid"
				v-model="newTier.name"
				type="text" />

			<label :for="'apiProductTiers-rpw-' + uid">{{
				t('integriq', 'Requests / window')
			}}</label>
			<input
				:id="'apiProductTiers-rpw-' + uid"
				v-model.number="newTier.requestsPerWindow"
				type="number"
				min="1" />

			<label :for="'apiProductTiers-window-' + uid">{{
				t('integriq', 'Window (seconds)')
			}}</label>
			<input
				:id="'apiProductTiers-window-' + uid"
				v-model.number="newTier.windowSeconds"
				type="number"
				min="1" />

			<label :for="'apiProductTiers-approval-' + uid">
				<input
					:id="'apiProductTiers-approval-' + uid"
					v-model="newTier.requiresApproval"
					type="checkbox" />
				{{ t('integriq', 'Requires approval') }}
			</label>

			<label :for="'apiProductTiers-group-' + uid">{{
				t('integriq', 'Approver group')
			}}</label>
			<input
				:id="'apiProductTiers-group-' + uid"
				v-model="newTier.approverGroup"
				type="text" />

			<NcButton
				variant="primary"
				type="submit"
				:disabled="!newTier.name || saving">
				{{ t('integriq', 'Add tier') }}
			</NcButton>
		</form>
	</section>
</template>

<script>
import axios from '@nextcloud/axios'
import { showError, showSuccess } from '@nextcloud/dialogs'
import { translate as t } from '@nextcloud/l10n'
import { generateUrl } from '@nextcloud/router'
import { NcButton } from '@nextcloud/vue'

let uidCounter = 0

/**
 * An empty tier form.
 *
 * @return {{name: string, requestsPerWindow: null, windowSeconds: null, requiresApproval: boolean, approverGroup: string}}
 */
function emptyTier() {
	return {
		name: '',
		requestsPerWindow: null,
		windowSeconds: null,
		requiresApproval: false,
		approverGroup: '',
	}
}

export default {
	name: 'ApiProductTiersWidget',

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
			uid: ++uidCounter,
			product: null,
			saving: false,
			newTier: emptyTier(),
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
		 * The product's tiers by name; anything that is not an object reads as none.
		 *
		 * @return {object}
		 * @spec openspec/specs/api-product-gateway/spec.md#requirement-api-product-groups-endpoints-into-a-named-versioned-bundle-req-apg-001
		 */
		productTiers() {
			return this.product?.tiers && typeof this.product.tiers === 'object'
				? this.product.tiers
				: {}
		},
	},

	watch: {
		resolvedId: {
			immediate: true,
			handler(id) {
				if (id) this.loadProduct()
			},
		},
	},

	methods: {
		t,

		/**
		 * Load the product, for its tiers.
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
		 * PATCH the product's tiers and reload it; a failure shows a toast.
		 *
		 * @param {object} tiers The new tiers object.
		 * @return {Promise<boolean>} Whether the save succeeded.
		 * @spec openspec/specs/api-product-gateway/spec.md#requirement-api-product-groups-endpoints-into-a-named-versioned-bundle-req-apg-001
		 */
		async saveTiers(tiers) {
			this.saving = true
			try {
				await axios.patch(
					generateUrl(
						`/apps/openregister/api/objects/integriq/api_product/${encodeURIComponent(this.resolvedId)}`,
					),
					{ tiers },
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
		 * Add the tier in the form; the form clears only when the save succeeds.
		 *
		 * @return {Promise<void>}
		 * @spec openspec/specs/api-product-gateway/spec.md#requirement-api-products-management-ui-req-apg-002
		 */
		async addTier() {
			if (!this.newTier.name) return
			const tiers = { ...this.productTiers }
			tiers[this.newTier.name] = {
				rateLimit: {
					requestsPerWindow: this.newTier.requestsPerWindow || undefined,
					windowSeconds: this.newTier.windowSeconds || undefined,
				},

				requiresApproval: !!this.newTier.requiresApproval,
				approverGroup: this.newTier.approverGroup || undefined,
			}
			if (await this.saveTiers(tiers)) {
				this.newTier = emptyTier()
				showSuccess(t('integriq', 'Tier added'))
			}
		},

		/**
		 * Delete one tier and save the rest.
		 *
		 * @param {string} name The tier's name, its key in the product's `tiers` object.
		 * @return {Promise<void>}
		 * @spec openspec/specs/api-product-gateway/spec.md#requirement-api-products-management-ui-req-apg-002
		 */
		async removeTier(name) {
			const tiers = { ...this.productTiers }
			delete tiers[name]
			await this.saveTiers(tiers)
		},
	},
}
</script>

<style scoped>
.apiProductTiers__table {
	border-collapse: collapse;
	width: 100%;
}

.apiProductTiers__table th,
.apiProductTiers__table td {
	text-align: start;
	padding: 6px 8px;
	border-bottom: 1px solid var(--color-border);
}

.apiProductTiers__tierForm {
	display: flex;
	flex-wrap: wrap;
	gap: 8px 16px;
	align-items: center;
}

.apiProductTiers__tierForm input[type='text'],
.apiProductTiers__tierForm input[type='number'] {
	padding: 6px 8px;
	background: var(--color-main-background);
	color: var(--color-main-text);
	border: 1px solid var(--color-border);
	border-radius: var(--border-radius);
}
</style>
