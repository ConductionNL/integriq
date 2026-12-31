// SPDX-License-Identifier: EUPL-1.2
// Copyright (C) 2026 Conduction B.V.

/**
 * accountPicker: Options-API mixin for the account picker of the admin
 * connection editors. It holds the picker's options, busy flag and error,
 * and looks accounts up through Nextcloud's autocomplete.
 *
 * @spec openspec/changes/archive/2026-10-07-public-webhooks-on-the-consumer-model/specs/consumer-management/spec.md#scenario-an-administrator-chooses-a-webhooks-account
 * @spec openspec/changes/archive/2026-11-17-openformulieren-intake-through-an-integriq-connection/tasks.md#task-4
 * @spec openspec/changes/archive/2026-11-23-dso-intake-through-an-integriq-connection/tasks.md#task-4
 */
import axios from '@nextcloud/axios'
import { generateOcsUrl } from '@nextcloud/router'

/**
 * The autocomplete query for a typed text: users only, ten at most.
 *
 * @param {string} search The typed text.
 * @return {object} The query parameters.
 */
function accountSearchParams(search) {
	return { search, itemType: '', itemId: '', shareTypes: [0], limit: 10 }
}

/**
 * The picker option for one autocomplete entry.
 *
 * @param {{id: string, label?: string}} entry The autocomplete entry.
 * @return {{id: string, user: string, displayName: string}} The option.
 */
function accountOption(entry) {
	return {
		id: entry.id,
		user: entry.id,
		displayName: entry.label || entry.id,
	}
}

/**
 * Look the typed text up through Nextcloud's autocomplete.
 *
 * @param {string} search The typed text.
 * @return {Promise<Array<{id: string, user: string, displayName: string}>>} The picker options.
 */
async function fetchAccountOptions(search) {
	const { data } = await axios.get(generateOcsUrl('core/autocomplete/get'), {
		params: accountSearchParams(search),
	})
	return (data.ocs.data || []).map(accountOption)
}

export default {
	data() {
		return {
			accountOptions: [],
			searchingAccounts: false,
			accountError: '',
		}
	},

	methods: {
		/**
		 * Look up accounts for the picker through Nextcloud's autocomplete.
		 *
		 * @param {string} search The typed text.
		 * @spec openspec/changes/archive/2026-10-07-public-webhooks-on-the-consumer-model/specs/consumer-management/spec.md#scenario-an-administrator-chooses-a-webhooks-account
		 * @spec openspec/changes/archive/2026-11-17-openformulieren-intake-through-an-integriq-connection/tasks.md#task-4
		 * @spec openspec/changes/archive/2026-11-23-dso-intake-through-an-integriq-connection/tasks.md#task-4
		 */
		async searchAccounts(search) {
			if (!search || search.length < 2) {
				return
			}

			this.searchingAccounts = true
			try {
				this.accountOptions = await fetchAccountOptions(search)
			} catch {
				this.accountError = this.t('integriq', 'Searching accounts failed.')
			} finally {
				this.searchingAccounts = false
			}
		},
	},
}
