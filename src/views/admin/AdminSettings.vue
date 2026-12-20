<!--
  - SPDX-FileCopyrightText: 2026 Conduction B.V.
  - SPDX-License-Identifier: EUPL-1.2
-->

<template>
	<CnAdminSettingsShell
		appId="integriq"
		appName="Integriq"
		look="board"
		:tabs="tabs"
		tabsVariant="underline"
		:tabInFragment="true"
		:lazyTabs="true"
		:showReimport="false">
		<!-- The first tab: its sections under the version card. -->
		<CnSettingsSection
			v-for="section in firstTab.sections"
			:key="section.component"
			:name="section.title"
			:wide="section.wide"
			:data-section="section.component">
			<component :is="section.component" />
		</CnSettingsSection>

		<template v-for="tab in otherTabs" :key="tab.id" #[`tab-${tab.id}`]>
			<CnSettingsSection
				v-for="section in tab.sections"
				:key="section.component"
				:name="section.title"
				:wide="section.wide"
				:data-section="section.component">
				<component :is="section.component" />
			</CnSettingsSection>
		</template>
	</CnAdminSettingsShell>
</template>

<script>
import { CnAdminSettingsShell, CnSettingsSection } from '@conduction/nextcloud-vue'
import ActionAuthMatrix from './ActionAuthMatrix.vue'
import BerichtenboxSettings from './BerichtenboxSettings.vue'
import ConnectionAlertSettings from './ConnectionAlertSettings.vue'
import DeveloperPortalSettings from './DeveloperPortalSettings.vue'
import DigitalPostAccountSettings from './DigitalPostAccountSettings.vue'
import DsoActivityMappingSettings from './DsoActivityMappingSettings.vue'
import DsoPkiSettings from './DsoPkiSettings.vue'
import ErrorSinkSettings from './ErrorSinkSettings.vue'
import EudiIssuerKeySettings from './EudiIssuerKeySettings.vue'
import ExpressionSourceSettings from './ExpressionSourceSettings.vue'
import GitHubAppConnectionSettings from './GitHubAppConnectionSettings.vue'
import IdpRegistrationSettings from './IdpRegistrationSettings.vue'
import InformationCategoryStarterSetSettings from './InformationCategoryStarterSetSettings.vue'
import IssueTrackerSyncSettings from './IssueTrackerSyncSettings.vue'
import MappingLookupSettings from './MappingLookupSettings.vue'
import OpenFormulierenConnectionSettings from './OpenFormulierenConnectionSettings.vue'
import OtelSettings from './OtelSettings.vue'
import OutlookAddinSettings from './OutlookAddinSettings.vue'
import PersonalDataFieldsSettings from './PersonalDataFieldsSettings.vue'
import RetentionSettings from './RetentionSettings.vue'
import WebhookConnectionsSettings from './WebhookConnectionsSettings.vue'
import { adminSettingsTabs } from './adminSettingsTabs.js'

/**
 * Root admin settings panel for Integriq.
 *
 * One CnAdminSettingsShell in the board look with six tabs (see
 * adminSettingsTabs.js): the open tab is the URL fragment
 * (`/settings/admin/integriq#connections`), only the open tab is mounted,
 * and each section sits in a CnSettingsSection carrying its title. The
 * version card shows first on the General tab; the engine's
 * GenericAdminSettings::getForm() provides the `version` it reads.
 * Re-import is disabled: integriq is not a standard AppHost settings app
 * and exposes no `POST /api/settings/load` route (see appinfo/routes.php;
 * the standard /api/settings surface was removed in the OR-cutover).
 *
 * @spec openspec/changes/archive/2026-11-29-admin-settings-tabs/specs/admin-settings/spec.md#requirement-the-admin-settings-page-is-one-tabbed-shell-req-ast-001
 * @spec openspec/specs/action-authorization/spec.md#requirement-the-matrix-is-editable-by-an-administrator-and-only-by-one
 * @spec openspec/changes/archive/2026-07-15-dso-stam-pkioverheid-signature-verification/tasks.md#task-2
 * @spec openspec/changes/archive/2026-11-17-openformulieren-intake-through-an-integriq-connection/tasks.md#task-4
 * @spec openspec/specs/expression-value-sources/spec.md#requirement-the-allowlist-is-administered-and-every-change-is-recorded-req-evs-003
 * @spec openspec/specs/connection-run-monitoring/spec.md#requirement-an-opened-alert-notifies-the-group-an-administrator-named-req-crun-005
 * @spec openspec/changes/archive/2026-10-07-digital-post-service-account-and-log-redaction/specs/digital-post-adapter/spec.md#requirement-digital-post-is-stored-as-its-service-account-req-dpa-007
 * @spec openspec/changes/archive/2026-11-24-platform-admin-defaults/specs/logs-and-statistics/spec.md#requirement-an-administrator-sets-retention-on-the-admin-page-req-adef-002
 * @spec openspec/changes/berichtenbox-client/specs/digital-post-adapter/spec.md#requirement-the-transport-certificate-is-held-encrypted-and-named-by-reference-req-dpa-004
 * @spec openspec/changes/archive/2026-11-24-mapping-formats-and-lookups/specs/mapping-and-search/spec.md#requirement-the-lookup-allowlist-is-administered-and-every-change-is-recorded-req-mfl-005
 * @spec openspec/changes/archive/2026-12-07-dso-activity-mapping-table/specs/dso-omgevingsloket/spec.md#requirement-administrators-maintain-the-activity-table-on-the-admin-settings-page-req-dso-012
 * @spec openspec/changes/archive/2026-11-20-call-log-personal-data-masking/specs/outbound-call-log/spec.md#requirement-personal-data-is-masked-before-a-body-is-logged-req-pdm-001
 * @spec openspec/changes/archive/2026-11-24-observability-opentelemetry-export-errors-and-app-spans/specs/execution-trace/spec.md#requirement-the-error-sink-is-configured-on-the-admin-page-req-otel-008
 * @spec openspec/changes/archive/2026-11-30-portal-idp-broker-config/specs/idp-broker-configuration/spec.md#requirement-beheer-authenticatie-configures-the-registrations-req-idpc-008
 * @spec openspec/changes/archive/2026-12-20-issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-the-sync-has-an-admin-screen-drawn-first-req-its-009
 */
export default {
	name: 'AdminSettings',

	components: {
		CnAdminSettingsShell,
		CnSettingsSection,
		ActionAuthMatrix,
		BerichtenboxSettings,
		ConnectionAlertSettings,
		DeveloperPortalSettings,
		DigitalPostAccountSettings,
		DsoActivityMappingSettings,
		DsoPkiSettings,
		ErrorSinkSettings,
		EudiIssuerKeySettings,
		ExpressionSourceSettings,
		GitHubAppConnectionSettings,
		IdpRegistrationSettings,
		IssueTrackerSyncSettings,
		MappingLookupSettings,
		OpenFormulierenConnectionSettings,
		OtelSettings,
		OutlookAddinSettings,
		PersonalDataFieldsSettings,
		RetentionSettings,
		WebhookConnectionsSettings,
		InformationCategoryStarterSetSettings,
	},

	data() {
		return {
			allTabs: adminSettingsTabs(),
		}
	},

	computed: {
		/**
		 * The strip: each tab's id and label.
		 *
		 * @return {Array<{id: string, label: string}>} The tabs.
		 *
		 * @spec openspec/changes/archive/2026-11-29-admin-settings-tabs/specs/admin-settings/spec.md#requirement-the-admin-settings-page-is-one-tabbed-shell-req-ast-001
		 */
		tabs() {
			return this.allTabs.map(({ id, label }) => ({ id, label }))
		},

		/**
		 * The first tab, whose sections fill the shell's default slot under the version card.
		 *
		 * @return {{id: string, label: string, sections: Array<{component: string, title: string}>}} The tab.
		 *
		 * @spec openspec/changes/archive/2026-11-29-admin-settings-tabs/specs/admin-settings/spec.md#requirement-the-admin-settings-page-is-one-tabbed-shell-req-ast-001
		 */
		firstTab() {
			return this.allTabs[0]
		},

		/**
		 * Every tab after the first, each drawn in its `tab-<id>` slot.
		 *
		 * @return {Array<{id: string, label: string, sections: Array<{component: string, title: string}>}>} The tabs.
		 *
		 * @spec openspec/changes/archive/2026-11-29-admin-settings-tabs/specs/admin-settings/spec.md#requirement-the-admin-settings-page-is-one-tabbed-shell-req-ast-001
		 */
		otherTabs() {
			return this.allTabs.slice(1)
		},
	},
}
</script>
