<!-- SPDX-License-Identifier: EUPL-1.2 -->
<!-- SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl> -->

<!--
  BankConnectDialog: "Connect a bank account" on the Bank feeds page.
  Mounted once in ModalHost.

  The PSD2 consent flow had three routes and no screen. Here a user picks a
  PSD2 source and the bank, and goes to the bank to give consent. The bank
  sends the browser back to this page with a consent reference (`?ref=`);
  ModalHost hands it to integriq's callback, which checks it and returns here
  with the new connection. The dialog then opens again, reads the accounts
  the consent covers and lists them.

  @spec openspec/specs/psd2-ais-bank-feed-connector/spec.md#requirement-redirect-based-sca-consent-flow-req-002
-->
<template>
	<CnDialog
		:open="open"
		:name="t('integriq', 'Connect a bank account')"
		size="normal"
		data-testid="bank-connect-dialog"
		@update:open="onOpenChanged">
		<div class="bank-connect">
			<template v-if="!connectionId">
				<p class="bank-connect__muted">
					{{
						t(
							'integriq',
							'You give consent at your bank. After that, Integriq reads the transactions of the accounts you chose.',
						)
					}}
				</p>
				<NcSelect
					v-model="selectedSource"
					data-testid="bank-connect-source"
					:inputLabel="t('integriq', 'Bank connection source')"
					:options="sources"
					:loading="loadingSources" />
				<p
					v-if="!loadingSources && sources.length === 0"
					class="bank-connect__muted"
					data-testid="bank-connect-no-source">
					{{
						t(
							'integriq',
							'There is no enabled source of type PSD2 yet. Add one first.',
						)
					}}
				</p>
				<NcTextField
					v-model="institutionId"
					data-testid="bank-connect-institution"
					:label="t('integriq', 'Bank identifier')"
					:helperText="
						t(
							'integriq',
							'The code of the bank at your bank data provider.',
						)
					" />
			</template>

			<template v-else>
				<NcNoteCard type="success" data-testid="bank-connect-granted">
					{{ t('integriq', 'Your bank gave consent.') }}
				</NcNoteCard>
				<ul
					v-if="accounts.length > 0"
					class="bank-connect__accounts"
					data-testid="bank-connect-accounts">
					<li
						v-for="account in accounts"
						:key="account.aggregatorAccountId || account.iban">
						<strong>{{
							account.iban || account.aggregatorAccountId
						}}</strong>
						<span v-if="account.currency" class="bank-connect__muted">
							{{ account.currency }}
						</span>
					</li>
				</ul>
				<p
					v-else-if="!busy && !error"
					class="bank-connect__muted"
					data-testid="bank-connect-no-accounts">
					{{ t('integriq', 'The bank shared no accounts.') }}
				</p>
			</template>

			<NcNoteCard v-if="error" type="error" data-testid="bank-connect-error">
				{{ error }}
			</NcNoteCard>
		</div>

		<template #actions>
			<NcButton @click="close">
				{{ t('integriq', 'Close') }}
			</NcButton>
			<NcButton
				v-if="!connectionId"
				variant="primary"
				data-testid="bank-connect-go"
				:disabled="!canConnect"
				@click="connect">
				{{ t('integriq', 'Go to the bank') }}
			</NcButton>
			<NcButton
				v-else
				data-testid="bank-connect-rediscover"
				:disabled="busy"
				@click="discover">
				{{ t('integriq', 'Read the accounts again') }}
			</NcButton>
		</template>
	</CnDialog>
</template>

<script>
import { CnDialog } from '@conduction/nextcloud-vue'
import axios from '@nextcloud/axios'
import { translate as t } from '@nextcloud/l10n'
import { generateUrl } from '@nextcloud/router'
import { NcButton, NcNoteCard, NcSelect, NcTextField } from '@nextcloud/vue'
import closableDialog from '../mixins/closableDialog.js'
import {
	errorText,
	markPending,
	psd2SourceOptions,
	returnUrl,
} from './bankConnect.js'

export default {
	name: 'BankConnectDialog',

	components: {
		CnDialog,
		NcButton,
		NcNoteCard,
		NcSelect,
		NcTextField,
	},

	mixins: [closableDialog],

	props: {
		/** Whether the dialog is shown. */
		open: {
			type: Boolean,
			default: false,
		},

		/** The connection the bank just returned with; empty to start a new one. */
		connectionId: {
			type: String,
			default: '',
		},
	},

	emits: ['close'],

	data() {
		return {
			sources: [],
			loadingSources: false,
			selectedSource: null,
			institutionId: '',
			accounts: [],
			busy: false,
			error: '',
		}
	},

	computed: {
		/** @spec openspec/specs/psd2-ais-bank-feed-connector/spec.md#scenario-connect-returns-a-bank-sca-redirect-url */
		canConnect() {
			return (
				!this.busy
				&& this.selectedSource !== null
				&& this.institutionId.trim() !== ''
			)
		},
	},

	watch: {
		/**
		 * Load what the dialog needs each time it opens.
		 *
		 * @param {boolean} isOpen Whether the dialog is open.
		 * @spec openspec/specs/psd2-ais-bank-feed-connector/spec.md#requirement-redirect-based-sca-consent-flow-req-002
		 */
		open(isOpen) {
			if (isOpen) {
				this.load()
			}
		},
	},

	/** @spec openspec/specs/psd2-ais-bank-feed-connector/spec.md#requirement-redirect-based-sca-consent-flow-req-002 */
	mounted() {
		if (this.open) {
			this.load()
		}
	},

	methods: {
		t,

		/** @spec openspec/specs/psd2-ais-bank-feed-connector/spec.md#requirement-redirect-based-sca-consent-flow-req-002 */
		load() {
			this.error = ''
			this.accounts = []
			if (this.connectionId) {
				this.discover()
			} else {
				this.fetchSources()
			}
		},

		/** @spec openspec/specs/psd2-ais-bank-feed-connector/spec.md#requirement-aggregator-provider-abstraction-with-log-and-generic-rest-bindings-req-001 */
		async fetchSources() {
			this.loadingSources = true
			try {
				const { data } = await axios.get(
					generateUrl('/apps/openregister/api/objects/integriq/source'),
					// `_limit`, not `limit`: an unprefixed param is a property filter.
					{ params: { type: 'psd2', _limit: 500 } },
				)
				this.sources = psd2SourceOptions(data)
				if (this.sources.length === 1) {
					this.selectedSource = this.sources[0]
				}
			} catch {
				this.sources = []
			} finally {
				this.loadingSources = false
			}
		},

		/** @spec openspec/specs/psd2-ais-bank-feed-connector/spec.md#scenario-connect-returns-a-bank-sca-redirect-url */
		async connect() {
			this.busy = true
			this.error = ''
			try {
				const { data } = await axios.post(
					generateUrl('/apps/integriq/api/psd2/connect'),
					{
						sourceSlug: this.selectedSource.id,
						institutionId: this.institutionId.trim(),
						redirectUrl: returnUrl(window.location.href),
					},
				)
				if (!data?.redirectUrl) {
					throw new Error('no redirect')
				}
				markPending(window.sessionStorage, data.connectionId || '1')
				window.location.assign(data.redirectUrl)
			} catch (error) {
				this.error = errorText(
					error,
					t('integriq', 'The bank connection could not be started.'),
				)
				this.busy = false
			}
		},

		/** @spec openspec/specs/psd2-ais-bank-feed-connector/spec.md#scenario-re-discovery-is-idempotent */
		async discover() {
			this.busy = true
			this.error = ''
			try {
				const { data } = await axios.post(
					generateUrl(
						'/apps/integriq/api/psd2/connections/{connectionId}/accounts',
						{ connectionId: this.connectionId },
					),
				)
				this.accounts = Array.isArray(data?.accounts) ? data.accounts : []
			} catch (error) {
				this.accounts = []
				this.error = errorText(
					error,
					t('integriq', 'The accounts could not be read from the bank.'),
				)
			} finally {
				this.busy = false
			}
		},
	},
}
</script>

<style scoped>
.bank-connect {
	display: flex;
	flex-direction: column;
	gap: calc(var(--default-grid-baseline) * 3);
}

.bank-connect__muted {
	color: var(--color-text-maxcontrast);
}

.bank-connect__accounts {
	display: flex;
	flex-direction: column;
	gap: calc(var(--default-grid-baseline) * 2);
	margin: 0;
	padding: 0;
	list-style: none;
}

.bank-connect__accounts li {
	display: flex;
	gap: calc(var(--default-grid-baseline) * 2);
	align-items: baseline;
}
</style>
