<!--
  SPDX-FileCopyrightText: 2026 Conduction B.V.
  SPDX-License-Identifier: EUPL-1.2

  The event channels of one API product, with a link to their AsyncAPI
  document, Edit and Remove per channel, and a form that adds or saves one.
  Each change PATCHes the product's `channels` in OpenRegister, whose object
  rights decide who may edit. A registered widget, so the declared product
  detail page mounts it; it reads the product id from the page's section
  context.

  @spec openspec/changes/archive/2026-11-20-events-async-api-products/specs/api-product-gateway/spec.md#requirement-an-api-product-can-declare-event-channels-req-aapi-001
-->
<template>
	<section class="apiProductChannels" data-testid="api-product-channels">
		<h3>{{ t('integriq', 'Channels') }}</h3>
		<p v-if="productChannels.length > 0" class="apiProductChannels__hint">
			<a :href="asyncApiUrl" target="_blank" rel="noopener">{{
				t('integriq', 'AsyncAPI document of these channels')
			}}</a>
		</p>
		<table v-if="productChannels.length > 0" class="apiProductChannels__table">
			<thead>
				<tr>
					<th scope="col">{{ t('integriq', 'Slug') }}</th>
					<th scope="col">{{ t('integriq', 'Title') }}</th>
					<th scope="col">{{ t('integriq', 'Event types') }}</th>
					<th />
				</tr>
			</thead>
			<tbody>
				<tr v-for="channel in productChannels" :key="channel.slug">
					<td>{{ channel.slug }}</td>
					<td>{{ channel.title }}</td>
					<td>{{ (channel.types || []).join(', ') }}</td>
					<td>
						<NcButton
							variant="tertiary"
							:aria-label="t('integriq', 'Edit channel')"
							@click="editChannel(channel)">
							{{ t('integriq', 'Edit') }}
						</NcButton>
						<NcButton
							variant="tertiary"
							:aria-label="t('integriq', 'Remove channel')"
							@click="removeChannel(channel.slug)">
							{{ t('integriq', 'Remove') }}
						</NcButton>
					</td>
				</tr>
			</tbody>
		</table>
		<p v-else class="apiProductChannels__hint">
			{{
				t('integriq', 'This product version carries no event channels yet.')
			}}
		</p>

		<form class="apiProductChannels__tierForm" @submit.prevent="saveChannel">
			<label :for="'apiProductChannels-slug-' + uid">{{
				t('integriq', 'Channel slug')
			}}</label>
			<input
				:id="'apiProductChannels-slug-' + uid"
				v-model="newChannel.slug"
				type="text"
				pattern="[a-z0-9][a-z0-9-]*" />

			<label :for="'apiProductChannels-title-' + uid">{{
				t('integriq', 'Channel title')
			}}</label>
			<input
				:id="'apiProductChannels-title-' + uid"
				v-model="newChannel.title"
				type="text" />

			<label :for="'apiProductChannels-types-' + uid">{{
				t('integriq', 'CloudEvent types, one per line')
			}}</label>
			<textarea
				:id="'apiProductChannels-types-' + uid"
				v-model="newChannel.types"
				rows="3" />

			<label :for="'apiProductChannels-description-' + uid">{{
				t('integriq', 'Description')
			}}</label>
			<input
				:id="'apiProductChannels-description-' + uid"
				v-model="newChannel.description"
				type="text" />

			<p v-if="channelError" class="apiProductChannels__error" role="alert">
				{{ channelError }}
			</p>

			<NcButton variant="primary" type="submit" :disabled="saving">
				{{
					editingChannel
						? t('integriq', 'Save channel')
						: t('integriq', 'Add channel')
				}}
			</NcButton>
			<NcButton
				v-if="editingChannel"
				variant="tertiary"
				@click="resetChannelForm">
				{{ t('integriq', 'Cancel') }}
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
import {
	channelsOf,
	draftOf,
	withChannel,
	withoutChannel,
} from './productChannels.js'

let uidCounter = 0

export default {
	name: 'ApiProductChannelsWidget',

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
			newChannel: draftOf(null),
			editingChannel: '',
			channelError: '',
		}
	},

	computed: {
		/**
		 * The product id from the prop, else from the section context.
		 *
		 * @return {string}
		 * @spec openspec/changes/archive/2026-11-20-events-async-api-products/specs/api-product-gateway/spec.md#requirement-an-api-product-can-declare-event-channels-req-aapi-001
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

		/** @spec openspec/changes/archive/2026-11-20-events-async-api-products/specs/api-product-gateway/spec.md#requirement-an-api-product-can-declare-event-channels-req-aapi-001 */
		productChannels() {
			return channelsOf(this.product)
		},

		/** @spec openspec/changes/archive/2026-11-20-events-async-api-products/specs/api-product-gateway/spec.md#requirement-the-product-publishes-an-asyncapi-document-of-its-channels-req-aapi-004 */
		asyncApiUrl() {
			return generateUrl(
				`/apps/integriq/api/products/${encodeURIComponent(this.product?.productSlug || '')}/asyncapi.json`,
			)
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
		 * Load the product, for its channels and slug.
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
		 * PATCH the product's channels and reload it; a failure shows a toast.
		 *
		 * @param {Array<object>} channels The new list of channels.
		 * @return {Promise<boolean>} Whether the save succeeded.
		 * @spec openspec/changes/archive/2026-11-20-events-async-api-products/specs/api-product-gateway/spec.md#requirement-an-api-product-can-declare-event-channels-req-aapi-001
		 */
		async saveChannels(channels) {
			this.saving = true
			try {
				await axios.patch(
					generateUrl(
						`/apps/openregister/api/objects/integriq/api_product/${encodeURIComponent(this.resolvedId)}`,
					),
					{ channels },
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
		 * Add the channel in the form, or save the one being edited.
		 *
		 * @return {Promise<void>} Resolves once the product has been saved and reloaded.
		 * @spec openspec/changes/archive/2026-11-20-events-async-api-products/specs/api-product-gateway/spec.md#requirement-an-api-product-can-declare-event-channels-req-aapi-001
		 */
		async saveChannel() {
			const result = withChannel(this.productChannels, {
				draft: this.newChannel,
				editing: this.editingChannel,
			})
			if (result.error) {
				this.channelError = {
					slug: t(
						'integriq',
						'A slug is lower-case letters, digits and dashes, starting with a letter or digit.',
					),

					title: t('integriq', 'Give the channel a title.'),
					types: t('integriq', 'Name at least one CloudEvent type.'),
					duplicate: t(
						'integriq',
						'This product version already has a channel with this slug.',
					),
				}[result.error]
				return
			}
			if (await this.saveChannels(result.channels)) {
				this.resetChannelForm()
				showSuccess(t('integriq', 'Channel saved'))
			}
		},

		/**
		 * Fill the form with a channel to edit it.
		 *
		 * @param {object} channel The channel.
		 * @return {void}
		 * @spec openspec/changes/archive/2026-11-20-events-async-api-products/specs/api-product-gateway/spec.md#requirement-an-api-product-can-declare-event-channels-req-aapi-001
		 */
		editChannel(channel) {
			this.newChannel = draftOf(channel)
			this.editingChannel = channel.slug
			this.channelError = ''
		},

		/**
		 * Remove one channel and persist the rest.
		 *
		 * @param {string} slug The channel slug.
		 * @return {Promise<void>} Resolves once the product has been saved and reloaded.
		 * @spec openspec/changes/archive/2026-11-20-events-async-api-products/specs/api-product-gateway/spec.md#requirement-an-api-product-can-declare-event-channels-req-aapi-001
		 */
		async removeChannel(slug) {
			await this.saveChannels(withoutChannel(this.productChannels, slug))
			if (this.editingChannel === slug) {
				this.resetChannelForm()
			}
		},

		/**
		 * Empty the channel form.
		 *
		 * @return {void}
		 * @spec openspec/changes/archive/2026-11-20-events-async-api-products/specs/api-product-gateway/spec.md#requirement-an-api-product-can-declare-event-channels-req-aapi-001
		 */
		resetChannelForm() {
			this.newChannel = draftOf(null)
			this.editingChannel = ''
			this.channelError = ''
		},
	},
}
</script>

<style scoped>
.apiProductChannels__table {
	border-collapse: collapse;
	width: 100%;
}

.apiProductChannels__table th,
.apiProductChannels__table td {
	text-align: start;
	padding: 6px 8px;
	border-bottom: 1px solid var(--color-border);
}

.apiProductChannels__tierForm {
	display: flex;
	flex-wrap: wrap;
	gap: 8px 16px;
	align-items: center;
}

.apiProductChannels__tierForm input[type='text'],
.apiProductChannels__tierForm input[type='number'] {
	padding: 6px 8px;
	background: var(--color-main-background);
	color: var(--color-main-text);
	border: 1px solid var(--color-border);
	border-radius: var(--border-radius);
}

.apiProductChannels__error {
	color: var(--color-error-text);
}

.apiProductChannels__hint {
	color: var(--color-text-maxcontrast);
}
</style>
