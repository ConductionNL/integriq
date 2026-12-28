<!-- SPDX-License-Identifier: EUPL-1.2 -->
<!-- SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl> -->

<!--
  SourceAppRegistrationPanel: register a source's provider app from the source page.

  Mounted as a body widget on SourceDetail; reads the loaded source off
  `cnSectionContext`. It renders only for a source whose template declares an
  app registration (`configuration.registration.manifestTemplate`); GitHub is
  the first such template. "Register app" posts to
  /api/sources/{id}/app-registration/start, which answers with a page that
  sends the browser on to the provider; the callback stores the outcome in
  `configuration.registration.state`, which this panel shows.

  @spec openspec/specs/provider-app-registration/spec.md#requirement-a-provider-app-is-registered-from-configuration-req-par-001
-->
<template>
	<section v-if="declaresRegistration" class="appRegistration" data-testid="source-app-registration-panel">
		<h3>{{ t('integriq', 'Provider app') }}</h3>

		<p v-if="connected" data-testid="source-app-registration-connected">
			{{ t('integriq', 'The provider app is registered and connected to this source.') }}
		</p>
		<p v-else data-testid="source-app-registration-none">
			{{ t('integriq', 'No provider app is registered for this source yet.') }}
		</p>

		<div v-if="connected">
			<NcButton
				:disabled="disconnecting"
				data-testid="source-app-registration-disconnect"
				@click="disconnect">
				{{ t('integriq', 'Disconnect the app') }}
			</NcButton>
		</div>
		<p v-if="message" role="status" data-testid="source-app-registration-message">
			{{ message }}
		</p>

		<details class="appRegistration__manual" data-testid="source-app-registration-manual">
			<summary>{{ t('integriq', 'I already created the app at the provider') }}</summary>
			<label v-for="field in manualFieldNames" :key="field" class="appRegistration__field">
				<code>{{ field }}</code>
				<textarea
					v-if="isMultiline(field)"
					v-model="manualFields[field]"
					rows="4"
					:data-testid="'source-app-registration-manual-' + field" />
				<input
					v-else
					v-model="manualFields[field]"
					:type="isSecret(field) ? 'password' : 'text'"
					:autocomplete="isSecret(field) ? 'new-password' : 'off'"
					:data-testid="'source-app-registration-manual-' + field">
			</label>
			<div>
				<NcButton
					:disabled="connecting || !objectId"
					data-testid="source-app-registration-manual-save"
					@click="connectManually">
					{{ t('integriq', 'Connect this app') }}
				</NcButton>
			</div>
		</details>

		<form
			ref="form"
			method="post"
			:action="startUrl"
			data-testid="source-app-registration-form">
			<input type="hidden" name="requesttoken" :value="requestToken">
			<fieldset class="appRegistration__owner">
				<legend>{{ t('integriq', 'Who owns the app') }}</legend>
				<label>
					<input
						v-model="ownerType"
						type="radio"
						name="ownerType"
						value="organization"
						data-testid="source-app-registration-owner-organization">
					{{ t('integriq', 'An organisation') }}
				</label>
				<label>
					<input
						v-model="ownerType"
						type="radio"
						name="ownerType"
						value="user"
						data-testid="source-app-registration-owner-user">
					{{ t('integriq', 'My personal account') }}
				</label>
			</fieldset>
			<label v-if="ownerType === 'organization'" class="appRegistration__field">
				{{ t('integriq', 'Organisation') }}
				<input
					v-model="organization"
					type="text"
					name="organization"
					autocomplete="organization"
					required
					data-testid="source-app-registration-organization">
			</label>
			<label class="appRegistration__field">
				{{ t('integriq', 'App name (optional)') }}
				<input
					v-model="name"
					type="text"
					name="name"
					autocomplete="off"
					data-testid="source-app-registration-name">
			</label>
			<NcButton
				variant="primary"
				:disabled="!canStart"
				data-testid="source-app-registration-start"
				@click="start">
				{{ connected ? t('integriq', 'Register the app again') : t('integriq', 'Register app') }}
			</NcButton>
		</form>
	</section>
</template>

<script>
import { getRequestToken } from '@nextcloud/auth'
import axios from '@nextcloud/axios'
import { translate as t } from '@nextcloud/l10n'
import { generateUrl } from '@nextcloud/router'
import { NcButton } from '@nextcloud/vue'
import { sectionContextValue } from '../utils/sectionContext.js'

/**
 * What to tell the administrator after a disconnect.
 *
 * @param {object|undefined} data The disconnect answer.
 *
 * @return {string} the message
 *
 * @spec openspec/specs/provider-app-registration/spec.md#requirement-a-provider-app-is-registered-from-configuration-req-par-001
 */
function disconnectMessage(data) {
	if (data?.credentialRemoved === false) {
		return t('integriq', 'The app is disconnected, but its credential could not be removed: {message}', { message: data.brokerMessage ?? '' })
	}
	return t('integriq', 'The app is disconnected. It stays at the provider until you delete it there.')
}

export default {
	name: 'SourceAppRegistrationPanel',

	components: { NcButton },

	inject: {
		cnSectionContext: {
			from: 'cnSectionContext',
			default: () => ({ value: { objectId: null, object: null } }),
		},
	},

	data() {
		return {
			ownerType: 'organization',
			organization: '',
			name: '',
			disconnecting: false,
			connecting: false,
			connectedNow: false,
			manualFields: {},
			disconnectedNow: false,
			message: '',
		}
	},

	computed: {
		/**
		 * The loaded source object.
		 *
		 * @return {object} the source
		 *
		 * @spec openspec/specs/provider-app-registration/spec.md#requirement-a-provider-app-is-registered-from-configuration-req-par-001
		 */
		source() {
			return sectionContextValue(this.cnSectionContext).object || {}
		},

		/**
		 * The source's id for the start URL.
		 *
		 * @return {string} the id, or ''
		 *
		 * @spec openspec/specs/provider-app-registration/spec.md#requirement-a-provider-app-is-registered-from-configuration-req-par-001
		 */
		objectId() {
			const ids = [
				sectionContextValue(this.cnSectionContext).objectId,
				this.source['@self']?.id,
				this.source.uuid,
				this.source.id,
			]
			return String(ids.find(Boolean) || '')
		},

		/**
		 * The source's app registration block, when its template declares one.
		 *
		 * @return {object|null} the registration, or null
		 *
		 * @spec openspec/specs/provider-app-registration/spec.md#requirement-a-provider-app-is-registered-from-configuration-req-par-001
		 */
		registration() {
			const registration = this.source.configuration?.registration
			return registration && typeof registration.manifestTemplate === 'object' && registration.manifestTemplate !== null
				? registration
				: null
		},

		/**
		 * Whether this source can register a provider app.
		 *
		 * @return {boolean} true when a registration is declared
		 *
		 * @spec openspec/specs/provider-app-registration/spec.md#requirement-a-provider-app-is-registered-from-configuration-req-par-001
		 */
		declaresRegistration() {
			return this.registration !== null
		},

		/**
		 * Whether a registration completed: the callback stored a credential.
		 *
		 * @return {boolean} true when connected
		 *
		 * @spec openspec/specs/provider-app-registration/spec.md#requirement-a-provider-app-is-registered-from-configuration-req-par-001
		 */
		connected() {
			return this.connectedNow || (!this.disconnectedNow && String(this.registration?.state?.credentialId ?? '') !== '')
		},

		/**
		 * The credential fields a hand-made app is entered with: the registration's own names.
		 *
		 * @return {string[]} the field names
		 *
		 * @spec openspec/specs/provider-app-registration/spec.md#requirement-a-provider-app-is-registered-from-configuration-req-par-001
		 */
		manualFieldNames() {
			const credential = this.registration?.credential ?? {}
			return [...new Set([...Object.keys(credential.fieldMap ?? {}), ...Object.keys(credential.defaults ?? {})])]
		},

		/**
		 * Whether the form is complete: a source, and an organisation unless the app is personal.
		 *
		 * @return {boolean} true when it can be sent
		 *
		 * @spec openspec/specs/provider-app-registration/spec.md#requirement-a-provider-app-is-registered-from-configuration-req-par-001
		 */
		canStart() {
			return this.objectId !== '' && (this.ownerType === 'user' || this.organization.trim() !== '')
		},

		/**
		 * The start endpoint of this source's registration.
		 *
		 * @return {string} the URL
		 *
		 * @spec openspec/specs/provider-app-registration/spec.md#requirement-a-provider-app-is-registered-from-configuration-req-par-001
		 */
		startUrl() {
			return generateUrl('/apps/integriq/api/sources/' + encodeURIComponent(this.objectId) + '/app-registration/start')
		},

		/**
		 * The CSRF token the start endpoint checks.
		 *
		 * @return {string} the token
		 *
		 * @spec openspec/specs/provider-app-registration/spec.md#requirement-a-provider-app-is-registered-from-configuration-req-par-001
		 */
		requestToken() {
			return getRequestToken() ?? ''
		},
	},

	methods: {
		t,

		/**
		 * Disconnect the registered app: the server forgets its credential and clears the state.
		 *
		 * @return {Promise<void>}
		 *
		 * @spec openspec/specs/provider-app-registration/spec.md#requirement-a-provider-app-is-registered-from-configuration-req-par-001
		 */
		/**
		 * Whether a field holds a multi-line value such as a PEM key.
		 *
		 * @param {string} field the field name
		 * @return {boolean} true for a key or PEM field
		 *
		 * @spec openspec/specs/provider-app-registration/spec.md#requirement-a-provider-app-is-registered-from-configuration-req-par-001
		 */
		isMultiline(field) {
			return /pem/i.test(field)
		},

		/**
		 * Whether a field holds a secret that should not be shown.
		 *
		 * @param {string} field the field name
		 * @return {boolean} true for a secret
		 *
		 * @spec openspec/specs/provider-app-registration/spec.md#requirement-a-provider-app-is-registered-from-configuration-req-par-001
		 */
		isSecret(field) {
			return /secret|password|token/i.test(field)
		},

		/**
		 * Store a hand-made app's fields as the source's app credential.
		 *
		 * @return {Promise<void>}
		 *
		 * @spec openspec/specs/provider-app-registration/spec.md#requirement-a-provider-app-is-registered-from-configuration-req-par-001
		 */
		async connectManually() {
			this.connecting = true
			this.message = ''
			try {
				await axios.post(generateUrl('/apps/integriq/api/sources/' + encodeURIComponent(this.objectId) + '/app-registration/manual'), this.manualFields)
				this.connectedNow = true
				this.disconnectedNow = false
				this.manualFields = {}
				this.message = t('integriq', 'The app is connected.')
			} catch (error) {
				this.message = error?.response?.data?.message ?? t('integriq', 'The app could not be connected.')
			} finally {
				this.connecting = false
			}
		},

		/**
		 * Forget the registered app, saying whether its credential could be removed too.
		 *
		 * @return {Promise<void>}
		 *
		 * @spec openspec/specs/provider-app-registration/spec.md#requirement-a-provider-app-is-registered-from-configuration-req-par-001
		 */
		async disconnect() {
			this.disconnecting = true
			this.message = ''
			try {
				const { data } = await axios.delete(generateUrl('/apps/integriq/api/sources/' + encodeURIComponent(this.objectId) + '/app-registration'))
				this.disconnectedNow = true
				this.connectedNow = false
				this.message = disconnectMessage(data)
			} catch (error) {
				this.message = error?.response?.data?.message ?? t('integriq', 'The app could not be disconnected.')
			} finally {
				this.disconnecting = false
			}
		},

		/**
		 * Send the browser to the start endpoint, which hands it on to the provider.
		 *
		 * @return {void}
		 *
		 * @spec openspec/specs/provider-app-registration/spec.md#requirement-a-provider-app-is-registered-from-configuration-req-par-001
		 */
		start() {
			if (this.canStart) {
				this.$refs.form.submit()
			}
		},
	},
}
</script>

<style scoped>
.appRegistration,
.appRegistration form,
.appRegistration__field {
	display: flex;
	flex-direction: column;
	gap: 8px;
}

.appRegistration__owner {
	display: flex;
	gap: 16px;
}
</style>
