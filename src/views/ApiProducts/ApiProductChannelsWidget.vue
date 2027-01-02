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
import { showSuccess } from '@nextcloud/dialogs'
import { NcButton } from '@nextcloud/vue'
import productRecord from '../../mixins/productRecord.js'
import productSection from '../../mixins/productSection.js'
import {
	asyncApiUrlOf,
	channelRefusal,
	channelsOf,
	draftOf,
	withChannel,
	withoutChannel,
} from './productChannels.js'

let uidCounter = 0

export default {
	name: 'ApiProductChannelsWidget',

	components: { NcButton },

	mixins: [productSection, productRecord],

	data() {
		return {
			uid: ++uidCounter,
			newChannel: draftOf(null),
			editingChannel: '',
			channelError: '',
		}
	},

	computed: {
		/** @spec openspec/changes/archive/2026-11-20-events-async-api-products/specs/api-product-gateway/spec.md#requirement-an-api-product-can-declare-event-channels-req-aapi-001 */
		productChannels() {
			return channelsOf(this.product)
		},

		/** @spec openspec/changes/archive/2026-11-20-events-async-api-products/specs/api-product-gateway/spec.md#requirement-the-product-publishes-an-asyncapi-document-of-its-channels-req-aapi-004 */
		asyncApiUrl() {
			return asyncApiUrlOf(this.product)
		},
	},

	methods: {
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
				this.channelError = channelRefusal(result.error)
				return
			}
			if (await this.saveProductField('channels', result.channels)) {
				this.resetChannelForm()
				showSuccess(this.t('integriq', 'Channel saved'))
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
			await this.saveProductField(
				'channels',
				withoutChannel(this.productChannels, slug),
			)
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
