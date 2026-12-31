/*!
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 */

import { translate as t } from '@nextcloud/l10n'

/**
 * One section of a tab: the section component the admin root registers and
 * the title of the CnSettingsSection that wraps it.
 *
 * @param {string} component The registered section component.
 * @param {string} title The translated section title.
 * @param {boolean} [wide] Whether the section spans the whole board grid.
 * @return {{component: string, title: string, wide: boolean}} The section.
 */
function section(component, title, wide = false) {
	return { component, title, wide }
}

/**
 * The General tab, which also carries the shell's version card.
 *
 * @spec openspec/changes/archive/2026-11-29-admin-settings-tabs/specs/admin-settings/spec.md#requirement-the-admin-settings-page-is-one-tabbed-shell-req-ast-001
 * @return {{id: string, label: string, sections: Array<{component: string, title: string}>}} The tab.
 */
function generalTab() {
	return {
		id: 'general',
		label: t('integriq', 'General'),
		sections: [
			section('ActionAuthMatrix', t('integriq', 'Action authorization')),
			section(
				'ExpressionSourceSettings',
				t('integriq', 'Environment variables an expression may read'),
			),
			section(
				'MappingLookupSettings',
				t('integriq', 'Register schemas a mapping may look up in'),
			),
			section(
				'PersonalDataFieldsSettings',
				t('integriq', 'Personal data in logs'),
			),
		],
	}
}

/**
 * The Connections tab.
 *
 * @spec openspec/changes/archive/2026-11-29-admin-settings-tabs/specs/admin-settings/spec.md#requirement-the-admin-settings-page-is-one-tabbed-shell-req-ast-001
 * @return {{id: string, label: string, sections: Array<{component: string, title: string}>}} The tab.
 */
function connectionsTab() {
	return {
		id: 'connections',
		label: t('integriq', 'Connections'),
		sections: [...inboundConnectionSections(), ...outboundConnectionSections()],
	}
}

/**
 * The Connections tab's sections for what comes in: webhooks, their alerts and Open Formulieren.
 *
 * @spec openspec/changes/archive/2026-11-29-admin-settings-tabs/specs/admin-settings/spec.md#requirement-the-admin-settings-page-is-one-tabbed-shell-req-ast-001
 * @return {Array<{component: string, title: string}>} The sections.
 */
function inboundConnectionSections() {
	return [
		section('WebhookConnectionsSettings', t('integriq', 'Webhook connections')),
		section(
			'ConnectionAlertSettings',
			t('integriq', 'Who hears about connection alerts'),
		),
		section(
			'OpenFormulierenConnectionSettings',
			t('integriq', 'Open Formulieren connection'),
		),
	]
}

/**
 * The Connections tab's sections for apps and trackers outside: the Outlook add-in, the GitHub App
 * (the registration of the `github-app` source) and the pointer to the issue sync's flows.
 *
 * @spec openspec/changes/integrations-as-flow-configuration/specs/issue-tracker-sync/spec.md#requirement-the-old-github-issue-sync-runs-no-more-req-its-021
 * @spec openspec/specs/github-app-connection/spec.md#requirement-the-github-app-is-connected-through-the-github-app-sources-registration-req-gha-011
 * @return {Array<{component: string, title: string}>} The sections.
 */
function outboundConnectionSections() {
	return [
		section('OutlookAddinSettings', t('integriq', 'Outlook add-in')),
		section('GitHubAppSettings', t('integriq', 'GitHub App')),
		// The old sync screen is retired: GitHub issues sync as flows (REQ-ITS-021).
		section('IssueSyncPointer', t('integriq', 'Issue sync')),
	]
}

/**
 * The Government services tab.
 *
 * @spec openspec/changes/archive/2026-11-29-admin-settings-tabs/specs/admin-settings/spec.md#requirement-the-admin-settings-page-is-one-tabbed-shell-req-ast-001
 * @return {{id: string, label: string, sections: Array<{component: string, title: string}>}} The tab.
 */
function governmentTab() {
	return {
		id: 'government',
		label: t('integriq', 'Government services'),
		sections: [
			section(
				'DsoPkiSettings',
				t('integriq', 'DSO STAM webhook signature verification'),
			),
			section('DsoActivityMappingSettings', t('integriq', 'DSO activities')),
			section(
				'DigitalPostAccountSettings',
				t('integriq', 'Digital post account'),
			),
			section(
				'BerichtenboxSettings',
				t('integriq', 'MijnOverheid Berichtenbox'),
			),
			// Full width: the registrations table does not fit half the grid (board IqManageConnections).
			section('IdpRegistrationSettings', t('integriq', 'Authenticatie'), true),
			// Beside Authenticatie, as REQ-EUDI-002 places it (#2174).
			section('EudiIssuerKeySettings', t('integriq', 'EUDI issuer key')),
			section(
				'InformationCategoryStarterSetSettings',
				t('integriq', 'Woo starter set'),
			),
		],
	}
}

/**
 * The Developer portal, Observability and Retention tabs.
 *
 * @spec openspec/changes/archive/2026-11-29-admin-settings-tabs/specs/admin-settings/spec.md#requirement-the-admin-settings-page-is-one-tabbed-shell-req-ast-001
 * @return {Array<{id: string, label: string, sections: Array<{component: string, title: string}>}>} The tabs.
 */
function operationsTabs() {
	return [
		{
			id: 'developer',
			label: t('integriq', 'Developer portal'),
			sections: [
				section(
					'DeveloperPortalSettings',
					t('integriq', 'Who may use the developer portal'),
				),
			],
		},
		{
			id: 'observability',
			label: t('integriq', 'Observability'),
			sections: [
				section(
					'OtelSettings',
					t('integriq', 'Send traces to a monitoring service'),
				),
				section(
					'ErrorSinkSettings',
					t('integriq', 'Send errors to an error service'),
				),
			],
		},
		{
			id: 'retention',
			label: t('integriq', 'Retention'),
			sections: [section('RetentionSettings', t('integriq', 'Log retention'))],
		},
	]
}

/**
 * The tabs of integriq's admin settings page and the sections on each,
 * in the order they are drawn (hydra admin-settings-tabs row 10, boards
 * IqAdminSettings and IqManageConnections). A tab id is the URL
 * fragment, so an id never changes once shipped. `component` names the
 * section component the admin root registers; `title` is the name of the
 * CnSettingsSection that wraps it.
 *
 * The first tab also carries the shell's version card, drawn before its
 * sections.
 *
 * @spec openspec/changes/archive/2026-11-29-admin-settings-tabs/specs/admin-settings/spec.md#requirement-the-admin-settings-page-is-one-tabbed-shell-req-ast-001
 * @return {Array<{id: string, label: string, sections: Array<{component: string, title: string}>}>} The tabs.
 */
export function adminSettingsTabs() {
	return [generalTab(), connectionsTab(), governmentTab(), ...operationsTabs()]
}
