<!-- SPDX-License-Identifier: EUPL-1.2 -->
<!-- SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl> -->

<!--
  GitHubAppCreate: the one-click "Create GitHub App" part of the GitHub App
  connection section on the Connections tab. The administrator picks the
  owner and the App name and presses the button; integriq builds the manifest
  and the browser posts it to GitHub. GitHub's redirects come back to integriq
  routes, which store the App in the credential broker and send the
  administrator back here with the result. "I already have an App" stores an
  existing App from its ids and a .pem file.

  @spec openspec/changes/github-app-manifest-flow/specs/github-app-connection/spec.md#requirement-an-administrator-creates-the-github-app-with-one-click-req-gha-005
-->
<template>
	<div class="githubAppCreate" data-testid="github-app-create">
		<NcNoteCard
			v-if="banner"
			:type="banner.type"
			data-testid="github-app-result">
			{{ banner.text }}
		</NcNoteCard>
		<p v-if="connection.slug" data-testid="github-app-current">
			{{
				t('integriq', 'Connected App: {name} on {owner}', {
					name: connection.name || connection.slug,
					owner: connection.owner,
				})
			}}
		</p>

		<fieldset class="githubAppCreate__owner">
			<legend>{{ t('integriq', 'Who owns the App') }}</legend>
			<NcCheckboxRadioSwitch
				v-model="ownerType"
				type="radio"
				value="organization"
				name="github-app-owner"
				data-testid="github-app-owner-organization">
				{{ t('integriq', 'A GitHub organisation') }}
			</NcCheckboxRadioSwitch>
			<NcCheckboxRadioSwitch
				v-model="ownerType"
				type="radio"
				value="user"
				name="github-app-owner"
				data-testid="github-app-owner-user">
				{{ t('integriq', 'My personal GitHub account') }}
			</NcCheckboxRadioSwitch>
		</fieldset>
		<div class="githubAppCreate__row">
			<NcTextField
				v-if="ownerType === 'organization'"
				v-model="organization"
				:label="t('integriq', 'Organisation')"
				:error="ownerError !== ''"
				:helperText="ownerError"
				data-testid="github-app-organization" />
			<NcTextField
				v-model="name"
				:label="t('integriq', 'App name')"
				:helperText="
					t(
						'integriq',
						'App names are unique on GitHub. Change it if GitHub says it is taken.',
					)
				"
				data-testid="github-app-name" />
			<NcButton
				variant="primary"
				:disabled="
					busy
					|| (ownerType === 'organization' && organization.trim() === '')
				"
				data-testid="github-app-create-button"
				@click="create">
				{{ t('integriq', 'Create GitHub App') }}
			</NcButton>
		</div>
		<NcNoteCard v-if="error" type="error" data-testid="github-app-create-error">
			{{ error }}
		</NcNoteCard>

		<details class="githubAppCreate__manual" data-testid="github-app-manual">
			<summary>{{ t('integriq', 'I already have an App') }}</summary>
			<div class="githubAppCreate__row">
				<NcTextField
					v-model="manual.appId"
					:label="t('integriq', 'App id')"
					data-testid="github-app-manual-app-id" />
				<NcTextField
					v-model="manual.installationId"
					:label="t('integriq', 'Installation id')"
					data-testid="github-app-manual-installation-id" />
				<NcPasswordField
					v-model="manual.webhookSecret"
					:label="t('integriq', 'Webhook secret (optional)')"
					data-testid="github-app-manual-webhook-secret" />
			</div>
			<label class="githubAppCreate__file">
				{{ t('integriq', 'Private key (.pem file)') }}
				<input
					type="file"
					accept=".pem"
					data-testid="github-app-manual-key"
					@change="readKey" />
			</label>
			<NcButton
				:disabled="busy || !manualComplete"
				data-testid="github-app-manual-save"
				@click="saveManualApp">
				{{ t('integriq', 'Save and test') }}
			</NcButton>
		</details>
	</div>
</template>

<script>
import { getRequestToken } from '@nextcloud/auth'
import { translate as t } from '@nextcloud/l10n'
import {
	NcButton,
	NcCheckboxRadioSwitch,
	NcNoteCard,
	NcPasswordField,
	NcTextField,
} from '@nextcloud/vue'
import {
	emptyManualApp,
	loadConnection,
	refusedOwner,
	resultBanner,
	saveManual,
	startCreation,
	webhookBanner,
} from './githubAppManifest.js'

export default {
	name: 'GitHubAppCreate',

	components: {
		NcButton,
		NcCheckboxRadioSwitch,
		NcNoteCard,
		NcPasswordField,
		NcTextField,
	},

	emits: ['connected', 'facts'],

	data() {
		const refused = refusedOwner(window.location.search)
		return {
			ownerType: 'organization',
			organization: refused?.organization || '',
			ownerError: refused?.error || '',
			name: '',
			connection: {},
			banner: resultBanner(window.location.search),
			busy: false,
			error: '',
			manual: emptyManualApp(),
		}
	},

	computed: {
		/** @spec openspec/changes/github-app-manifest-flow/specs/github-app-connection/spec.md#requirement-an-existing-app-is-connected-by-hand-req-gha-007 */
		manualComplete() {
			return (
				this.manual.appId.trim() !== ''
				&& this.manual.installationId.trim() !== ''
				&& this.manual.privateKeyPem !== ''
			)
		},
	},

	watch: {
		/** @spec openspec/changes/github-app-manifest-flow/specs/github-app-connection/spec.md#requirement-an-organisation-owner-is-checked-before-the-browser-leaves-req-gha-009 */
		organization() {
			this.ownerError = ''
		},
	},

	/** @spec openspec/changes/github-app-manifest-flow/specs/github-app-connection/spec.md#requirement-an-administrator-creates-the-github-app-with-one-click-req-gha-005 */
	async mounted() {
		try {
			this.applyConnection(await loadConnection())
		} catch {
			// The section still works without the stored facts.
		}
	},

	methods: {
		t,

		/**
		 * Take over the stored facts: prefill the name, warn about webhooks, hand a connected App's id up.
		 *
		 * @param {{connection: object, defaultName: string, webhookPublic: boolean}} data The facts.
		 * @return {void}
		 * @spec openspec/changes/github-app-manifest-flow/specs/github-app-connection/spec.md#requirement-an-administrator-creates-the-github-app-with-one-click-req-gha-005
		 */
		applyConnection(data) {
			this.connection = data.connection || {}
			this.name = data.defaultName || ''
			this.warnAboutWebhook(data.webhookPublic)
			this.$emit('facts', this.connection)
			if (this.connection.credentialId) {
				this.$emit('connected', this.connection.credentialId)
			}
		},

		/**
		 * Show the webhook warning when GitHub cannot reach this instance and no result banner is up.
		 *
		 * @param {boolean} webhookPublic Whether GitHub can reach the webhook URL.
		 * @return {void}
		 * @spec openspec/changes/github-app-manifest-flow/specs/github-app-connection/spec.md#requirement-an-administrator-creates-the-github-app-with-one-click-req-gha-005
		 */
		warnAboutWebhook(webhookPublic) {
			if (webhookPublic === false && !this.banner) {
				this.banner = webhookBanner()
			}
		},

		/**
		 * Start the creation: integriq answers with a page that hands the manifest to GitHub.
		 *
		 * @return {void}
		 * @spec openspec/changes/github-app-manifest-flow/specs/github-app-connection/spec.md#requirement-an-administrator-creates-the-github-app-with-one-click-req-gha-005
		 */
		create() {
			this.busy = true
			startCreation({
				ownerType: this.ownerType,
				organization: this.organization.trim(),
				name: this.name.trim(),
				requesttoken: getRequestToken(),
			})
		},

		/**
		 * Read the chosen .pem file.
		 *
		 * @param {Event} event The file input's change.
		 * @return {Promise<void>}
		 * @spec openspec/changes/github-app-manifest-flow/specs/github-app-connection/spec.md#requirement-an-existing-app-is-connected-by-hand-req-gha-007
		 */
		async readKey(event) {
			const file = event.target.files?.[0]
			this.manual.privateKeyPem = file ? await file.text() : ''
		},

		/**
		 * Store and test an existing App.
		 *
		 * @return {Promise<void>}
		 * @spec openspec/changes/github-app-manifest-flow/specs/github-app-connection/spec.md#requirement-an-existing-app-is-connected-by-hand-req-gha-007
		 */
		async saveManualApp() {
			this.busy = true
			this.error = ''
			try {
				const data = await saveManual({ ...this.manual })
				this.manual.privateKeyPem = ''
				this.$emit('connected', data.credentialId)
			} catch (exception) {
				this.error =
					exception?.response?.data?.message
					|| t('integriq', 'The App could not be saved.')
			} finally {
				this.busy = false
			}
		},
	},
}
</script>

<style scoped>
.githubAppCreate {
	display: flex;
	flex-direction: column;
	gap: calc(2 * var(--default-grid-baseline, 4px));
	margin-block-end: calc(4 * var(--default-grid-baseline, 4px));
}

.githubAppCreate__owner {
	display: flex;
	flex-wrap: wrap;
	gap: calc(4 * var(--default-grid-baseline, 4px));
	border: none;
	padding: 0;
	margin: 0;
}

.githubAppCreate__row {
	display: flex;
	flex-wrap: wrap;
	align-items: flex-end;
	gap: calc(2 * var(--default-grid-baseline, 4px));
}

.githubAppCreate__row > * {
	flex: 1 1 220px;
}

.githubAppCreate__file {
	display: flex;
	flex-direction: column;
	gap: var(--default-grid-baseline, 4px);
}
</style>
