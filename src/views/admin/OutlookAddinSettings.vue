<!--
  - SPDX-FileCopyrightText: 2026 Conduction B.V.
  - SPDX-License-Identifier: EUPL-1.2
-->

<!--
  OutlookAddinSettings: the Outlook add-in on the admin page (app setting
  outlook_intake_source). An administrator picks the mailbox source mail sent
  from the Outlook task pane is filed under, and downloads the add-in manifest
  to deploy through Microsoft 365 centralized deployment. Until a mailbox is
  chosen the pane says so instead of sending. The Word and Excel add-in's
  manifest is offered here too; it needs no mailbox (office-document-intake-pane).

  @spec openspec/changes/messaging-intake-routing-rules/specs/intake-channels/spec.md#requirement-an-outlook-user-sends-the-open-message-to-intake-from-a-task-pane-req-ire-004
-->
<template>
	<section
		class="integriq-admin__section"
		data-testid="admin-outlook-addin-section">
		<p class="integriq-admin__hint">
			{{
				t(
					'integriq',
					'People send the mail open in Outlook to intake from the Integriq task pane. Choose the mailbox the mail is filed under, then deploy the add-in manifest through Microsoft 365 centralized deployment.',
				)
			}}
		</p>

		<div v-if="error" class="integriq-admin__action-error" role="alert">
			{{ error }}
		</div>

		<p v-if="loading" class="integriq-admin__hint">
			{{ t('integriq', 'Loading the setting…') }}
		</p>
		<div v-else class="outlook-addin__row">
			<label class="outlook-addin__field">
				<span>{{ t('integriq', 'Mailbox for mail from Outlook') }}</span>
				<select v-model="sourceId" data-testid="admin-outlook-intake-source">
					<option value="">
						{{ t('integriq', 'No mailbox (the add-in does not send)') }}
					</option>
					<option
						v-for="mailbox in mailboxOptions"
						:key="mailbox.id"
						:value="mailbox.id">
						{{ mailbox.name || mailbox.id }}
					</option>
				</select>
			</label>
			<NcButton
				variant="primary"
				data-testid="admin-outlook-intake-source-save"
				:disabled="busy"
				@click="save">
				{{ t('integriq', 'Save') }}
			</NcButton>
		</div>

		<p class="outlook-addin__download">
			<a
				:href="manifestUrl"
				download
				data-testid="admin-outlook-manifest-download">
				{{ t('integriq', 'Download the Outlook add-in manifest') }}
			</a>
		</p>

		<p class="integriq-admin__hint">
			{{
				t(
					'integriq',
					'People send the document open in Word or Excel to intake from the same task pane. The routing rules of the Word or Excel document channel decide which case it opens; a document no rule matches waits in the intake inbox. Sending needs the action "Send a Word or Excel document to intake".',
				)
			}}
		</p>
		<p class="outlook-addin__download">
			<a
				:href="officeManifestUrl"
				download
				data-testid="admin-office-manifest-download">
				{{ t('integriq', 'Download the Word and Excel add-in manifest') }}
			</a>
		</p>
	</section>
</template>

<script>
import axios from '@nextcloud/axios'
import { translate as t } from '@nextcloud/l10n'
import { generateUrl } from '@nextcloud/router'
import { NcButton } from '@nextcloud/vue'
import adminSetting from '../../mixins/adminSetting.js'

const URL = '/apps/integriq/api/admin/outlook-intake-source'
const MAILBOXES_URL = '/apps/integriq/api/mail-intake/import/options'

export default {
	name: 'OutlookAddinSettings',

	components: { NcButton },

	mixins: [adminSetting],

	data() {
		return {
			sourceId: '',
			mailboxes: [],
		}
	},

	computed: {
		settingUrl() {
			return URL
		},

		manifestUrl() {
			return generateUrl('/apps/integriq/outlook/manifest.xml')
		},

		/**
		 * Where the Word and Excel add-in manifest downloads from.
		 *
		 * @return {string}
		 * @spec openspec/changes/office-document-intake-pane/specs/intake-channels/spec.md#requirement-a-word-or-excel-user-sends-the-open-document-to-intake-from-a-task-pane-req-odi-001
		 */
		officeManifestUrl() {
			return generateUrl('/apps/integriq/office/manifest.xml')
		},

		/**
		 * The mailbox sources, plus the stored one when it is not among them
		 * (a removed mailbox stays visible until the administrator changes it).
		 *
		 * @return {Array<{id: string, name: string}>}
		 */
		mailboxOptions() {
			if (
				this.sourceId === ''
				|| this.mailboxes.some((mailbox) => mailbox.id === this.sourceId)
			) {
				return this.mailboxes
			}
			return [...this.mailboxes, { id: this.sourceId, name: this.sourceId }]
		},
	},

	async created() {
		try {
			const { data } = await axios.get(generateUrl(MAILBOXES_URL))
			this.mailboxes = Array.isArray(data?.mailboxes) ? data.mailboxes : []
		} catch {
			this.mailboxes = []
		}
	},

	methods: {
		t,

		applyStored(data) {
			this.sourceId = data?.sourceId || ''
		},

		settingBody() {
			return { sourceId: this.sourceId }
		},
	},
}
</script>

<style scoped>
.outlook-addin__row {
	display: flex;
	align-items: flex-end;
	gap: calc(var(--default-grid-baseline) * 2);
	max-width: 560px;
	margin-top: calc(var(--default-grid-baseline) * 2);
}

.outlook-addin__download {
	margin-top: calc(var(--default-grid-baseline) * 3);
}

.outlook-addin__download a {
	color: var(--color-primary-element);
	text-decoration: underline;
}

.outlook-addin__field {
	display: flex;
	flex-direction: column;
	gap: var(--default-grid-baseline);
	flex: 1;
}
</style>
