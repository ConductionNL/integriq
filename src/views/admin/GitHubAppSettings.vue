<!-- SPDX-License-Identifier: EUPL-1.2 -->
<!-- SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl> -->

<!--
  GitHubAppSettings: section "GitHub App" on the Connections tab of the admin
  settings. There is one way to create and connect the GitHub App: the
  registration of the `github-app` source. This section finds that source and
  draws its registration panel, so "Register app" posts to
  /api/sources/{id}/app-registration/start. The registration callback comes
  back here with its outcome in the query.

  @spec openspec/specs/github-app-connection/spec.md#requirement-the-github-app-is-connected-through-the-github-app-sources-registration-req-gha-011
-->
<template>
	<div class="githubApp" data-testid="github-app-settings">
		<NcNoteCard
			v-if="outcome"
			:type="outcome.type"
			data-testid="github-app-outcome">
			{{ outcome.text }}
		</NcNoteCard>
		<p v-if="loading" data-testid="github-app-loading">
			{{ t('integriq', 'Looking for the GitHub App source…') }}
		</p>
		<NcNoteCard
			v-else-if="!source"
			type="info"
			data-testid="github-app-missing">
			{{ missingText }}
		</NcNoteCard>
		<SourceAppRegistrationPanel v-else />
	</div>
</template>

<script>
import axios from '@nextcloud/axios'
import { translate as t } from '@nextcloud/l10n'
import { generateUrl } from '@nextcloud/router'
import { NcNoteCard } from '@nextcloud/vue'
import { computed } from 'vue'
import SourceAppRegistrationPanel from '../../components/SourceAppRegistrationPanel.vue'

/**
 * The slug of the source the GitHub App is registered from.
 */
const SLUG = 'github-app'

/**
 * The note for the outcome the registration callback put in the query, or null.
 *
 * @param {string} search The page's query string.
 * @return {{type: string, text: string}|null} the note
 *
 * @spec openspec/specs/github-app-connection/spec.md#requirement-the-github-app-is-connected-through-the-github-app-sources-registration-req-gha-011
 */
export function registrationOutcome(search) {
	const query = new URLSearchParams(search)
	const error = query.get('appRegistrationError')
	if (error) {
		return { type: 'error', text: error }
	}
	if (query.get('appRegistration') === 'installed') {
		return { type: 'success', text: t('integriq', 'The GitHub App is installed and connected.') }
	}
	return null
}

/**
 * The `github-app` source among the answered rows, or null.
 *
 * @param {object|undefined} response The objects response.
 * @return {object|null} the source
 *
 * @spec openspec/specs/github-app-connection/spec.md#requirement-the-github-app-is-connected-through-the-github-app-sources-registration-req-gha-011
 */
export function githubAppSource(response) {
	const rows = Array.isArray(response?.data?.results) ? response.data.results : []
	return rows.find((row) => row?.slug === SLUG) ?? null
}

export default {
	name: 'GitHubAppSettings',

	components: { NcNoteCard, SourceAppRegistrationPanel },

	/**
	 * The section context the registration panel reads: the `github-app` source.
	 *
	 * @return {{cnSectionContext: object}} the provided context
	 *
	 * @spec openspec/specs/github-app-connection/spec.md#requirement-the-github-app-is-connected-through-the-github-app-sources-registration-req-gha-011
	 */
	provide() {
		return {
			cnSectionContext: computed(() => ({
				objectId: this.source?.['@self']?.id ?? this.source?.id ?? null,
				object: this.source,
			})),
		}
	},

	data() {
		return {
			loading: true,
			source: null,
			outcome: registrationOutcome(window.location.search),
		}
	},

	computed: {
		/**
		 * What to do when the `github-app` source is not there.
		 *
		 * @return {string} the text
		 *
		 * @spec openspec/specs/github-app-connection/spec.md#requirement-the-github-app-is-connected-through-the-github-app-sources-registration-req-gha-011
		 */
		missingText() {
			return t('integriq', 'Import the github-app configuration package first: the GitHub App is registered from its source.')
		},
	},

	/**
	 * Load the `github-app` source.
	 *
	 * @return {Promise<void>}
	 *
	 * @spec openspec/specs/github-app-connection/spec.md#requirement-the-github-app-is-connected-through-the-github-app-sources-registration-req-gha-011
	 */
	async mounted() {
		try {
			const response = await axios.get(
				generateUrl('/apps/openregister/api/objects/integriq/source'),
				{ params: { slug: SLUG, _limit: 5 } },
			)
			this.source = githubAppSource(response)
		} catch {
			this.source = null
		} finally {
			this.loading = false
		}
	},

	methods: { t },
}
</script>

<style scoped>
.githubApp {
	display: flex;
	flex-direction: column;
	gap: 12px;
}
</style>
