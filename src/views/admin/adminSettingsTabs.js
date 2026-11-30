/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 */

import { translate as t } from '@nextcloud/l10n'

/**
 * The tabs of integriq's admin settings page and the sections on each,
 * in the order they are drawn (hydra admin-settings-tabs row 10, boards
 * IqBeheerinstellingen and IqBeheerKoppelingen). A tab id is the URL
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
	return [
		{
			id: 'general',
			label: t('integriq', 'General'),
			sections: [
				{
					component: 'ActionAuthMatrix',
					title: t('integriq', 'Action authorization'),
				},
				{
					component: 'ExpressionSourceSettings',
					title: t(
						'integriq',
						'Environment variables an expression may read',
					),
				},
				{
					component: 'MappingLookupSettings',
					title: t(
						'integriq',
						'Register schemas a mapping may look up in',
					),
				},
				{
					component: 'PersonalDataFieldsSettings',
					title: t('integriq', 'Personal data in logs'),
				},
			],
		},
		{
			id: 'connections',
			label: t('integriq', 'Connections'),
			sections: [
				{
					component: 'WebhookConnectionsSettings',
					title: t('integriq', 'Webhook connections'),
				},
				{
					component: 'ConnectionAlertSettings',
					title: t('integriq', 'Who hears about connection alerts'),
				},
				{
					component: 'OpenFormulierenConnectionSettings',
					title: t('integriq', 'Open Formulieren connection'),
				},
			],
		},
		{
			id: 'government',
			label: t('integriq', 'Government services'),
			sections: [
				{
					component: 'DsoPkiSettings',
					title: t('integriq', 'DSO STAM webhook signature verification'),
				},
				{
					component: 'DsoActivityMappingSettings',
					title: t('integriq', 'DSO activities'),
				},
				{
					component: 'DigitalPostAccountSettings',
					title: t('integriq', 'Digital post account'),
				},
				{
					component: 'BerichtenboxSettings',
					title: t('integriq', 'MijnOverheid Berichtenbox'),
				},
				{
					component: 'IdpRegistrationSettings',
					title: t('integriq', 'Authenticatie'),
				},
				{
					component: 'InformationCategoryStarterSetSettings',
					title: t('integriq', 'Woo starter set'),
				},
			],
		},
		{
			id: 'developer',
			label: t('integriq', 'Developer portal'),
			sections: [
				{
					component: 'DeveloperPortalSettings',
					title: t('integriq', 'Who may use the developer portal'),
				},
			],
		},
		{
			id: 'observability',
			label: t('integriq', 'Observability'),
			sections: [
				{
					component: 'OtelSettings',
					title: t('integriq', 'Send traces to a monitoring service'),
				},
				{
					component: 'ErrorSinkSettings',
					title: t('integriq', 'Send errors to an error service'),
				},
			],
		},
		{
			id: 'retention',
			label: t('integriq', 'Retention'),
			sections: [
				{
					component: 'RetentionSettings',
					title: t('integriq', 'Log retention'),
				},
			],
		},
	]
}
