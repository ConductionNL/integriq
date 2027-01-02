// SPDX-License-Identifier: EUPL-1.2
// Copyright (C) 2026 Conduction B.V.
//
// Cell-formatter registry for integriq's manifest-driven index pages.
//
// Each entry is `(value, row, property) => string`, referenced by id from
// `pages[].config.columns[].formatter` in src/manifest.json and resolved by
// CnDataTable / CnCellRenderer through the `formatters` prop CnAppRoot takes.
//
// connection-registry (hydra umbrella design D8): `connectionStatus` and
// `connectionSettingsLabel` are the two formatters every adopting app carries
// a local copy of until @conduction/nextcloud-vue ships them as built-ins.
// Keep this copy word for word with the other apps' copies.

import { translate as t } from '@nextcloud/l10n'
import { approvalLabel } from './views/Approvals/approvalLabels.js'

// The seven stored status values and their English source labels. The label is
// translated on each call rather than here: a module-level t() runs before the
// catalogue is registered and would freeze every label in English.
const CONNECTION_STATUS_LABELS = {
	configured: 'Configured',
	limited: 'Limited',
	unconfigured: 'Not configured',
	simulated: 'Simulated',
	disabled: 'Switched off',
	unavailable: 'Not available',
	error: 'Error',
}

/**
 * Render a connection's stored status as its label.
 *
 * @param {string} value The stored status value.
 * @return {string} The translated label, or the raw value when unknown.
 * @spec openspec/specs/connection-registry/spec.md#requirement-integriq-shows-all-connections-on-one-admin-page-req-conn-006
 */
export function connectionStatus(value) {
	const label = CONNECTION_STATUS_LABELS[value]
	return label ? t('integriq', label) : (value ?? '')
}

/**
 * Render the settings column: "Open settings" when the row has a settings
 * link, nothing when it has none. Paired with the built-in `link` widget,
 * an empty href falls through to plain (empty) text, so no link is offered
 * to a section that does not exist.
 *
 * @param {string} value The row's settingsUrl.
 * @return {string} The label, or an empty string.
 * @spec openspec/specs/connection-registry/spec.md#requirement-integriq-shows-all-connections-on-one-admin-page-req-conn-006
 */
export function connectionSettingsLabel(value) {
	return value ? t('integriq', 'Open settings') : ''
}

/**
 * Render an opt-out's scope the way the opt-out list names it: a case-scoped
 * opt-out stops "This case", every other scope stops everything it covers.
 *
 * @param {string} value The stored scope (`case`, `instance`, `channel` or `list`).
 * @return {string} The translated label.
 * @spec openspec/specs/outbound-sender-identity/spec.md
 */
export function optOutScope(value) {
	return value === 'case'
		? t('integriq', 'This case')
		: t('integriq', 'Everything')
}

/**
 * Render an approval_request's stored status, or its on-reject / on-timeout value, as its label.
 *
 * @param {string} value The stored value.
 * @return {string} The translated label, the raw value when unknown, or '' when empty.
 * @spec openspec/specs/approval-workflow/spec.md
 */
export function approvalStatus(value) {
	return approvalLabel(value)
}

/**
 * Render a portal product's tiers as one line, the tiers that need approval marked.
 *
 * @param {Array<{name: string, requiresApproval?: boolean}>} value The product's tiers.
 * @return {string} For example "free, gold (needs approval)", or '' without tiers.
 * @spec openspec/specs/api-product-gateway/spec.md#requirement-a-developer-finds-the-published-api-products-req-devp-001
 */
export function portalTiers(value) {
	return (Array.isArray(value) ? value : [])
		.map((tier) =>
			tier.requiresApproval
				? t('integriq', '{tier} (needs approval)', { tier: tier.name })
				: tier.name,
		)
		.join(', ')
}

export default {
	approvalStatus,
	connectionStatus,
	connectionSettingsLabel,
	optOutScope,
	portalTiers,
}
