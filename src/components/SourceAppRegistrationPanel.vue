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

  @spec openspec/changes/integrations-as-flow-configuration/tasks.md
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

		<form
			ref="form"
			method="post"
			:action="startUrl"
			data-testid="source-app-registration-form">
			<input type="hidden" name="requesttoken" :value="requestToken">
			<NcButton
				variant="primary"
				:disabled="!objectId"
				data-testid="source-app-registration-start"
				@click="start">
				{{ connected ? t('integriq', 'Register the app again') : t('integriq', 'Register app') }}
			</NcButton>
		</form>
	</section>
</template>

<script>
import { getRequestToken } from '@nextcloud/auth'
import { translate as t } from '@nextcloud/l10n'
import { generateUrl } from '@nextcloud/router'
import { NcButton } from '@nextcloud/vue'

export default {
	name: 'SourceAppRegistrationPanel',

	components: { NcButton },

	inject: {
		cnSectionContext: {
			from: 'cnSectionContext',
			default: () => ({ value: { objectId: null, object: null } }),
		},
	},

	computed: {
		/**
		 * The loaded source object.
		 *
		 * @return {object} the source
		 */
		source() {
			const ctx = this.cnSectionContext
			const value = ctx && ctx.value !== undefined ? ctx.value : ctx
			return (value && value.object) || {}
		},

		/**
		 * The source's id for the start URL.
		 *
		 * @return {string} the id, or ''
		 */
		objectId() {
			const ctx = this.cnSectionContext
			const value = ctx && ctx.value !== undefined ? ctx.value : ctx
			return String(
				(value && value.objectId)
					|| this.source['@self']?.id
					|| this.source.uuid
					|| this.source.id
					|| '',
			)
		},

		/**
		 * The source's app registration block, when its template declares one.
		 *
		 * @return {object|null} the registration, or null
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
		 */
		declaresRegistration() {
			return this.registration !== null
		},

		/**
		 * Whether a registration completed: the callback stored a credential.
		 *
		 * @return {boolean} true when connected
		 */
		connected() {
			return String(this.registration?.state?.credentialId ?? '') !== ''
		},

		/**
		 * The start endpoint of this source's registration.
		 *
		 * @return {string} the URL
		 */
		startUrl() {
			return generateUrl('/apps/integriq/api/sources/' + encodeURIComponent(this.objectId) + '/app-registration/start')
		},

		/**
		 * The CSRF token the start endpoint checks.
		 *
		 * @return {string} the token
		 */
		requestToken() {
			return getRequestToken() ?? ''
		},
	},

	methods: {
		t,

		/**
		 * Send the browser to the start endpoint, which hands it on to the provider.
		 *
		 * @return {void}
		 */
		start() {
			if (this.objectId !== '') {
				this.$refs.form.submit()
			}
		},
	},
}
</script>

<style scoped>
.appRegistration {
	display: flex;
	flex-direction: column;
	gap: 8px;
}
</style>
