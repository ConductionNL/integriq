<!--
  - SPDX-FileCopyrightText: 2026 Conduction B.V.
  - SPDX-License-Identifier: EUPL-1.2
-->

<template>
	<div
		class="integriq-admin__webhook-row"
		:data-testid="'admin-webhook-' + connection.authorizationType">
		<h4>{{ connection.label }}</h4>
		<p
			class="integriq-admin__hint"
			:class="{ 'integriq-admin__action-error': accountState.refused }"
			:data-testid="'admin-webhook-state-' + connection.authorizationType">
			{{ accountState.text }}
		</p>

		<NcNoteCard
			v-if="connection.handlerGroup && connection.handlerGroup.empty"
			type="warning"
			:data-testid="
				'admin-webhook-handlers-empty-' + connection.authorizationType
			">
			{{
				t(
					'integriq',
					'Nobody can read what this webhook stores yet. Add handlers to the group {group} under Accounts.',
					{ group: connection.handlerGroup.id },
				)
			}}
		</NcNoteCard>

		<NcSelectUsers
			v-model="account"
			:inputLabel="t('integriq', 'Account the webhook acts as')"
			:options="accountOptions"
			:loading="searchingAccounts"
			@search="searchAccounts" />
		<p v-if="accountError" class="integriq-admin__action-error" role="alert">
			{{ accountError }}
		</p>

		<NcSelect
			v-model="scheme"
			:inputLabel="t('integriq', 'Signature scheme')"
			:options="schemeOptions"
			:reduce="(option) => option.value"
			:clearable="false" />

		<NcPasswordField
			v-model="secret"
			:label="t('integriq', 'Shared secret')"
			:placeholder="
				connection.secretConfigured
					? t('integriq', 'Configured (leave blank to keep unchanged)')
					: t('integriq', 'Not configured')
			" />

		<NcTextField v-model="header" :label="t('integriq', 'Signature header')" />

		<div class="integriq-admin__matrix-actions">
			<NcButton
				variant="primary"
				:disabled="saving"
				:data-testid="'admin-webhook-save-' + connection.authorizationType"
				@click="save">
				{{ saving ? t('integriq', 'Saving…') : t('integriq', 'Save') }}
			</NcButton>
		</div>
	</div>
</template>

<script>
import axios from '@nextcloud/axios'
import { showError, showSuccess, showWarning } from '@nextcloud/dialogs'
import { generateUrl } from '@nextcloud/router'
import {
	NcButton,
	NcNoteCard,
	NcPasswordField,
	NcSelect,
	NcSelectUsers,
	NcTextField,
} from '@nextcloud/vue'
import accountPicker from '../../mixins/accountPicker.js'

/**
 * One signed public webhook's connection: its account and its signature
 * trust. Saving writes the webhook's consumer.
 *
 * @spec openspec/changes/archive/2026-10-07-public-webhooks-on-the-consumer-model/specs/consumer-management/spec.md#scenario-an-administrator-chooses-a-webhooks-account
 */
export default {
	name: 'WebhookConnectionRow',

	components: {
		NcButton,
		NcNoteCard,
		NcPasswordField,
		NcSelect,
		NcSelectUsers,
		NcTextField,
	},

	mixins: [accountPicker],

	props: {
		connection: {
			type: Object,
			required: true,
		},
	},

	emits: ['saved'],

	data() {
		return {
			saving: false,
			scheme: this.connection.scheme || 'openconnector',
			secret: '',
			header: this.connection.header || 'X-OpenConnector-Signature',
			account: this.connection.userId
				? {
						id: this.connection.userId,
						user: this.connection.userId,
						displayName:
							this.connection.account.displayName
							|| this.connection.userId,
					}
				: null,

			schemeOptions: [
				{
					label: this.t('integriq', 'Timestamped HMAC (t=…,v1=…)'),
					value: 'openconnector',
				},
				{ label: this.t('integriq', 'Stripe style HMAC'), value: 'stripe' },
				{
					label: this.t('integriq', 'GitHub style HMAC (sha256=…)'),
					value: 'github',
				},
				{
					label: this.t('integriq', 'Microsoft Teams HMAC'),
					value: 'teams',
				},
			],
		}
	},

	computed: {
		/**
		 * The one-line state of the webhook's account.
		 *
		 * @spec openspec/changes/archive/2026-10-07-public-webhooks-on-the-consumer-model/specs/consumer-management/spec.md#scenario-the-settings-list-every-webhook-without-its-secret
		 */
		accountState() {
			const state = this.connection.account.state
			const name = this.connection.account.displayName
			if (state === 'ok') {
				return {
					refused: false,
					text: this.t('integriq', 'Deliveries are stored as {name}', {
						name,
					}),
				}
			}

			if (state === 'none') {
				return {
					refused: true,
					text: this.t(
						'integriq',
						'No account set: deliveries are refused with 503',
					),
				}
			}

			return {
				refused: true,
				text: this.t(
					'integriq',
					'Account {name} is not usable: deliveries are refused with 503',
					{ name },
				),
			}
		},
	},

	methods: {
		/** @spec openspec/changes/archive/2026-10-07-public-webhooks-on-the-consumer-model/specs/consumer-management/spec.md#scenario-an-administrator-chooses-a-webhooks-account */
		async save() {
			this.saving = true
			this.accountError = ''
			try {
				const { data } = await axios.put(
					generateUrl(
						'/apps/integriq/api/admin/webhook-connections/{type}',
						{ type: this.connection.authorizationType },
					),
					this.payload(),
				)
				this.onSaved(data)
			} catch (e) {
				this.onFailed(e)
			} finally {
				this.saving = false
			}
		},

		/**
		 * The connection as the settings endpoint takes it.
		 *
		 * @return {object} The account, scheme, secret and header.
		 * @spec openspec/changes/archive/2026-10-07-public-webhooks-on-the-consumer-model/specs/consumer-management/spec.md#scenario-an-administrator-chooses-a-webhooks-account
		 */
		payload() {
			return {
				userId: this.account ? this.account.id : '',
				scheme: this.scheme,
				secret: this.secret,
				header: this.header,
			}
		},

		/**
		 * Forget the typed secret, confirm, show the server's warnings and
		 * hand the saved connection up.
		 *
		 * @param {object} data The settings endpoint's answer.
		 * @return {void}
		 * @spec openspec/changes/archive/2026-10-07-public-webhooks-on-the-consumer-model/specs/consumer-management/spec.md#scenario-an-administrator-chooses-a-webhooks-account
		 */
		onSaved(data) {
			this.secret = ''
			showSuccess(
				this.t('integriq', '{label} connection saved.', {
					label: this.connection.label,
				}),
			)
			for (const warning of data.warnings || []) {
				showWarning(warning)
			}
			this.$emit('saved', data.connection)
		},

		/**
		 * Show why the save failed: the server's errors, else a generic line;
		 * an account error goes next to the account field.
		 *
		 * @param {object} e The axios error.
		 * @return {void}
		 * @spec openspec/changes/archive/2026-10-07-public-webhooks-on-the-consumer-model/specs/consumer-management/spec.md#scenario-an-administrator-chooses-a-webhooks-account
		 */
		onFailed(e) {
			const body = (e.response && e.response.data) || {}
			this.accountError = (body.fieldErrors || {}).userId || ''
			showError(
				Array.isArray(body.errors)
					? body.errors.join(' ')
					: this.t('integriq', 'Failed to save the {label} connection.', {
							label: this.connection.label,
						}),
			)
		},
	},
}
</script>

<style scoped>
.integriq-admin__webhook-row {
	display: flex;
	flex-direction: column;
	gap: 8px;
	max-width: 640px;
	padding-block: 12px;
	border-bottom: 1px solid var(--color-border);
}
</style>
